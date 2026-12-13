<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Core\Validator;
use App\Repository\ReweighRepository;

// ===== WP4: repesagem e RTO (Return to Origin) – Guilherme =====
//
// Fluxo (enunciado, secção 4.4):
//   1. Estafeta pesa a encomenda em 'Initiated' ou 'In Progress' -> reweigh().
//   2. Peso real <= declarado: só se guarda o peso e a entrega continua.
//      Peso real >  declarado: o PricingService do João recalcula o preço,
//      cria-se um evento em reweigh_events e a encomenda passa a 'RTO' (fica parada).
//   3. Cliente vê a explicação (rto()) e escolhe:
//        - pagar a diferença + a distância (pay(), cobrança 'rto_fee' do PaymentService do João)
//          e, depois de paga, release() devolve a encomenda à entrega;
//        - não pagar: returnToOrigin() devolve a encomenda à origem e fecha-a.
//
// Regras importantes:
//   - O valor a pagar é SEMPRE calculado no servidor (nunca vem do browser).
//   - Só o estafeta da encomenda a pode pesar; só o cliente dono a pode pagar/devolver.
//   - As mudanças de várias tabelas são feitas numa transação (ou tudo ou nada).
final class ReweighService
{
    private const MAX_WEIGHT_KG = 1000;

    public function __construct(
        private readonly ReweighRepository $repo = new ReweighRepository(),
        private readonly PricingService $pricing = new PricingService(),
        private readonly PaymentService $payments = new PaymentService(),
        private readonly Clock $clock = new Clock(),
        private ?RtoDeadlineService $deadline = null
    ) {
    }

    // Prazo de pagamento do RTO (definido pelo admin). Cria-se só quando é preciso, com o mesmo relógio.
    private function deadline(): RtoDeadlineService
    {
        return $this->deadline ??= new RtoDeadlineService(new ReweighRepository(), new \App\Repository\SettingsRepository(), $this->clock);
    }

    // ----- Estafeta: encomendas que tem consigo -----
    public function courierParcels(array $courier): array
    {
        $this->deadline()->closeOverdue();   // RTO com o prazo ultrapassado deixam de aparecer ao estafeta
        return array_map([self::class, 'parcelJson'], $this->repo->parcelsOfCourier((int) $courier['id']));
    }

    // ----- Estafeta: pesar uma encomenda -----
    public function reweigh(array $courier, int $orderId, array $data): array
    {
        $v = new Validator($data);
        $v->required('actual_weight_kg', 'Enter the weight measured on the scale.');
        $raw = $v->value('actual_weight_kg');
        if (!$v->hasError('actual_weight_kg')) {
            $v->rule('actual_weight_kg', is_numeric($raw), 'Use a number, e.g. 4.5.')
              ->rule('actual_weight_kg', !is_numeric($raw) || ((float) $raw > 0 && (float) $raw <= self::MAX_WEIGHT_KG),
                  'The weight must be between 0 and ' . self::MAX_WEIGHT_KG . ' kg.');
        }
        $v->check();
        $actual = round((float) $raw, 2);

        $order = $this->repo->findOrder($orderId);
        // Encomenda de outro estafeta: 404 (não revelamos que existe).
        if ($order === null || (int) $order['courier_id'] !== (int) $courier['id']) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        if (!in_array($order['status'], ReweighRepository::WEIGHABLE, true)) {
            throw ApiException::conflict(
                'Only orders in "Initiated" or "In Progress" can be weighed (this one is "' . $order['status'] . '").',
                'ORDER_NOT_WEIGHABLE'
            );
        }

        // Depois de o cliente pagar um RTO, o peso fica fechado: pesar outra vez
        // voltava a cobrar o mesmo excesso de peso.
        $last = $this->repo->latestEvent($orderId);
        if ($last !== null && $last['status'] === 'paid') {
            throw ApiException::conflict(
                'The client already paid for the real weight of this order (' . self::num((float) $last['actual_weight_kg']) . ' kg).',
                'WEIGHT_SETTLED'
            );
        }

        // Contas feitas pelo PricingService do João (não grava nada).
        $calc = $this->pricing->recalculate($orderId, $actual);

        if (!$calc['exceeds_declared']) {
            if (!$this->repo->saveActualWeight($orderId, $actual)) {
                throw ApiException::conflict('The order changed in the meantime. Reload and try again.', 'ORDER_CHANGED');
            }
            return [
                'order_id'           => $orderId,
                'rto'                => false,
                'status'             => $order['status'],
                'declared_weight_kg' => $calc['declared_weight_kg'],
                'actual_weight_kg'   => $actual,
                'message'            => 'Weight within the declared value. The delivery continues.',
            ];
        }

        // Peso acima do declarado: RTO. Encomenda + evento na mesma transação.
        $now = $this->clock->nowString();
        $eventId = $this->repo->transaction(function () use ($orderId, $actual, $calc, $now): int {
            if (!$this->repo->putOnHold($orderId, $actual)) {
                throw ApiException::conflict('The order changed in the meantime. Reload and try again.', 'ORDER_CHANGED');
            }
            return $this->repo->createEvent($orderId, $calc['declared_weight_kg'], $actual,
                $calc['extra_fee'], $calc['return_fee'], $now);
        });

        return [
            'order_id'  => $orderId,
            'rto'       => true,
            'status'    => 'RTO',
            'event_id'  => $eventId,
            'pricing'   => self::pricingJson($calc),
            'message'   => 'The parcel is heavier than declared. Stop the delivery: the order is on hold (RTO) until the client pays the difference.',
        ];
    }

    // ----- Cliente: explicação do RTO -----
    public function rto(array $client, int $orderId): array
    {
        $this->deadline()->closeOverdue();
        [$order, $event] = $this->clientOrderWithEvent($client, $orderId);
        $total = round((float) $event['extra_fee'] + (float) $event['return_fee'], 2);

        return [
            'order_id'           => $orderId,
            'order_status'       => $order['status'],
            'status'             => $event['status'],   // awaiting_payment | paid | returned
            'declared_weight_kg' => (float) $event['declared_weight_kg'],
            'actual_weight_kg'   => (float) $event['actual_weight_kg'],
            'extra_fee'          => (float) $event['extra_fee'],
            'return_fee'         => (float) $event['return_fee'],
            'total_due'          => $total,
            'distance_km'        => (float) $order['distance_km'],
            'paid'               => $event['status'] === 'awaiting_payment' && $this->repo->openEventIsPaid($orderId),
            'created_at'         => $event['created_at'],
            'resolved_at'        => $event['resolved_at'],
            'deadline_days'      => $this->deadline()->days(),
            'deadline_at'        => $this->deadline()->deadlineAt((string) $event['created_at']),
            'explanation'        => sprintf(
                'The courier weighed your parcel at %s kg, but %s kg were declared. '
                . 'To continue, pay €%s for the extra weight plus €%s for the distance (%s km).',
                self::num((float) $event['actual_weight_kg']), self::num((float) $event['declared_weight_kg']),
                number_format((float) $event['extra_fee'], 2, '.', ''), number_format((float) $event['return_fee'], 2, '.', ''),
                self::num((float) $order['distance_km'])
            ),
        ];
    }

    // ----- Cliente: pagar a diferença (cobrança 'rto_fee' do PaymentService do João) -----
    public function pay(array $client, int $orderId): array
    {
        [, $event] = $this->openEvent($client, $orderId);
        if ($this->repo->openEventIsPaid($orderId)) {
            throw ApiException::conflict('This fee is already paid. Release the order.', 'RTO_ALREADY_PAID');
        }
        $total = round((float) $event['extra_fee'] + (float) $event['return_fee'], 2);
        // O valor vem da BD (evento), nunca do browser.
        return $this->payments->createCharge($orderId, $total, 'rto_fee');
    }

    // ----- Cliente: depois de pago, a encomenda volta à entrega -----
    public function release(array $client, int $orderId): array
    {
        [, $event] = $this->openEvent($client, $orderId);
        if (!$this->repo->openEventIsPaid($orderId)) {
            throw ApiException::conflict('The fee is not paid yet.', 'RTO_NOT_PAID');
        }
        $total = round((float) $event['extra_fee'] + (float) $event['return_fee'], 2);
        $now = $this->clock->nowString();

        $this->repo->transaction(function () use ($event, $orderId, $total, $now): void {
            if (!$this->repo->release((int) $event['id'], $orderId, $total, $now)) {
                throw ApiException::conflict('The order changed in the meantime. Reload and try again.', 'ORDER_CHANGED');
            }
        });
        return $this->rto($client, $orderId);
    }

    // ----- Cliente: não paga, a encomenda volta à origem -----
    public function returnToOrigin(array $client, int $orderId): array
    {
        [, $event] = $this->openEvent($client, $orderId);
        if ($this->repo->openEventIsPaid($orderId)) {
            throw ApiException::conflict('The fee is already paid: release the order instead.', 'RTO_ALREADY_PAID');
        }
        $now = $this->clock->nowString();

        $this->repo->transaction(function () use ($event, $orderId, $now): void {
            if (!$this->repo->returnToOrigin((int) $event['id'], $orderId, $now)) {
                throw ApiException::conflict('The order changed in the meantime. Reload and try again.', 'ORDER_CHANGED');
            }
        });
        return $this->rto($client, $orderId);
    }

    // ---------- Auxiliares ----------

    // Encomenda do cliente + último evento. Encomenda de outro cliente: 404.
    private function clientOrderWithEvent(array $client, int $orderId): array
    {
        $order = $this->repo->findOrder($orderId);
        if ($order === null || (int) $order['client_id'] !== (int) $client['id']) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        $event = $this->repo->latestEvent($orderId);
        if ($event === null) {
            throw ApiException::notFound('This order was not re-weighed.', 'NO_RTO');
        }
        return [$order, $event];
    }

    // Como acima, mas o evento tem de estar à espera de pagamento.
    private function openEvent(array $client, int $orderId): array
    {
        $this->deadline()->closeOverdue();   // passado o prazo, já não se pode pagar
        [$order, $event] = $this->clientOrderWithEvent($client, $orderId);
        if ($event['status'] === 'returned') {
            throw ApiException::conflict(
                'The payment deadline has passed or the parcel was already returned to the origin. The first payment is not refunded.',
                'NOT_ON_HOLD'
            );
        }
        if ($event['status'] !== 'awaiting_payment' || $order['status'] !== 'RTO') {
            throw ApiException::conflict('This order is not on hold (RTO).', 'NOT_ON_HOLD');
        }
        return [$order, $event];
    }

    private static function parcelJson(array $o): array
    {
        return [
            'order_id'           => (int) $o['id'],
            'status'             => $o['status'],
            'route_id'           => $o['route_id'] === null ? null : (int) $o['route_id'],
            'origin'             => [(float) $o['origin_lat'], (float) $o['origin_long']],
            'destination'        => [(float) $o['dest_lat'], (float) $o['dest_long']],
            'distance_km'        => (float) $o['distance_km'],
            'declared_weight_kg' => (float) $o['declared_weight_kg'],
            'declared_vol_m3'    => (float) $o['declared_vol_m3'],
            'actual_weight_kg'   => $o['actual_weight_kg'] === null ? null : (float) $o['actual_weight_kg'],
            'rto_status'         => $o['rto_status'],
            'can_weigh'          => in_array($o['status'], ReweighRepository::WEIGHABLE, true),
        ];
    }

    private static function pricingJson(array $c): array
    {
        return [
            'declared_weight_kg'   => $c['declared_weight_kg'],
            'actual_weight_kg'     => $c['actual_weight_kg'],
            'volumetric_weight_kg' => $c['volumetric_weight_kg'],
            'chargeable_before_kg' => $c['chargeable_before_kg'],
            'chargeable_after_kg'  => $c['chargeable_after_kg'],
            'old_price'            => $c['old_price'],
            'extra_fee'            => $c['extra_fee'],
            'return_fee'           => $c['return_fee'],
            'total_due'            => $c['total_due'],
        ];
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}

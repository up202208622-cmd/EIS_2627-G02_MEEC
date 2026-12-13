<?php
declare(strict_types=1);

namespace App\Repository;

// ===== WP4: repesagem e RTO (Guilherme) – acesso a dados =====
// Tabelas: reweigh_events (do WP4) e, só nas colunas do WP4, orders
// (actual_weight_kg, status 'RTO', price_total). Os pagamentos são do João:
// aqui só se CONTA quantos pagamentos 'rto_fee' já estão pagos.
// Todas as queries usam :marcadores (prepared statements), nunca valores colados no SQL.
final class ReweighRepository extends Repository
{
    // Estados em que o estafeta pode pesar a encomenda (enunciado: "Initiated" ou "In Progress")
    public const WEIGHABLE = ['Initiated', 'In Progress'];

    private const ORDER_COLUMNS = 'o.id, o.client_id, o.courier_id, o.route_id, o.status, o.origin_lat, o.origin_long,
                                   o.dest_lat, o.dest_long, o.distance_km, o.declared_weight_kg, o.declared_vol_m3,
                                   o.actual_weight_kg, o.price_total, o.created_at';

    public function findOrder(int $orderId): ?array
    {
        return $this->fetchOne('SELECT ' . self::ORDER_COLUMNS . ' FROM orders o WHERE o.id = :id', ['id' => $orderId]);
    }

    // Encomendas do estafeta que ainda estão com ele (para a página do estafeta),
    // com o estado do último evento de repesagem, se houver.
    public function parcelsOfCourier(int $courierId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::ORDER_COLUMNS . ',
                    (SELECT r.status FROM reweigh_events r WHERE r.order_id = o.id ORDER BY r.id DESC LIMIT 1) AS rto_status
               FROM orders o
              WHERE o.courier_id = :courier
                AND o.status IN (\'Initiated\', \'In Progress\', \'RTO\')
              ORDER BY o.created_at, o.id',
            ['courier' => $courierId]
        );
    }

    // Último evento de repesagem da encomenda (o que está em curso, se houver).
    public function latestEvent(int $orderId): ?array
    {
        return $this->fetchOne(
            'SELECT id, order_id, declared_weight_kg, actual_weight_kg, extra_fee, return_fee, status, created_at, resolved_at
               FROM reweigh_events
              WHERE order_id = :order
              ORDER BY id DESC
              LIMIT 1',
            ['order' => $orderId]
        );
    }

    // Peso real dentro do declarado: só se guarda o peso, a encomenda segue.
    public function saveActualWeight(int $orderId, float $actualKg): bool
    {
        return $this->execute(
            'UPDATE orders SET actual_weight_kg = :weight
              WHERE id = :id AND status IN (\'Initiated\', \'In Progress\')',
            ['weight' => $actualKg, 'id' => $orderId]
        ) === 1;
    }

    // Peso real acima do declarado: a encomenda passa a RTO.
    // O WHERE volta a confirmar o estado: se outro pedido mudou a encomenda entretanto,
    // nada muda (0 linhas) e o Service desfaz a transação.
    public function putOnHold(int $orderId, float $actualKg): bool
    {
        return $this->execute(
            'UPDATE orders SET actual_weight_kg = :weight, status = \'RTO\'
              WHERE id = :id AND status IN (\'Initiated\', \'In Progress\')',
            ['weight' => $actualKg, 'id' => $orderId]
        ) === 1;
    }

    public function createEvent(int $orderId, float $declaredKg, float $actualKg, float $extraFee, float $returnFee, string $now): int
    {
        return $this->insert(
            'INSERT INTO reweigh_events (order_id, declared_weight_kg, actual_weight_kg, extra_fee, return_fee, status, created_at)
             VALUES (:order, :declared, :actual, :extra, :ret, \'awaiting_payment\', :now)',
            ['order' => $orderId, 'declared' => $declaredKg, 'actual' => $actualKg,
             'extra' => $extraFee, 'ret' => $returnFee, 'now' => $now]
        );
    }

    // O evento em aberto já foi pago?
    // Cada evento resolvido como 'paid' gastou um pagamento 'rto_fee' pago. Se há mais pagamentos
    // pagos do que eventos já resolvidos, o evento em aberto também foi pago.
    // (Assim não dependemos de comparar datas entre o MySQL e o PHP.)
    public function openEventIsPaid(int $orderId): bool
    {
        $paid = (int) $this->fetchValue(
            'SELECT COUNT(*) FROM payments WHERE order_id = :order AND kind = \'rto_fee\' AND status = \'paid\'',
            ['order' => $orderId]
        );
        $used = (int) $this->fetchValue(
            'SELECT COUNT(*) FROM reweigh_events WHERE order_id = :order AND status = \'paid\'',
            ['order' => $orderId]
        );
        return $paid > $used;
    }

    // RTO à espera de pagamento criados até $cutoff (prazo ultrapassado).
    public function overdueEvents(string $cutoff): array
    {
        return $this->fetchAll(
            'SELECT id, order_id FROM reweigh_events
              WHERE status = \'awaiting_payment\' AND created_at <= :cutoff
              ORDER BY id',
            ['cutoff' => $cutoff]
        );
    }

    // Cliente pagou: o evento fica 'paid' e a encomenda volta à entrega.
    // Volta a 'In Progress' se a rota já arrancou (WP2), senão a 'Initiated'.
    // O preço total passa a incluir o que o cliente pagou a mais.
    public function release(int $eventId, int $orderId, float $amountPaid, string $now): bool
    {
        $event = $this->execute(
            'UPDATE reweigh_events SET status = \'paid\', resolved_at = :now
              WHERE id = :id AND status = \'awaiting_payment\'',
            ['now' => $now, 'id' => $eventId]
        );
        $order = $this->execute(
            'UPDATE orders
                SET status = CASE WHEN EXISTS (SELECT 1 FROM routes r WHERE r.id = orders.route_id AND r.status = \'in_progress\')
                                  THEN \'In Progress\' ELSE \'Initiated\' END,
                    price_total = price_total + :amount
              WHERE id = :id AND status = \'RTO\'',
            ['amount' => $amountPaid, 'id' => $orderId]
        );
        return $event === 1 && $order === 1;
    }

    // Cliente não paga: a encomenda volta à origem e fecha (Cancelled).
    public function returnToOrigin(int $eventId, int $orderId, string $now): bool
    {
        $event = $this->execute(
            'UPDATE reweigh_events SET status = \'returned\', resolved_at = :now
              WHERE id = :id AND status = \'awaiting_payment\'',
            ['now' => $now, 'id' => $eventId]
        );
        $order = $this->execute(
            'UPDATE orders SET status = \'Cancelled\' WHERE id = :id AND status = \'RTO\'',
            ['id' => $orderId]
        );
        // A cobrança RTO que ficou por pagar já não vai ser paga: fecha-se como 'failed'.
        $this->execute(
            'UPDATE payments SET status = \'failed\' WHERE order_id = :id AND kind = \'rto_fee\' AND status = \'pending\'',
            ['id' => $orderId]
        );
        return $event === 1 && $order === 1;
    }
}

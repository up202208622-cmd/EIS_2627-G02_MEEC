<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Gateway\MockGateway;
use App\Repository\OrderRepository;
use App\Repository\PaymentRepository;
use RuntimeException;

// ===== WP1: pagamento virtual com o MockGateway =====
// Fluxo:
//   1. O cliente carrega em "Pay" -> payOrder() -> createCharge() pede o pagamento ao gateway.
//   2. O cliente paga na página do MockGateway (ou escolhe o resultado no modo local).
//   3. A página chama verify(): o servidor pergunta ao gateway e grava 'paid' ou 'failed'.
//   4. Com um pagamento 'paid' do tipo 'order', a encomenda passa a aparecer aos
//      estafetas (OrderRepository::PAID). Antes disso nenhum estafeta a vê.
final class PaymentService
{
    public const KINDS = ['order', 'rto_fee'];

    public function __construct(
        private readonly PaymentRepository $payments = new PaymentRepository(),
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly MockGateway $gateway = new MockGateway()
    ) {
    }

    // ----- Cobrar um valor (usado aqui e pelo WP4 do Guilherme) -----
    // Uso no WP4: $charge = (new PaymentService())->createCharge($orderId, $r['total_due'], 'rto_fee');
    //             e mostrar ao cliente $charge['checkout_url'] (ou o modo local).
    // Devolve: payment_id, order_id, kind, amount, status, checkout_url, mode
    public function createCharge(int $orderId, float $amount, string $kind = 'order'): array
    {
        $amount = round($amount, 2);
        if (!in_array($kind, self::KINDS, true)) {
            throw ApiException::validation(['kind' => 'Unknown payment type.']);
        }
        if ($amount <= 0) {
            throw ApiException::validation(['amount' => 'The amount must be greater than 0.']);
        }
        if ($this->orders->findById($orderId) === null) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        if ($kind === 'order' && $this->payments->isPaid($orderId, 'order')) {
            throw ApiException::conflict('This order is already paid.', 'ALREADY_PAID');
        }

        // Reaproveita um pagamento pendente (o cliente carregou em "Pay" duas vezes).
        $pending = $this->payments->findPending($orderId, $kind);
        $paymentId = $pending !== null ? (int) $pending['id'] : $this->payments->create($orderId, $kind, $amount);

        try {
            $remote = $this->gateway->init($amount);
        } catch (RuntimeException $e) {
            throw new ApiException('PAYMENT_GATEWAY_ERROR', 'The payment service is not answering. Try again in a moment.', 502);
        }
        $this->payments->attachGateway($paymentId, $amount, $remote['payment_id']);

        return [
            'payment_id'   => $paymentId,
            'order_id'     => $orderId,
            'kind'         => $kind,
            'amount'       => $amount,
            'status'       => 'pending',
            'checkout_url' => $remote['payment_url'],
            'mode'         => $this->gateway->mode(),
        ];
    }

    // ----- O cliente paga a sua encomenda -----
    public function payOrder(int $orderId, array $client): array
    {
        $order = $this->orders->findById($orderId);
        if ($order === null || (int) $order['client_id'] !== (int) $client['id']) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        if ($order['status'] !== 'Pending') {
            throw ApiException::conflict('Only pending orders can be paid.', 'ORDER_NOT_PENDING');
        }
        // O valor vem sempre da BD, nunca do browser.
        return $this->createCharge($orderId, (float) $order['price_total'], 'order');
    }

    // ----- Confirmar o estado junto do gateway -----
    public function verify(int $paymentId, array $client): array
    {
        $payment = $this->mustOwn($paymentId, $client);
        if ($payment['status'] !== 'pending' || $payment['gateway_ref'] === null) {
            return self::toJson($payment);
        }

        try {
            $status = $this->gateway->status($payment['gateway_ref']);
        } catch (RuntimeException $e) {
            throw new ApiException('PAYMENT_GATEWAY_ERROR', 'Could not check the payment. Try again in a moment.', 502);
        }
        $this->apply($paymentId, $status);
        return self::toJson($this->payments->findById($paymentId));
    }

    // ----- Modo local (sem MockGateway): o cliente escolhe o resultado -----
    public function simulate(int $paymentId, array $client, string $result): array
    {
        if ($this->gateway->mode() !== 'local') {
            throw ApiException::conflict('Simulation is only available in local mode.', 'NOT_LOCAL_MODE');
        }
        if (!in_array($result, ['paid', 'failed'], true)) {
            throw ApiException::validation(['result' => 'Use "paid" or "failed".']);
        }
        $payment = $this->mustOwn($paymentId, $client);
        if ($payment['status'] === 'pending') {
            $this->apply($paymentId, $result);
        }
        return self::toJson($this->payments->findById($paymentId));
    }

    // Para os outros módulos: "esta encomenda já foi paga?"
    public function isPaid(int $orderId, string $kind = 'order'): bool
    {
        return $this->payments->isPaid($orderId, $kind);
    }

    private function apply(int $paymentId, string $status): void
    {
        if ($status === 'paid') {
            $this->payments->markPaid($paymentId, date('Y-m-d H:i:s'));
            // A partir daqui a encomenda já aparece aos estafetas: o despacho do Miguel
            // (DispatchRepository) só oferece encomendas com um pagamento 'paid'.
            // WP4 (Guilherme): num pagamento 'rto_fee', é aqui que se liberta a encomenda.
        } elseif ($status === 'failed') {
            $this->payments->markFailed($paymentId);
        }
    }

    // Pagamento de uma encomenda de outro cliente: 404.
    private function mustOwn(int $paymentId, array $client): array
    {
        $payment = $this->payments->findById($paymentId);
        if ($payment === null || (int) $payment['client_id'] !== (int) $client['id']) {
            throw ApiException::notFound('Payment not found.', 'PAYMENT_NOT_FOUND');
        }
        return $payment;
    }

    private static function toJson(array $p): array
    {
        return [
            'payment_id' => (int) $p['id'],
            'order_id'   => (int) $p['order_id'],
            'kind'       => $p['kind'],
            'amount'     => (float) $p['amount'],
            'status'     => $p['status'],
            'paid_at'    => $p['paid_at'],
        ];
    }
}

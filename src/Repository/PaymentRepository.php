<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Pagamentos (tabela payments) =====
// kind = 'order'   -> pagamento da encomenda (WP1)
// kind = 'rto_fee' -> diferença da repesagem + regresso (WP4, Guilherme)
final class PaymentRepository extends Repository
{
    // O pagamento e o cliente dono da encomenda (para confirmar permissões).
    public function findById(int $paymentId): ?array
    {
        return $this->fetchOne(
            'SELECT p.id, p.order_id, p.kind, p.amount, p.gateway_ref, p.status,
                    p.created_at, p.paid_at, o.client_id
               FROM payments p
               JOIN orders o ON o.id = p.order_id
              WHERE p.id = :id',
            ['id' => $paymentId]
        );
    }

    // Último pagamento ainda pendente desta encomenda e deste tipo
    // (para reaproveitar em vez de criar linhas repetidas).
    public function findPending(int $orderId, string $kind): ?array
    {
        return $this->fetchOne(
            'SELECT id, order_id, kind, amount, gateway_ref, status
               FROM payments
              WHERE order_id = :order AND kind = :kind AND status = \'pending\'
              ORDER BY id DESC
              LIMIT 1',
            ['order' => $orderId, 'kind' => $kind]
        );
    }

    public function isPaid(int $orderId, string $kind): bool
    {
        return $this->fetchOne(
            'SELECT 1 AS ok FROM payments
              WHERE order_id = :order AND kind = :kind AND status = \'paid\'
              LIMIT 1',
            ['order' => $orderId, 'kind' => $kind]
        ) !== null;
    }

    public function create(int $orderId, string $kind, float $amount): int
    {
        return $this->insert(
            'INSERT INTO payments (order_id, kind, amount, status) VALUES (:order, :kind, :amount, \'pending\')',
            ['order' => $orderId, 'kind' => $kind, 'amount' => $amount]
        );
    }

    // Guarda o id que o MockGateway deu a este pagamento (e o valor cobrado).
    public function attachGateway(int $paymentId, float $amount, string $gatewayRef): void
    {
        $this->execute(
            'UPDATE payments SET amount = :amount, gateway_ref = :ref WHERE id = :id AND status = \'pending\'',
            ['amount' => $amount, 'ref' => $gatewayRef, 'id' => $paymentId]
        );
    }

    // "AND status = 'pending'": um pagamento só fecha uma vez,
    // mesmo que cheguem dois pedidos de verificação ao mesmo tempo.
    public function markPaid(int $paymentId, string $now): bool
    {
        return $this->execute(
            'UPDATE payments SET status = \'paid\', paid_at = :now WHERE id = :id AND status = \'pending\'',
            ['now' => $now, 'id' => $paymentId]
        ) === 1;
    }

    public function markFailed(int $paymentId): bool
    {
        return $this->execute(
            'UPDATE payments SET status = \'failed\' WHERE id = :id AND status = \'pending\'',
            ['id' => $paymentId]
        ) === 1;
    }
}

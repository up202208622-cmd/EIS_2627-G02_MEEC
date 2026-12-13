<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Seguir encomenda (página inicial, sem login) =====
// Só devolve o estado: nunca moradas, coordenadas, nomes ou preços.
final class TrackRepository extends Repository
{
    public function findStatus(int $orderId): ?array
    {
        return $this->fetchOne(
            "SELECT o.id, o.status, (o.courier_id IS NOT NULL) AS has_courier,
                    EXISTS (SELECT 1 FROM payments p
                             WHERE p.order_id = o.id AND p.kind = 'order' AND p.status = 'paid') AS paid
               FROM orders o
              WHERE o.id = :id",
            ['id' => $orderId]
        );
    }
}

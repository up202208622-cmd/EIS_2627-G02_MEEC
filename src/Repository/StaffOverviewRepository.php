<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Staff: encomendas, rotas e provas de entrega (só leitura) =====
// Alimenta as secções "Orders and routes" e "Proof of delivery" da página do Staff.
final class StaffOverviewRepository extends Repository
{
    private const LIMIT = 500;

    public function orders(): array
    {
        return $this->fetchAll(
            'SELECT o.id, o.status, o.route_id, o.route_sequence, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.declared_weight_kg, o.actual_weight_kg, o.attempt, o.created_at, o.delivered_at,
                    c.name AS client_name, k.name AS courier_name,
                    d.failed_attempts AS code_failed_attempts, d.used_at AS code_used_at
               FROM orders o
               JOIN users c ON c.id = o.client_id
               LEFT JOIN users k ON k.id = o.courier_id
               LEFT JOIN delivery_codes d ON d.order_id = o.id
              ORDER BY o.id DESC
              LIMIT ' . self::LIMIT
        );
    }

    public function routes(): array
    {
        return $this->fetchAll(
            'SELECT r.id, r.status, r.created_at, k.name AS courier_name, v.model, v.license_plate
               FROM routes r
               JOIN users k ON k.id = r.courier_id
               JOIN vehicles v ON v.id = r.vehicle_id
              ORDER BY r.id DESC
              LIMIT ' . self::LIMIT
        );
    }

    public function proofs(): array
    {
        return $this->fetchAll(
            'SELECT order_id, type, delivered_at FROM proofs_of_delivery
              ORDER BY delivered_at DESC
              LIMIT ' . self::LIMIT
        );
    }

    public function proofFile(int $orderId): ?array
    {
        return $this->fetchOne('SELECT type, file FROM proofs_of_delivery WHERE order_id = :id', ['id' => $orderId]);
    }
}

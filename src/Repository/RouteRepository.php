<?php
declare(strict_types=1);

namespace App\Repository;

// ===== DAL do WP2: rotas =====
// Só SQL (com prepared statements). Nenhuma regra de negócio aqui.
final class RouteRepository extends Repository
{
    private const ORDER_COLUMNS = 'o.id, o.client_id, o.courier_id, o.route_id, o.route_sequence, o.origin_lat, o.origin_long,
                                   o.dest_lat, o.dest_long, o.distance_km, o.declared_weight_kg, o.declared_vol_m3,
                                   o.price_total, o.status, o.created_at';

    /** Encomendas que o estafeta pode juntar: aceites por ele, pagas e ainda sem rota. */
    public function availableOrders(int $courierId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE o.courier_id = :courier
                AND o.status = \'Initiated\'
                AND o.route_id IS NULL
                AND EXISTS (SELECT 1 FROM payments p
                             WHERE p.order_id = o.id AND p.kind = \'order\' AND p.status = \'paid\')
              ORDER BY o.id',
            ['courier' => $courierId]
        );
    }

    /** As encomendas pedidas que ESTÃO disponíveis (as que faltarem na resposta não podem entrar). */
    public function availableOrdersByIds(int $courierId, array $ids): array
    {
        $params = ['courier' => $courierId];
        $marks = [];
        foreach (array_values($ids) as $i => $id) {
            $params['id' . $i] = $id;
            $marks[] = ':id' . $i;
        }
        if ($marks === []) {
            return [];
        }
        return $this->fetchAll(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE o.courier_id = :courier
                AND o.status = \'Initiated\'
                AND o.route_id IS NULL
                AND EXISTS (SELECT 1 FROM payments p
                             WHERE p.order_id = o.id AND p.kind = \'order\' AND p.status = \'paid\')
                AND o.id IN (' . implode(', ', $marks) . ')
              ORDER BY o.id',
            $params
        );
    }

    /** Veículo com a capacidade do tipo (vem de vehicle_types). */
    public function findVehicle(int $vehicleId): ?array
    {
        return $this->fetchOne(
            'SELECT v.id, v.courier_id, v.license_plate, v.model, v.approval_status,
                    v.insurance_expiry_date, v.inspection_expiry_date,
                    vt.type_name, vt.max_weight_kg, vt.max_vol_m3
               FROM vehicles v
               JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
              WHERE v.id = :id',
            ['id' => $vehicleId]
        );
    }

    /** Última posição conhecida do estafeta (última entrega concluída; senão users.last_lat/last_long). */
    public function lastKnownLocation(int $courierId): ?array
    {
        $row = $this->fetchOne(
            'SELECT dest_lat AS lat, dest_long AS long_
               FROM orders
              WHERE courier_id = :courier AND status = \'Completed\' AND delivered_at IS NOT NULL
              ORDER BY delivered_at DESC, id DESC
              LIMIT 1',
            ['courier' => $courierId]
        );
        if ($row === null) {
            $row = $this->fetchOne(
                'SELECT last_lat AS lat, last_long AS long_ FROM users WHERE id = :id AND last_lat IS NOT NULL AND last_long IS NOT NULL',
                ['id' => $courierId]
            );
        }
        return $row === null ? null : ['lat' => (float) $row['lat'], 'long' => (float) $row['long_']];
    }

    /** Cria a rota e prende-lhe as encomendas, tudo ou nada. Devolve o id, ou null se uma encomenda mudou entretanto. */
    public function createWithOrders(int $courierId, int $vehicleId, float $weight, float $volume, array $pickupOrder, string $now): ?int
    {
        return $this->transaction(function () use ($courierId, $vehicleId, $weight, $volume, $pickupOrder, $now): ?int {
            $routeId = $this->insert(
                'INSERT INTO routes (courier_id, vehicle_id, status, total_weight_kg, total_vol_m3, created_at)
                 VALUES (:courier, :vehicle, \'planned\', :weight, :volume, :created)',
                ['courier' => $courierId, 'vehicle' => $vehicleId, 'weight' => $weight, 'volume' => $volume, 'created' => $now]
            );
            foreach (array_values($pickupOrder) as $i => $orderId) {
                // As condições repetem-se de propósito: se entretanto outro pedido já levou
                // a encomenda, nenhuma linha muda e a rota é desfeita (rollback).
                $changed = $this->execute(
                    'UPDATE orders SET route_id = :route, route_sequence = :seq
                      WHERE id = :id AND courier_id = :courier AND status = \'Initiated\' AND route_id IS NULL',
                    ['route' => $routeId, 'seq' => $i + 1, 'id' => $orderId, 'courier' => $courierId]
                );
                if ($changed !== 1) {
                    throw new \RuntimeException('order-changed');
                }
            }
            return $routeId;
        });
    }

    public function findRoute(int $routeId): ?array
    {
        return $this->fetchOne(
            'SELECT r.id, r.courier_id, r.vehicle_id, r.status, r.total_weight_kg, r.total_vol_m3,
                    r.created_at, r.started_at, r.completed_at,
                    v.license_plate, v.model, vt.type_name, vt.max_weight_kg, vt.max_vol_m3
               FROM routes r
               JOIN vehicles v ON v.id = r.vehicle_id
               JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
              WHERE r.id = :id',
            ['id' => $routeId]
        );
    }

    /** Entregas já concluídas pelo estafeta, das mais recentes para as mais antigas. */
    public function completedOrders(int $courierId, int $limit): array
    {
        return $this->fetchAll(
            'SELECT o.id, o.route_id, o.distance_km, o.declared_weight_kg, o.declared_vol_m3, o.actual_weight_kg,
                    o.price_total, o.delivered_at
               FROM orders o
              WHERE o.courier_id = :courier AND o.status = \'Completed\'
              ORDER BY o.delivered_at DESC, o.id DESC
              LIMIT ' . max(1, min(200, $limit)),
            ['courier' => $courierId]
        );
    }

    public function listRoutes(int $courierId): array
    {
        return $this->fetchAll(
            'SELECT r.id, r.status, r.total_weight_kg, r.total_vol_m3, r.created_at, r.started_at, r.completed_at,
                    v.license_plate, v.model, vt.type_name,
                    (SELECT COUNT(*) FROM orders o WHERE o.route_id = r.id) AS orders_count
               FROM routes r
               JOIN vehicles v ON v.id = r.vehicle_id
               JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
              WHERE r.courier_id = :courier
              ORDER BY r.id DESC',
            ['courier' => $courierId]
        );
    }

    /** Encomendas de várias rotas de uma vez (para calcular a distância de cada uma na lista). */
    public function ordersForRoutes(array $routeIds): array
    {
        if ($routeIds === []) {
            return [];
        }
        $params = [];
        $holders = [];
        foreach (array_values($routeIds) as $i => $id) {
            $holders[] = ':r' . $i;
            $params['r' . $i] = (int) $id;
        }
        return $this->fetchAll(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM orders o WHERE o.route_id IN (' . implode(', ', $holders) . ')
              ORDER BY o.route_id, o.route_sequence, o.id',
            $params
        );
    }

    /** Encomendas da rota pela ordem de recolha (route_sequence). */
    public function routeOrders(int $routeId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM orders o WHERE o.route_id = :route ORDER BY o.route_sequence, o.id',
            ['route' => $routeId]
        );
    }

    public function hasActiveRoute(int $courierId): bool
    {
        return (int) $this->fetchValue(
            'SELECT COUNT(*) FROM routes WHERE courier_id = :courier AND status = \'in_progress\'',
            ['courier' => $courierId]
        ) > 0;
    }

    /**
     * Arranca a rota: passa a in_progress e as encomendas Initiated passam a In Progress.
     * Devolve 'started', 'active' (já há outra rota em curso) ou 'not_planned'.
     * O UPDATE à linha do estafeta bloqueia-a até ao fim da transação: dois pedidos "start"
     * ao mesmo tempo ficam em fila e o segundo já vê a primeira rota em curso.
     */
    public function start(int $routeId, int $courierId, string $now): string
    {
        return (string) $this->transaction(function () use ($routeId, $courierId, $now): string {
            $this->execute('UPDATE users SET id = id WHERE id = :c', ['c' => $courierId]);
            if ($this->hasActiveRoute($courierId)) {
                return 'active';
            }
            $changed = $this->execute(
                'UPDATE routes SET status = \'in_progress\', started_at = :now
                  WHERE id = :id AND courier_id = :courier AND status = \'planned\'',
                ['now' => $now, 'id' => $routeId, 'courier' => $courierId]
            );
            if ($changed !== 1) {
                return 'not_planned';
            }
            $this->execute(
                'UPDATE orders SET status = \'In Progress\' WHERE route_id = :route AND status = \'Initiated\'',
                ['route' => $routeId]
            );
            return 'started';
        });
    }

    /** Desfaz uma rota que ainda não arrancou: as encomendas ficam livres outra vez. */
    public function cancelPlanned(int $routeId, int $courierId): bool
    {
        return (bool) $this->transaction(function () use ($routeId, $courierId): bool {
            $exists = (int) $this->fetchValue(
                'SELECT COUNT(*) FROM routes WHERE id = :id AND courier_id = :courier AND status = \'planned\'',
                ['id' => $routeId, 'courier' => $courierId]
            );
            if ($exists !== 1) {
                return false;
            }
            $this->execute('UPDATE orders SET route_id = NULL, route_sequence = NULL WHERE route_id = :route', ['route' => $routeId]);
            $this->execute('DELETE FROM routes WHERE id = :id', ['id' => $routeId]);
            return true;
        });
    }

    /**
     * Fecha as rotas em curso cujas encomendas já foram todas resolvidas
     * (entregues no e-POD pelo WP5, ou canceladas). Uma encomenda em RTO conta como por resolver.
     */
    public function completeFinishedRoutes(int $courierId, string $now): int
    {
        return $this->execute(
            'UPDATE routes SET status = \'completed\', completed_at = :now
              WHERE courier_id = :courier AND status = \'in_progress\'
                AND EXISTS (SELECT 1 FROM orders o WHERE o.route_id = routes.id)
                AND NOT EXISTS (SELECT 1 FROM orders o
                                 WHERE o.route_id = routes.id AND o.status IN (\'Initiated\', \'In Progress\', \'RTO\'))',
            ['now' => $now, 'courier' => $courierId]
        );
    }
}

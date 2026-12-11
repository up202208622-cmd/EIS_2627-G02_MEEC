<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Encomendas (tabelas orders e order_products) =====
// Regra do WP1: uma encomenda só "existe" para os estafetas depois de ter
// um pagamento 'paid' do tipo 'order'. Essa condição está em PAID, abaixo,
// e é usada em todas as queries para estafetas.
final class OrderRepository extends Repository
{
    public const PAID = 'EXISTS (SELECT 1 FROM payments p
                                  WHERE p.order_id = o.id AND p.kind = \'order\' AND p.status = \'paid\')';

    // Estados em que a encomenda já acabou (vão para o histórico do cliente).
    public const FINAL_STATUSES = ['Completed', 'Cancelled'];

    public function findById(int $orderId): ?array
    {
        return $this->fetchOne(
            'SELECT o.*, ' . self::PAID . ' AS paid FROM orders o WHERE o.id = :id',
            ['id' => $orderId]
        );
    }

    // Encomendas de um cliente, com o nome do estafeta, o veículo da rota
    // e o estado do último pagamento.
    public function findByClient(int $clientId, ?int $orderId = null): array
    {
        $sql = 'SELECT o.id, o.status, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                       o.distance_km, o.declared_weight_kg, o.declared_vol_m3, o.actual_weight_kg,
                       o.price_total, o.created_at, o.delivered_at,
                       c.name AS courier_name,
                       vt.type_name AS vehicle_type, v.license_plate AS vehicle_plate,
                       ' . self::PAID . ' AS paid,
                       (SELECT p.status FROM payments p
                         WHERE p.order_id = o.id AND p.kind = \'order\'
                         ORDER BY p.id DESC LIMIT 1) AS payment_status
                  FROM orders o
                  LEFT JOIN users c          ON c.id = o.courier_id
                  LEFT JOIN routes r         ON r.id = o.route_id
                  LEFT JOIN vehicles v       ON v.id = r.vehicle_id
                  LEFT JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
                 WHERE o.client_id = :client';
        $params = ['client' => $clientId];
        if ($orderId !== null) {
            $sql .= ' AND o.id = :id';
            $params['id'] = $orderId;
        }
        return $this->fetchAll($sql . ' ORDER BY o.created_at DESC, o.id DESC', $params);
    }

    // Produtos de várias encomendas: [order_id => [ {id, description, quantity}, ... ]]
    public function productsOf(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $params = [];
        $marks = [];
        foreach (array_values($orderIds) as $i => $id) {
            $marks[] = ':o' . $i;
            $params['o' . $i] = (int) $id;
        }
        $rows = $this->fetchAll(
            'SELECT op.order_id, p.id, p.description, op.quantity
               FROM order_products op
               JOIN products p ON p.id = op.product_id
              WHERE op.order_id IN (' . implode(', ', $marks) . ')
              ORDER BY op.order_id, p.description',
            $params
        );
        $byOrder = [];
        foreach ($rows as $row) {
            $byOrder[(int) $row['order_id']][] = [
                'id'          => (int) $row['id'],
                'description' => $row['description'],
                'quantity'    => (int) $row['quantity'],
            ];
        }
        return $byOrder;
    }

    public function create(int $clientId, array $data): int
    {
        return $this->insert(
            'INSERT INTO orders (client_id, origin_lat, origin_long, dest_lat, dest_long,
                                 distance_km, declared_weight_kg, declared_vol_m3, price_total, status)
             VALUES (:client, :olat, :olong, :dlat, :dlong, :km, :weight, :volume, :price, \'Pending\')',
            [
                'client' => $clientId,
                'olat'   => $data['origin_lat'],
                'olong'  => $data['origin_long'],
                'dlat'   => $data['dest_lat'],
                'dlong'  => $data['dest_long'],
                'km'     => $data['distance_km'],
                'weight' => $data['weight_kg'],
                'volume' => $data['volume_m3'],
                'price'  => $data['price_total'],
            ]
        );
    }

    public function addProduct(int $orderId, int $productId, int $quantity): void
    {
        $this->execute(
            'INSERT INTO order_products (order_id, product_id, quantity) VALUES (:order, :product, :qty)',
            ['order' => $orderId, 'product' => $productId, 'qty' => $quantity]
        );
    }

    // "AND status = 'Pending'": se o estado mudou entretanto, não cancela.
    public function cancel(int $orderId): bool
    {
        return $this->execute(
            'UPDATE orders SET status = \'Cancelled\' WHERE id = :id AND status = \'Pending\'',
            ['id' => $orderId]
        ) === 1;
    }

    // ----- Para os estafetas (WP2 do Rafael e WP3 do Miguel) -----
    // Encomendas pagas, ainda sem estafeta e fora de rotas, com peso e volume.
    public function findPaidUnassigned(): array
    {
        return $this->fetchAll(
            'SELECT o.id, o.client_id, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.distance_km, o.declared_weight_kg, o.declared_vol_m3, o.price_total, o.created_at
               FROM orders o
              WHERE o.status = \'Pending\'
                AND o.courier_id IS NULL
                AND o.route_id IS NULL
                AND ' . self::PAID . '
              ORDER BY o.created_at, o.id'
        );
    }

    // Maior capacidade de todos os tipos de veículo: uma encomenda maior
    // do que isto nunca caberia em nenhum veículo.
    public function largestVehicleCapacity(): ?array
    {
        return $this->fetchOne(
            'SELECT MAX(max_weight_kg) AS max_weight_kg, MAX(max_vol_m3) AS max_vol_m3 FROM vehicle_types'
        );
    }
}

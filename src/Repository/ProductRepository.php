<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Produtos do cliente (tabela products) =====
// Todas as queries filtram por client_id: um cliente nunca vê nem altera
// os produtos de outro.
final class ProductRepository extends Repository
{
    // Colunas devolvidas à página. in_active_order / in_any_order dizem
    // se o produto pode ser removido (ver ProductService::delete).
    private const SELECT = '
        SELECT p.id, p.description, p.category, p.weight_kg, p.volume_m3, p.created_at,
               EXISTS (SELECT 1 FROM order_products op
                         JOIN orders o ON o.id = op.order_id
                        WHERE op.product_id = p.id
                          AND o.status NOT IN (\'Completed\', \'Cancelled\')) AS in_active_order,
               EXISTS (SELECT 1 FROM order_products op
                        WHERE op.product_id = p.id) AS in_any_order
          FROM products p';

    public function findByClient(int $clientId): array
    {
        return $this->fetchAll(
            self::SELECT . ' WHERE p.client_id = :client ORDER BY p.created_at, p.id',
            ['client' => $clientId]
        );
    }

    public function findForClient(int $productId, int $clientId): ?array
    {
        return $this->fetchOne(
            self::SELECT . ' WHERE p.id = :id AND p.client_id = :client',
            ['id' => $productId, 'client' => $clientId]
        );
    }

    // Vários produtos de uma vez (para criar uma encomenda).
    // Devolve só os que são deste cliente, indexados pelo id.
    public function findManyForClient(array $productIds, int $clientId): array
    {
        if ($productIds === []) {
            return [];
        }
        // Um marcador :p0, :p1, ... por id: continua a ser uma query parametrizada.
        $params = ['client' => $clientId];
        $marks = [];
        foreach (array_values($productIds) as $i => $id) {
            $marks[] = ':p' . $i;
            $params['p' . $i] = (int) $id;
        }
        $rows = $this->fetchAll(
            'SELECT id, description, weight_kg, volume_m3
               FROM products
              WHERE client_id = :client AND id IN (' . implode(', ', $marks) . ')',
            $params
        );
        return array_column($rows, null, 'id');
    }

    public function create(int $clientId, array $data): int
    {
        return $this->insert(
            'INSERT INTO products (client_id, description, category, weight_kg, volume_m3)
             VALUES (:client, :description, :category, :weight, :volume)',
            [
                'client'      => $clientId,
                'description' => $data['description'],
                'category'    => $data['category'],
                'weight'      => $data['weight_kg'],
                'volume'      => $data['volume_m3'],
            ]
        );
    }

    public function update(int $productId, int $clientId, array $data): void
    {
        $this->execute(
            'UPDATE products
                SET description = :description, category = :category,
                    weight_kg = :weight, volume_m3 = :volume
              WHERE id = :id AND client_id = :client',
            [
                'description' => $data['description'],
                'category'    => $data['category'],
                'weight'      => $data['weight_kg'],
                'volume'      => $data['volume_m3'],
                'id'          => $productId,
                'client'      => $clientId,
            ]
        );
    }

    public function delete(int $productId, int $clientId): bool
    {
        return $this->execute(
            'DELETE FROM products WHERE id = :id AND client_id = :client',
            ['id' => $productId, 'client' => $clientId]
        ) === 1;
    }
}

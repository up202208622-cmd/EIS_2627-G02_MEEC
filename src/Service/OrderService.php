<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;

// ===== Encomendas do cliente (RF-07, RF-10, RF-11) =====
// Uma encomenda nova fica 'Pending' e só passa a ser vista pelos estafetas
// depois de paga (WP1, ver PaymentService).
final class OrderService
{
    private const MAX_QUANTITY = 99;

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly ProductRepository $products = new ProductRepository(),
        private readonly PricingService $pricing = new PricingService()
    ) {
    }

    // Todas as encomendas do cliente (a página separa ativas e histórico pelo campo "active").
    public function listForClient(int $clientId): array
    {
        return $this->withProducts($this->orders->findByClient($clientId));
    }

    public function findForClient(int $orderId, int $clientId): array
    {
        $rows = $this->orders->findByClient($clientId, $orderId);
        if ($rows === []) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        return $this->withProducts($rows)[0];
    }

    // Preço antes de criar a encomenda (a página mostra-o enquanto o cliente preenche).
    public function estimate(int $clientId, array $input): array
    {
        $draft = $this->validate($clientId, $input);
        return $this->priceOf($draft);
    }

    // Cria a encomenda. O preço é sempre calculado aqui, no servidor:
    // nunca se aceita um preço vindo do browser.
    public function create(int $clientId, array $input): array
    {
        $draft = $this->validate($clientId, $input);
        $price = $this->priceOf($draft);

        // Encomenda e produtos juntos numa transação: ou fica tudo, ou nada.
        $orderId = $this->orders->transaction(function () use ($clientId, $draft, $price): int {
            $orderId = $this->orders->create($clientId, $draft['point'] + [
                'distance_km' => $price['distance_km'],
                'weight_kg'   => $price['weight_kg'],
                'volume_m3'   => $price['volume_m3'],
                'price_total' => $price['total'],
            ]);
            foreach ($draft['items'] as $productId => $quantity) {
                $this->orders->addProduct($orderId, $productId, $quantity);
            }
            return $orderId;
        });

        return $this->findForClient($orderId, $clientId) + ['price' => $price];
    }

    // O cliente só cancela enquanto ninguém pegou na encomenda e antes de pagar.
    public function cancel(int $orderId, int $clientId): array
    {
        $order = $this->findForClient($orderId, $clientId);
        if ($order['status'] !== 'Pending') {
            throw ApiException::conflict('Only pending orders can be cancelled.', 'ORDER_NOT_PENDING');
        }
        if ($order['paid']) {
            throw ApiException::conflict('This order is already paid. Contact the staff to cancel it.', 'ORDER_ALREADY_PAID');
        }
        if (!$this->orders->cancel($orderId)) {
            throw ApiException::conflict('Only pending orders can be cancelled.', 'ORDER_NOT_PENDING');
        }
        return $this->findForClient($orderId, $clientId);
    }

    // ----- Para os estafetas (WP2/WP3): só encomendas pagas -----
    // Uso no PHP: (new OrderService())->availableForCouriers();
    public function availableForCouriers(): array
    {
        return array_map(static fn (array $o): array => [
            'id'                 => (int) $o['id'],
            'client_id'          => (int) $o['client_id'],
            'origin'             => [(float) $o['origin_lat'], (float) $o['origin_long']],
            'dest'               => [(float) $o['dest_lat'], (float) $o['dest_long']],
            'distance_km'        => (float) $o['distance_km'],
            'declared_weight_kg' => (float) $o['declared_weight_kg'],
            'declared_vol_m3'    => (float) $o['declared_vol_m3'],
            'price_total'        => (float) $o['price_total'],
            'created_at'         => $o['created_at'],
        ], $this->orders->findPaidUnassigned());
    }

    // ----- Validação do pedido (igual para estimar e para criar) -----
    // Corpo: { origin_lat, origin_long, dest_lat, dest_long,
    //          products: [ {"id": 1, "quantity": 2}, ... ] }
    private function validate(int $clientId, array $input): array
    {
        $errors = [];
        $point = [];
        foreach (['origin_lat' => 90, 'origin_long' => 180, 'dest_lat' => 90, 'dest_long' => 180] as $field => $limit) {
            $value = ProductService::number($input[$field] ?? null);
            if ($value === null) {
                $errors[$field] = 'Enter a number.';
            } elseif (abs($value) > $limit) {
                $errors[$field] = "Must be between -{$limit} and {$limit}.";
            } else {
                $point[$field] = round($value, 6);
            }
        }
        if (count($point) === 4
            && $point['origin_lat'] === $point['dest_lat']
            && $point['origin_long'] === $point['dest_long']) {
            $errors['dest_lat'] = 'The destination must be different from the origin.';
        }

        // Produtos: [id => quantidade]. Aceita também uma lista simples de ids [1, 3].
        $items = [];
        foreach ((array) ($input['products'] ?? []) as $item) {
            $id = (int) (is_array($item) ? ($item['id'] ?? 0) : $item);
            $qty = is_array($item) ? (int) ($item['quantity'] ?? 1) : 1;
            if ($id <= 0 || $qty < 1 || $qty > self::MAX_QUANTITY || isset($items[$id])) {
                $errors['products'] = 'Check the selected products and quantities.';
                break;
            }
            $items[$id] = $qty;
        }
        if ($items === [] && !isset($errors['products'])) {
            $errors['products'] = 'Select at least one product.';
        }

        // Só pode usar produtos seus.
        $owned = $this->products->findManyForClient(array_keys($items), $clientId);
        if (!isset($errors['products']) && count($owned) !== count($items)) {
            $errors['products'] = 'Some of the selected products are not yours.';
        }

        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        // Peso e volume totais = soma de (valor × quantidade).
        $weight = 0.0;
        $volume = 0.0;
        foreach ($items as $id => $qty) {
            $weight += (float) $owned[$id]['weight_kg'] * $qty;
            $volume += (float) $owned[$id]['volume_m3'] * $qty;
        }

        // Tem de caber pelo menos no maior veículo da empresa.
        $max = $this->orders->largestVehicleCapacity();
        if ($max !== null && $max['max_weight_kg'] !== null
            && ($weight > (float) $max['max_weight_kg'] || $volume > (float) $max['max_vol_m3'])) {
            throw ApiException::validation(
                ['products' => sprintf('Too big: our largest vehicle carries %s kg and %s m³.',
                    (float) $max['max_weight_kg'], (float) $max['max_vol_m3'])],
                'The order does not fit in any vehicle.'
            );
        }

        return ['point' => $point, 'items' => $items, 'weight_kg' => $weight, 'volume_m3' => $volume];
    }

    private function priceOf(array $draft): array
    {
        $p = $draft['point'];
        return $this->pricing->estimate(
            $p['origin_lat'], $p['origin_long'], $p['dest_lat'], $p['dest_long'],
            $draft['weight_kg'], $draft['volume_m3']
        );
    }

    // Junta os produtos a cada encomenda e converte os números.
    private function withProducts(array $rows): array
    {
        $products = $this->orders->productsOf(array_column($rows, 'id'));
        return array_map(static fn (array $o): array => [
            'id'                 => (int) $o['id'],
            'status'             => $o['status'],
            'active'             => !in_array($o['status'], OrderRepository::FINAL_STATUSES, true),
            'origin'             => [(float) $o['origin_lat'], (float) $o['origin_long']],
            'dest'               => [(float) $o['dest_lat'], (float) $o['dest_long']],
            'distance_km'        => (float) $o['distance_km'],
            'declared_weight_kg' => (float) $o['declared_weight_kg'],
            'declared_vol_m3'    => (float) $o['declared_vol_m3'],
            'actual_weight_kg'   => $o['actual_weight_kg'] === null ? null : (float) $o['actual_weight_kg'],
            'price_total'        => (float) $o['price_total'],
            'paid'               => (int) $o['paid'] === 1,
            'payment_status'     => $o['payment_status'],
            'courier'            => $o['courier_name'],
            'vehicle'            => $o['vehicle_plate'] === null ? null : $o['vehicle_type'] . ' · ' . $o['vehicle_plate'],
            'products'           => $products[(int) $o['id']] ?? [],
            'created_at'         => $o['created_at'],
            'delivered_at'       => $o['delivered_at'],
        ], $rows);
    }
}

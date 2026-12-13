<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Gateway\OsrmClient;
use App\Repository\RouteRepository;

// ===== WP2 – rotas agrupadas (route pooling) =====
// Camada de negócio: o estafeta escolhe várias encomendas já aceites e junta-as numa só rota.
//
//   1. Validar o pedido (veículo dele, encomendas disponíveis).
//   2. Validar a CAPACIDADE: soma do peso (kg) e do volume (m³) das encomendas contra o
//      limite do tipo de veículo (vehicle_types). Se passar, a rota é recusada.
//   3. Ordenar as paragens (RoutePlanner) e pedir ao OSRM o percurso real (OsrmClient).
//   4. Guardar a rota (routes) e ligar-lhe as encomendas (orders.route_id e route_sequence).
final class RouteService
{
    private const MAX_ORDERS = 20;
    private const EPSILON = 1e-9;

    public function __construct(
        private readonly RouteRepository $routes = new RouteRepository(),
        private readonly OsrmClient $osrm = new OsrmClient(),
        private readonly Clock $clock = new Clock(),
        private ?RtoDeadlineService $rtoDeadline = null
    ) {
    }

    // Encomendas em RTO com o prazo ultrapassado voltam à origem e saem da rota (a rota pode então fechar).
    private function closeOverdueRto(): void
    {
        $this->rtoDeadline ??= new RtoDeadlineService(new \App\Repository\ReweighRepository(), new \App\Repository\SettingsRepository(), $this->clock);
        $this->rtoDeadline->closeOverdue();
    }

    // ----------------------------------------------------------------
    // Leituras
    // ----------------------------------------------------------------

    /** Encomendas que o estafeta pode juntar numa rota. */
    public function availableOrders(int $courierId): array
    {
        return ['orders' => array_map([$this, 'orderView'], $this->routes->availableOrders($courierId))];
    }

    public function list(int $courierId): array
    {
        $this->closeOverdueRto();
        $this->routes->completeFinishedRoutes($courierId, $this->clock->nowString());
        $items = [];
        $rows = $this->routes->listRoutes($courierId);
        // Uma só consulta com as encomendas de todas as rotas; a distância da lista é aproximada
        // (linha reta x1.3, sem chamar o OSRM). O traçado exato vem ao abrir a rota.
        $byRoute = [];
        foreach ($this->routes->ordersForRoutes(array_map(static fn (array $r): int => (int) $r['id'], $rows)) as $o) {
            $byRoute[(int) $o['route_id']][] = $o;
        }
        foreach ($rows as $r) {
            $orders = $byRoute[(int) $r['id']] ?? [];
            $points = array_map(
                static fn (array $s): array => ['lat' => $s['lat'], 'long' => $s['long']],
                RoutePlanner::stops($orders, array_map(static fn (array $o): int => (int) $o['id'], $orders))
            );
            $approx = $this->osrm->estimateRoute($points);
            $items[] = [
                'id'            => (int) $r['id'],
                'status'        => $r['status'],
                'vehicle'       => ['license_plate' => $r['license_plate'], 'model' => $r['model'], 'type' => $r['type_name']],
                'orders_count'  => (int) $r['orders_count'],
                'weight_kg'     => (float) $r['total_weight_kg'],
                'volume_m3'     => (float) $r['total_vol_m3'],
                'distance_km'   => $approx['distance_km'],
                'duration_min'  => $approx['duration_min'],
                'created_at'    => $r['created_at'],
                'started_at'    => $r['started_at'],
                'completed_at'  => $r['completed_at'],
            ];
        }
        return ['routes' => $items];
    }

    /** Uma rota com paragens, capacidade e o traçado para o mapa. */
    /** Histórico: encomendas que este estafeta já entregou (código de entrega confirmado). */
    public function completedOrders(int $courierId): array
    {
        $items = [];
        foreach ($this->routes->completedOrders($courierId, 100) as $o) {
            $items[] = [
                'id'           => (int) $o['id'],
                'route_id'     => $o['route_id'] !== null ? (int) $o['route_id'] : null,
                'trip_km'      => (float) $o['distance_km'],
                'weight_kg'    => (float) ($o['actual_weight_kg'] ?? $o['declared_weight_kg']),
                'volume_m3'    => (float) $o['declared_vol_m3'],
                'price_total'  => (float) $o['price_total'],
                'delivered_at' => $o['delivered_at'],
            ];
        }
        return ['orders' => $items];
    }

    public function show(int $courierId, int $routeId): array
    {
        $this->closeOverdueRto();
        $this->routes->completeFinishedRoutes($courierId, $this->clock->nowString());
        $route = $this->ownRoute($courierId, $routeId);
        $orders = $this->routes->routeOrders($routeId);

        $pickupOrder = array_map(static fn (array $o): int => (int) $o['id'], $orders);   // já vêm por route_sequence
        $plan = $this->plan($orders, $pickupOrder);

        return ['route' => [
            'id'         => (int) $route['id'],
            'status'     => $route['status'],
            'vehicle'    => $this->vehicleView($route, (int) $route['vehicle_id']),
            'capacity'   => $this->capacity($orders, (float) $route['max_weight_kg'], (float) $route['max_vol_m3']),
            'orders'     => array_map([$this, 'orderView'], $orders),
            'created_at' => $route['created_at'],
            'started_at' => $route['started_at'],
            'completed_at' => $route['completed_at'],
        ] + $plan];
    }

    // ----------------------------------------------------------------
    // Pré-visualização e criação
    // ----------------------------------------------------------------

    /** Simula a rota sem a guardar: o ecrã mostra já se cabe e como fica no mapa. */
    public function preview(int $courierId, array $input): array
    {
        [$vehicle, $orders] = $this->validateSelection($courierId, $input);
        return ['preview' => $this->buildPlan($courierId, $vehicle, $orders)];
    }

    public function create(int $courierId, array $input): array
    {
        [$vehicle, $orders] = $this->validateSelection($courierId, $input);
        $plan = $this->buildPlan($courierId, $vehicle, $orders);

        if (!$plan['capacity']['fits']) {
            $message = $this->overCapacityMessage($plan['capacity'], (string) $vehicle['type_name']);
            throw new ApiException('ROUTE_OVER_CAPACITY', $message, 422, ['order_ids' => $message]);
        }

        try {
            $routeId = $this->routes->createWithOrders(
                $courierId,
                (int) $vehicle['id'],
                $plan['capacity']['weight_kg'],
                $plan['capacity']['volume_m3'],
                $plan['pickup_order'],
                $this->clock->nowString()
            );
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'order-changed') {
                throw $e;
            }
            throw ApiException::conflict('One of the orders is no longer available. Reload the list and try again.', 'ORDER_NOT_AVAILABLE');
        }

        return $this->show($courierId, (int) $routeId);
    }

    // ----------------------------------------------------------------
    // Ciclo de vida
    // ----------------------------------------------------------------

    public function start(int $courierId, int $routeId): array
    {
        // Se a rota anterior já tem tudo entregue, fecha-a primeiro (senão dava "rota já ativa" sem razão).
        $this->closeOverdueRto();
        $this->routes->completeFinishedRoutes($courierId, $this->clock->nowString());
        $route = $this->ownRoute($courierId, $routeId);
        if ($route['status'] !== 'planned') {
            throw ApiException::conflict('This route has already started or finished.', 'ROUTE_NOT_PLANNED');
        }
        // A verificação "já tem uma rota ativa" faz-se dentro da transação do arranque (ver RouteRepository::start).
        $result = $this->routes->start($routeId, $courierId, $this->clock->nowString());
        if ($result === 'active') {
            throw ApiException::conflict('You already have a route in progress. Finish it before starting another.', 'ROUTE_ALREADY_ACTIVE');
        }
        if ($result !== 'started') {
            throw ApiException::conflict('This route has already started or finished.', 'ROUTE_NOT_PLANNED');
        }
        return $this->show($courierId, $routeId);
    }

    /** Desfaz uma rota que ainda não arrancou; as encomendas ficam livres. */
    public function cancel(int $courierId, int $routeId): array
    {
        $this->ownRoute($courierId, $routeId);
        if (!$this->routes->cancelPlanned($routeId, $courierId)) {
            throw ApiException::conflict('Only a route that has not started can be cancelled.', 'ROUTE_NOT_PLANNED');
        }
        return ['route_id' => $routeId, 'status' => 'cancelled'];
    }

    // ----------------------------------------------------------------
    // Interior
    // ----------------------------------------------------------------

    /** Valida o corpo do pedido e devolve [veículo, encomendas]. */
    private function validateSelection(int $courierId, array $input): array
    {
        $errors = [];

        $vehicleId = $input['vehicle_id'] ?? null;
        if (!is_int($vehicleId) && !(is_string($vehicleId) && ctype_digit($vehicleId))) {
            $errors['vehicle_id'] = 'Choose a vehicle.';
        }

        $ids = $input['order_ids'] ?? null;
        $clean = [];
        if (!is_array($ids) || $ids === []) {
            $errors['order_ids'] = 'Select at least one order.';
        } else {
            foreach ($ids as $id) {
                if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                    $errors['order_ids'] = 'The list of orders is not valid.';
                    break;
                }
                $clean[(int) $id] = (int) $id;   // tira duplicados
            }
            if (count($clean) > self::MAX_ORDERS && !isset($errors['order_ids'])) {
                $errors['order_ids'] = 'A route can have at most ' . self::MAX_ORDERS . ' orders.';
            }
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        // Veículo: tem de ser dele e estar utilizável (aprovado e com certificados em dia)
        $vehicle = $this->routes->findVehicle((int) $vehicleId);
        if ($vehicle === null || (int) $vehicle['courier_id'] !== $courierId) {
            throw ApiException::notFound('Vehicle not found.', 'VEHICLE_NOT_FOUND');
        }
        $this->assertVehicleUsable($vehicle);

        // Encomendas: todas as pedidas têm de estar disponíveis
        $orders = $this->routes->availableOrdersByIds($courierId, array_values($clean));
        $found = array_map(static fn (array $o): int => (int) $o['id'], $orders);
        $missing = array_values(array_diff(array_values($clean), $found));
        if ($missing !== []) {
            $message = 'Order ' . implode(', ', $missing) . ' cannot be added: it must be paid, accepted by you and not already in a route.';
            throw ApiException::validation(['order_ids' => $message]);
        }
        return [$vehicle, $orders];
    }

    private function assertVehicleUsable(array $vehicle): void
    {
        $today = $this->clock->today();
        if ($vehicle['approval_status'] !== 'approved') {
            throw ApiException::conflict('This vehicle is not approved yet, so it cannot do routes.', 'VEHICLE_NOT_USABLE');
        }
        foreach (['insurance_expiry_date' => 'insurance', 'inspection_expiry_date' => 'inspection'] as $field => $label) {
            if (ExpiryRules::daysLeft((string) $vehicle[$field], $today) < 0) {
                throw ApiException::conflict('The ' . $label . ' certificate of this vehicle has expired.', 'VEHICLE_NOT_USABLE');
            }
        }
    }

    /** Capacidade, ordem das paragens e percurso, tudo junto. */
    private function buildPlan(int $courierId, array $vehicle, array $orders): array
    {
        $capacity = $this->capacity($orders, (float) $vehicle['max_weight_kg'], (float) $vehicle['max_vol_m3']);
        $start = $this->routes->lastKnownLocation($courierId);
        $pickupOrder = RoutePlanner::pickupOrder($orders, $start);

        return [
            'vehicle'      => $this->vehicleView($vehicle, (int) $vehicle['id']),
            'capacity'     => $capacity,
            'orders'       => array_map([$this, 'orderView'], $this->sortedBy($orders, $pickupOrder)),
            'pickup_order' => $pickupOrder,
        ] + $this->plan($orders, $pickupOrder);
    }

    /** Paragens + distância/tempo/traçado (OSRM). */
    private function plan(array $orders, array $pickupOrder): array
    {
        $stops = RoutePlanner::stops($orders, $pickupOrder);
        $points = array_map(static fn (array $s): array => ['lat' => $s['lat'], 'long' => $s['long']], $stops);

        // Com uma só recolha no mesmo sítio da entrega o OSRM precisa na mesma de 2 pontos: está garantido (recolha + entrega).
        $road = $this->osrm->route($points);

        return [
            'stops'        => $stops,
            'distance_km'  => $road['distance_km'],
            'duration_min' => $road['duration_min'],
            'source'       => $road['source'],
            'geometry'     => $road['geometry'],
        ];
    }

    /** Soma do peso e do volume contra os limites do tipo de veículo. */
    private function capacity(array $orders, float $maxWeight, float $maxVolume): array
    {
        $weight = 0.0;
        $volume = 0.0;
        foreach ($orders as $o) {
            $weight += (float) $o['declared_weight_kg'];
            $volume += (float) $o['declared_vol_m3'];
        }
        $weight = round($weight, 3);
        $volume = round($volume, 3);

        $exceeded = [];
        if ($weight > $maxWeight + self::EPSILON) {
            $exceeded[] = 'weight';
        }
        if ($volume > $maxVolume + self::EPSILON) {
            $exceeded[] = 'volume';
        }

        return [
            'weight_kg'     => $weight,
            'max_weight_kg' => $maxWeight,
            'weight_pct'    => $maxWeight > 0 ? round($weight / $maxWeight * 100, 1) : 0.0,
            'volume_m3'     => $volume,
            'max_volume_m3' => $maxVolume,
            'volume_pct'    => $maxVolume > 0 ? round($volume / $maxVolume * 100, 1) : 0.0,
            'fits'          => $exceeded === [],
            'exceeded'      => $exceeded,
        ];
    }

    private function overCapacityMessage(array $capacity, string $typeName): string
    {
        $parts = [];
        if (in_array('weight', $capacity['exceeded'], true)) {
            $parts[] = sprintf('weight %s kg is over the %s kg limit', $this->num($capacity['weight_kg']), $this->num($capacity['max_weight_kg']));
        }
        if (in_array('volume', $capacity['exceeded'], true)) {
            $parts[] = sprintf('volume %s m³ is over the %s m³ limit', $this->num($capacity['volume_m3']), $this->num($capacity['max_volume_m3']));
        }
        return 'These orders do not fit in this ' . $typeName . ': ' . implode(' and ', $parts) . '. Remove an order or choose a bigger vehicle.';
    }

    private function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    private function ownRoute(int $courierId, int $routeId): array
    {
        $route = $this->routes->findRoute($routeId);
        // 404 também quando a rota é de outro estafeta: não revelamos que existe
        if ($route === null || (int) $route['courier_id'] !== $courierId) {
            throw ApiException::notFound('Route not found.', 'ROUTE_NOT_FOUND');
        }
        return $route;
    }

    private function sortedBy(array $orders, array $idOrder): array
    {
        $byId = [];
        foreach ($orders as $o) {
            $byId[(int) $o['id']] = $o;
        }
        return array_map(static fn (int $id): array => $byId[$id], $idOrder);
    }

    private function vehicleView(array $v, int $vehicleId): array
    {
        return [
            'id'            => $vehicleId,
            'license_plate' => $v['license_plate'],
            'model'         => $v['model'],
            'type'          => $v['type_name'],
            'max_weight_kg' => (float) $v['max_weight_kg'],
            'max_vol_m3'    => (float) $v['max_vol_m3'],
        ];
    }

    private function orderView(array $o): array
    {
        return [
            'id'             => (int) $o['id'],
            'sequence'       => isset($o['route_sequence']) ? (int) $o['route_sequence'] : null,
            'status'         => $o['status'],
            'pickup'         => ['lat' => (float) $o['origin_lat'], 'long' => (float) $o['origin_long']],
            'dropoff'        => ['lat' => (float) $o['dest_lat'], 'long' => (float) $o['dest_long']],
            'trip_km'        => (float) $o['distance_km'],
            'weight_kg'      => (float) $o['declared_weight_kg'],
            'volume_m3'      => (float) $o['declared_vol_m3'],
            'price_total'    => (float) $o['price_total'],
        ];
    }
}

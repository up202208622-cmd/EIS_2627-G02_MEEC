<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\OrderService;

final class OrderController
{
    public function __construct(private readonly OrderService $orders = new OrderService())
    {
    }

    // GET /api/orders  -> todas as encomendas do cliente (campo "active" separa ativas/histórico)
    public function index(Request $request): void
    {
        Response::json($this->orders->listForClient((int) $request->user['id']));
    }

    // POST /api/orders/estimate  -> preço, sem gravar nada
    public function estimate(Request $request): void
    {
        Response::json($this->orders->estimate((int) $request->user['id'], self::body($request)));
    }

    // POST /api/orders  { origin_lat, origin_long, dest_lat, dest_long, products: [{id, quantity}] }
    public function store(Request $request): void
    {
        Response::json($this->orders->create((int) $request->user['id'], self::body($request)), 201);
    }

    // POST /api/orders/{id}/cancel
    public function cancel(Request $request): void
    {
        Response::json($this->orders->cancel($request->intParam('id'), (int) $request->user['id']));
    }

    // GET /api/orders/available  (estafeta) -> encomendas pagas, ainda sem estafeta
    public function available(Request $request): void
    {
        Response::json($this->orders->availableForCouriers());
    }

    private static function body(Request $request): array
    {
        return [
            'origin_lat'  => $request->input('origin_lat'),
            'origin_long' => $request->input('origin_long'),
            'dest_lat'    => $request->input('dest_lat'),
            'dest_long'   => $request->input('dest_long'),
            'products'    => $request->input('products', []),
        ];
    }
}

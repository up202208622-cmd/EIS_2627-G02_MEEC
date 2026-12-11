<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\RouteService;

// ===== WP2 – rotas agrupadas (Rafael) =====
// Camada de apresentação: lê o pedido, chama o RouteService e devolve JSON.
final class RouteController
{
    public function __construct(private readonly RouteService $routes = new RouteService())
    {
    }

    // GET /api/courier/routes/available
    public function available(Request $request): void
    {
        Response::json($this->routes->availableOrders((int) $request->user['id']));
    }

    // GET /api/courier/orders/completed
    public function completed(Request $request): void
    {
        Response::json($this->routes->completedOrders((int) $request->user['id']));
    }

    // POST /api/courier/routes/preview
    public function preview(Request $request): void
    {
        Response::json($this->routes->preview((int) $request->user['id'], $request->all()));
    }

    // POST /api/courier/routes
    public function create(Request $request): void
    {
        Response::json($this->routes->create((int) $request->user['id'], $request->all()), 201);
    }

    // GET /api/courier/routes
    public function index(Request $request): void
    {
        Response::json($this->routes->list((int) $request->user['id']));
    }

    // GET /api/courier/routes/{id}
    public function show(Request $request): void
    {
        Response::json($this->routes->show((int) $request->user['id'], $request->intParam('id')));
    }

    // POST /api/courier/routes/{id}/start
    public function start(Request $request): void
    {
        Response::json($this->routes->start((int) $request->user['id'], $request->intParam('id')));
    }

    // DELETE /api/courier/routes/{id}
    public function cancel(Request $request): void
    {
        Response::json($this->routes->cancel((int) $request->user['id'], $request->intParam('id')));
    }
}

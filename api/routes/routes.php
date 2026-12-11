<?php
// ===== Rotas: WP2 rotas agrupadas (Rafael) =====
use App\Controller\RouteController;
use App\Middleware\Auth;

/** @var App\Core\Router $router */
// Atenção à ordem: '/courier/routes/available' e '/courier/routes/preview' têm de vir
// antes de '/courier/routes/{id}', senão "available" seria tomado por um id.
$router->get('/courier/routes/available',      [RouteController::class, 'available'], [Auth::role('courier')]);
$router->get('/courier/orders/completed',     [RouteController::class, 'completed'], [Auth::role('courier')]);
$router->post('/courier/routes/preview',       [RouteController::class, 'preview'],   [Auth::role('courier')]);
$router->get('/courier/routes',                [RouteController::class, 'index'],     [Auth::role('courier')]);
$router->post('/courier/routes',               [RouteController::class, 'create'],    [Auth::role('courier')]);
$router->get('/courier/routes/{id}',           [RouteController::class, 'show'],      [Auth::role('courier')]);
$router->post('/courier/routes/{id}/start',    [RouteController::class, 'start'],     [Auth::role('courier')]);
$router->delete('/courier/routes/{id}',        [RouteController::class, 'cancel'],    [Auth::role('courier')]);

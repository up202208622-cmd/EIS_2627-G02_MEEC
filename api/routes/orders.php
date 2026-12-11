<?php
// ===== Rotas: produtos, encomendas e pagamento WP1 (João) =====
use App\Controller\OrderController;
use App\Controller\PaymentController;
use App\Controller\ProductController;
use App\Middleware\Auth;

/** @var App\Core\Router $router */

// Produtos do cliente
$router->get('/products',         [ProductController::class, 'index'],   [Auth::role('client')]);
$router->post('/products',        [ProductController::class, 'store'],   [Auth::role('client')]);
$router->put('/products/{id}',    [ProductController::class, 'update'],  [Auth::role('client')]);
$router->delete('/products/{id}', [ProductController::class, 'destroy'], [Auth::role('client')]);

// Encomendas do cliente
$router->get('/orders',              [OrderController::class, 'index'],    [Auth::role('client')]);
$router->post('/orders/estimate',    [OrderController::class, 'estimate'], [Auth::role('client')]);
$router->post('/orders',             [OrderController::class, 'store'],    [Auth::role('client')]);
$router->post('/orders/{id}/cancel', [OrderController::class, 'cancel'],   [Auth::role('client')]);

// WP1: pagamento
$router->post('/orders/{id}/pay',         [PaymentController::class, 'pay'],      [Auth::role('client')]);
$router->post('/payments/{id}/verify',    [PaymentController::class, 'verify'],   [Auth::role('client')]);
$router->post('/payments/{id}/simulate',  [PaymentController::class, 'simulate'], [Auth::role('client')]);

// Para os estafetas: só encomendas já pagas (WP1)
$router->get('/orders/available', [OrderController::class, 'available'], [Auth::role('courier')]);

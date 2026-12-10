<?php
// ===== Rotas: WP4 repesagem e RTO (Guilherme) =====
use App\Controller\ReweighController;
use App\Middleware\Auth;

/** @var App\Core\Router $router */

// Estafeta: pesar as encomendas que tem consigo
$router->get('/courier/parcels',                [ReweighController::class, 'parcels'], [Auth::role('courier')]);
$router->post('/courier/parcels/{id}/reweigh',  [ReweighController::class, 'reweigh'], [Auth::role('courier')]);

// Cliente: ver o RTO, pagar a diferença, libertar a encomenda ou mandá-la de volta
$router->get('/orders/{id}/rto',                [ReweighController::class, 'show'],           [Auth::role('client')]);
$router->post('/orders/{id}/rto/pay',           [ReweighController::class, 'pay'],            [Auth::role('client')]);
$router->post('/orders/{id}/rto/release',       [ReweighController::class, 'release'],        [Auth::role('client')]);
$router->post('/orders/{id}/rto/return',        [ReweighController::class, 'returnToOrigin'], [Auth::role('client')]);

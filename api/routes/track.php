<?php
// ===== Rota pública: seguir encomenda na Home =====
use App\Controller\TrackController;

/** @var App\Core\Router $router */
$router->get('/track/{id}', [TrackController::class, 'show']);

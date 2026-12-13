<?php
// ===== Rotas: Staff – encomendas, rotas e e-POD (só leitura) =====
use App\Controller\StaffOverviewController;
use App\Middleware\Auth;

/** @var App\Core\Router $router */
$router->get('/staff/overview',            [StaffOverviewController::class, 'overview'], [Auth::role('staff', 'admin')]);
$router->get('/staff/orders/{id}/epod',    [StaffOverviewController::class, 'proof'],    [Auth::role('staff', 'admin')]);

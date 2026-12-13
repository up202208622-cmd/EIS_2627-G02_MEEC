<?php
// ===== Rotas: Admin – tarifas, dashboard e CSV (Guilherme) =====
use App\Controller\AdminController;
use App\Middleware\Auth;

/** @var App\Core\Router $router */

$router->get('/admin/rates',              [AdminController::class, 'rates'],       [Auth::role('admin')]);
$router->put('/admin/rates',              [AdminController::class, 'updateRates'], [Auth::role('admin')]);
$router->get('/admin/rto-deadline',       [AdminController::class, 'rtoDeadline'],       [Auth::role('admin')]);
$router->put('/admin/rto-deadline',       [AdminController::class, 'updateRtoDeadline'], [Auth::role('admin')]);
$router->get('/admin/dashboard',          [AdminController::class, 'dashboard'],   [Auth::role('admin')]);
$router->get('/admin/export/{entity}',    [AdminController::class, 'export'],      [Auth::role('admin')]);
$router->post('/admin/import/{entity}',   [AdminController::class, 'import'],      [Auth::role('admin')]);

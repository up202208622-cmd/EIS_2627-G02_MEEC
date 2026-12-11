<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\ReweighService;

// ===== WP4: repesagem e RTO (Guilherme) =====
// O Controller só lê o pedido e devolve JSON; as regras estão no ReweighService.
final class ReweighController
{
    public function __construct(private readonly ReweighService $reweigh = new ReweighService())
    {
    }

    // GET /api/courier/parcels  -> encomendas que o estafeta tem consigo
    public function parcels(Request $request): void
    {
        Response::json($this->reweigh->courierParcels($request->user));
    }

    // POST /api/courier/parcels/{id}/reweigh  { "actual_weight_kg": 6.0 }
    public function reweigh(Request $request): void
    {
        Response::json($this->reweigh->reweigh($request->user, $request->intParam('id'), $request->all()));
    }

    // GET /api/orders/{id}/rto  -> explicação para o cliente
    public function show(Request $request): void
    {
        Response::json($this->reweigh->rto($request->user, $request->intParam('id')));
    }

    // POST /api/orders/{id}/rto/pay  -> cria a cobrança 'rto_fee' (201)
    public function pay(Request $request): void
    {
        Response::json($this->reweigh->pay($request->user, $request->intParam('id')), 201);
    }

    // POST /api/orders/{id}/rto/release  -> depois de pago, a entrega continua
    public function release(Request $request): void
    {
        Response::json($this->reweigh->release($request->user, $request->intParam('id')));
    }

    // POST /api/orders/{id}/rto/return  -> sem pagamento, volta à origem
    public function returnToOrigin(Request $request): void
    {
        Response::json($this->reweigh->returnToOrigin($request->user, $request->intParam('id')));
    }
}

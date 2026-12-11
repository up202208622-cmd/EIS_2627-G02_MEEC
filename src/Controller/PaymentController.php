<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\PaymentService;

// WP1: pagamentos com o MockGateway
final class PaymentController
{
    public function __construct(private readonly PaymentService $payments = new PaymentService())
    {
    }

    // POST /api/orders/{id}/pay  -> { payment_id, amount, checkout_url, mode, ... }
    public function pay(Request $request): void
    {
        Response::json($this->payments->payOrder($request->intParam('id'), $request->user), 201);
    }

    // POST /api/payments/{id}/verify  -> estado atual ('pending', 'paid' ou 'failed')
    public function verify(Request $request): void
    {
        Response::json($this->payments->verify($request->intParam('id'), $request->user));
    }

    // POST /api/payments/{id}/simulate  { "result": "paid" | "failed" }  (só no modo local)
    public function simulate(Request $request): void
    {
        Response::json($this->payments->simulate(
            $request->intParam('id'),
            $request->user,
            (string) $request->input('result', '')
        ));
    }
}

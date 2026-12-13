<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\CsvService;
use App\Service\DashboardService;
use App\Service\RateService;
use App\Service\RtoDeadlineService;

// ===== Admin: tarifas, dashboard e CSV (Guilherme) =====
// As aprovações de staff usam os endpoints do Miguel (/staff/accounts, o admin pode)
// e o perfil usa o GET/PUT /me do Gonçalo: não se repetem aqui.
final class AdminController
{
    public function __construct(
        private readonly RateService $rates = new RateService(),
        private readonly DashboardService $dashboard = new DashboardService(),
        private readonly CsvService $csv = new CsvService(),
        private readonly RtoDeadlineService $rto = new RtoDeadlineService()
    ) {
    }

    // GET /api/admin/rates  -> tarifas ativas, histórico e o exemplo do enunciado
    public function rates(Request $request): void
    {
        Response::json($this->rates->overview());
    }

    // PUT /api/admin/rates  { "base_fee": 2.5, "rate_km": 0.4, "rate_kg": 0.3 }
    public function updateRates(Request $request): void
    {
        Response::json($this->rates->update($request->user, $request->all()));
    }

    // GET /api/admin/rto-deadline  -> { "days": 5 }: dias que o cliente tem para pagar um RTO
    public function rtoDeadline(Request $request): void
    {
        Response::json(['days' => $this->rto->days()]);
    }

    // PUT /api/admin/rto-deadline  { "days": 7 }
    public function updateRtoDeadline(Request $request): void
    {
        Response::json($this->rto->update($request->user, $request->all()));
    }

    // GET /api/admin/dashboard  -> estatísticas
    public function dashboard(Request $request): void
    {
        Response::json($this->dashboard->summary());
    }

    // GET /api/admin/export/{entity}  -> ficheiro .csv (users, staff, vehicles, orders)
    public function export(Request $request): void
    {
        $file = $this->csv->export((string) ($request->params['entity'] ?? ''));
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
        header('Cache-Control: no-store');   // dados pessoais: não ficam em caches
        echo $file['content'];
        exit;
    }

    // POST /api/admin/import/{entity}  { "csv": "conteúdo do ficheiro" }
    public function import(Request $request): void
    {
        $result = $this->csv->import($request->user, (string) ($request->params['entity'] ?? ''), $request->text('csv'));
        Response::json($result, 201);
    }
}

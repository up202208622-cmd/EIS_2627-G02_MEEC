<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\StaffOverviewService;

final class StaffOverviewController
{
    public function __construct(private readonly StaffOverviewService $service = new StaffOverviewService())
    {
    }

    // GET /api/staff/overview  -> encomendas, rotas e provas de entrega
    public function overview(Request $request): void
    {
        Response::json($this->service->overview());
    }

    // GET /api/staff/orders/{id}/epod  -> a imagem da prova (assinatura ou foto)
    public function proof(Request $request): void
    {
        $file = $this->service->proofImage($request->intParam('id'));
        Response::imageFile($file['path'], $file['mime']);
    }
}

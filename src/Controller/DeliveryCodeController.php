<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Service\DeliveryCodeService;

final class DeliveryCodeController
{
    public function __construct(private readonly DeliveryCodeService $codes = new DeliveryCodeService())
    {
    }

    // GET /api/orders/{id}/delivery-code  (cliente dono da encomenda) -> .txt
    public function download(Request $request): void
    {
        $file = $this->codes->fileForClient($request->intParam('id'), $request->user);
        Response::textFile($file['filename'], $file['content']);
    }

    // POST /api/orders/{id}/epod  { "code": "123456" }  (estafeta da encomenda)
    public function confirm(Request $request): void
    {
        $code = $request->input('code', '');
        if (!is_string($code) && !is_int($code)) {
            // Uma lista ou um objeto no lugar do código dava erro 500; agora é um erro normal de validação.
            throw ApiException::validation(['code' => 'Type the 6-digit delivery code.']);
        }
        $result = $this->codes->confirmDelivery($request->intParam('id'), (string) $code, $request->user);
        Response::json($result);
    }

    // POST /api/staff/orders/{id}/unlock-code  ->  o Staff desbloqueia um código bloqueado aos 5 erros
    public function unlock(Request $request): void
    {
        Response::json($this->codes->unlock($request->intParam('id')));
    }
}

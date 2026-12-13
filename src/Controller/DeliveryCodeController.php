<?php
declare(strict_types=1);

namespace App\Controller;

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

    // POST /api/orders/{id}/epod  { "code": "123456", "pod": { "type": "signature", "image": "data:image/png;base64,..." } }
    // (estafeta da encomenda) – o código e a prova de entrega (e-POD) vão juntos.
    public function confirm(Request $request): void
    {
        // Uma lista ou um objeto no lugar do código dava erro 500; agora text() devolve '' e a validação responde 422.
        $result = $this->codes->confirmDelivery($request->intParam('id'), $request->text('code'), $request->user, $request->input('pod'));
        Response::json($result);
    }

    // POST /api/staff/orders/{id}/unlock-code  ->  o Staff desbloqueia um código bloqueado aos 5 erros
    public function unlock(Request $request): void
    {
        Response::json($this->codes->unlock($request->intParam('id')));
    }
}

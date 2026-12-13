<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Repository\TrackRepository;

// ===== Seguir encomenda (Home) =====
// Qualquer pessoa com o número da encomenda vê o estado e uma frase simples.
// Por ser público, não mostra nada pessoal (nem moradas, nem nomes, nem preços).
final class TrackService
{
    public function __construct(private readonly TrackRepository $repo = new TrackRepository())
    {
    }

    public function status(int $orderId): array
    {
        $o = $orderId > 0 ? $this->repo->findStatus($orderId) : null;
        if ($o === null) {
            throw ApiException::notFound('No order found with number ' . $orderId . '.', 'ORDER_NOT_FOUND');
        }

        $paid = (bool) $o['paid'];
        $message = match ($o['status']) {
            'Pending'     => $paid ? 'Paid. Waiting for a courier to accept it.' : 'Waiting for payment.',
            'Initiated'   => $o['has_courier'] ? 'A courier accepted the order and will collect it.' : 'Waiting for a courier.',
            'In Progress' => 'On its way to the destination.',
            'RTO'         => 'On hold: the parcel weighs more than declared, so the client has to pay the difference.',
            'Completed'   => 'Delivered.',
            'Cancelled'   => 'This order was cancelled.',
            default       => '',
        };

        return ['id' => (int) $o['id'], 'status' => $o['status'], 'message' => $message];
    }
}

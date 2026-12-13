<?php
declare(strict_types=1);

namespace App\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Service\TrackService;

final class TrackController
{
    public function __construct(private readonly TrackService $track = new TrackService())
    {
    }

    // GET /api/track/{id}  (sem login: é para a Home)
    public function show(Request $request): void
    {
        Response::json($this->track->status($request->intParam('id')));
    }
}

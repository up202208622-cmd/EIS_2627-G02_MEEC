<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Repository\StaffOverviewRepository;

// ===== Staff: visão geral de encomendas, rotas e e-POD =====
final class StaffOverviewService
{
    public function __construct(
        private readonly StaffOverviewRepository $repo = new StaffOverviewRepository(),
        private readonly ProofStorage $proofs = new ProofStorage()
    ) {
    }

    public function overview(): array
    {
        (new RtoDeadlineService())->closeOverdue();   // RTO com o prazo ultrapassado já aparecem como devolvidos
        $orders = [];
        $byRoute = [];
        foreach ($this->repo->orders() as $o) {
            $row = [
                'id'          => (int) $o['id'],
                'status'      => $o['status'],
                'client'      => $o['client_name'],
                'courier'     => $o['courier_name'],
                'origin_lat'  => (float) $o['origin_lat'],
                'origin_long' => (float) $o['origin_long'],
                'dest_lat'    => (float) $o['dest_lat'],
                'dest_long'   => (float) $o['dest_long'],
                'weight_kg'   => (float) ($o['actual_weight_kg'] ?? $o['declared_weight_kg']),
                'attempt'     => (int) $o['attempt'],
                // Código de entrega bloqueado (5 códigos errados): o Staff pode desbloquear.
                'code_locked' => $o['code_failed_attempts'] !== null && $o['code_used_at'] === null
                                 && (int) $o['code_failed_attempts'] >= DeliveryCodeService::MAX_ATTEMPTS,
                'route_id'    => $o['route_id'] === null ? null : (int) $o['route_id'],
                'created_at'  => $o['created_at'],
                'delivered_at' => $o['delivered_at'],
            ];
            $orders[] = $row;
            if ($row['route_id'] !== null) {
                $byRoute[$row['route_id']][] = [(int) ($o['route_sequence'] ?? 0), $row['id']];
            }
        }

        $routes = [];
        foreach ($this->repo->routes() as $r) {
            $ids = $byRoute[(int) $r['id']] ?? [];
            usort($ids, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $routes[] = [
                'id'         => (int) $r['id'],
                'status'     => $r['status'],
                'courier'    => $r['courier_name'],
                'vehicle'    => ['model' => $r['model'], 'license_plate' => $r['license_plate']],
                'created_at' => $r['created_at'],
                'orders'     => array_map(static fn (array $x): int => $x[1], $ids),
            ];
        }

        $proofs = array_map(static fn (array $p): array => [
            'order_id'     => (int) $p['order_id'],
            'type'         => $p['type'],
            'delivered_at' => $p['delivered_at'],
        ], $this->repo->proofs());

        return [
            'origin' => ['name' => 'FEUP', 'lat' => 41.178, 'long' => -8.596],
            'orders' => $orders,
            'routes' => $routes,
            'proofs' => $proofs,
        ];
    }

    /** Bytes e tipo MIME da imagem da e-POD de uma encomenda. */
    public function proofImage(int $orderId): array
    {
        $row = $this->repo->proofFile($orderId);
        $path = $row === null ? null : $this->proofs->absolutePath($row['file']);
        if ($path === null || !is_file($path)) {
            throw ApiException::notFound('There is no proof-of-delivery file for this order.', 'POD_NOT_FOUND');
        }
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
        return ['path' => $path, 'mime' => $mime];
    }
}

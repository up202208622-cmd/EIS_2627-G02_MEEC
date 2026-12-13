<?php
declare(strict_types=1);

namespace App\Service;

use App\Repository\DashboardRepository;

// ===== Admin: dashboard de análise (enunciado, secção 6) – Guilherme =====
// User stories do Admin:
//   - número de encomendas concluídas / em trânsito, etc.  -> orders
//   - número de estafetas ativos no sistema                 -> accounts.couriers_active
//   - número de veículos por tipo                           -> vehicles_by_type
//   - ganhos por mês                                        -> monthly_gains
// Mais o que a secção 6 refere: receita, tempo de entrega e taxa de RTO.
final class DashboardService
{
    public const ORDER_STATUSES = ['Pending', 'Initiated', 'In Progress', 'Completed', 'Cancelled', 'RTO'];
    private const DAYS = 7;

    public function __construct(
        private readonly DashboardRepository $repo = new DashboardRepository(),
        private readonly Clock $clock = new Clock()
    ) {
    }

    public function summary(): array
    {
        (new RtoDeadlineService(new \App\Repository\ReweighRepository(), new \App\Repository\SettingsRepository(), $this->clock))->closeOverdue();
        return [
            'generated_at'     => $this->clock->nowString(),
            'accounts'         => $this->accounts(),
            'orders'           => $this->orders(),
            'orders_last_days' => $this->ordersLastDays(),
            'vehicles_by_type' => self::byType($this->repo->vehiclesByType()),
            'couriers_by_type' => self::byType($this->repo->couriersByType()),
            'monthly_gains'    => array_map(fn(array $r): array => ['month' => $r['month'], 'gains' => round((float) $r['gains'], 2)],
                                      $this->repo->monthlyGains()),
            'revenue'          => $this->revenue(),
            'delivery'         => $this->deliveryTime(),
            'rto'              => $this->rto(),
        ];
    }

    private function accounts(): array
    {
        $count = [];
        foreach ($this->repo->accountsByRoleAndStatus() as $r) {
            $count[$r['role']][$r['status']] = (int) $r['total'];
        }
        $get = fn(string $role, string $status): int => $count[$role][$status] ?? 0;
        return [
            'clients'          => $get('client', 'active'),
            'couriers_active'  => $get('courier', 'active'),
            'couriers_pending' => $get('courier', 'pending'),
            'staff_active'     => $get('staff', 'active'),
            'staff_pending'    => $get('staff', 'pending'),
        ];
    }

    private function orders(): array
    {
        $byStatus = array_fill_keys(self::ORDER_STATUSES, 0);   // todos os estados aparecem, mesmo a 0
        foreach ($this->repo->ordersByStatus() as $r) {
            $byStatus[$r['status']] = (int) $r['total'];
        }
        return [
            'by_status'  => $byStatus,
            'total'      => array_sum($byStatus),
            'completed'  => $byStatus['Completed'],
            'in_transit' => $byStatus['Initiated'] + $byStatus['In Progress'],
            'pending'    => $byStatus['Pending'],
            'on_hold'    => $byStatus['RTO'],
        ];
    }

    // Encomendas criadas em cada um dos últimos 7 dias (hoje incluído).
    private function ordersLastDays(): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $first = $today->modify('-' . (self::DAYS - 1) . ' days');
        $days = [];
        for ($d = $first; $d <= $today; $d = $d->modify('+1 day')) {
            $days[$d->format('Y-m-d')] = 0;
        }
        foreach ($this->repo->orderDatesSince($first->format('Y-m-d H:i:s')) as $r) {
            $day = substr((string) $r['created_at'], 0, 10);
            if (isset($days[$day])) {
                $days[$day]++;
            }
        }
        $out = [];
        foreach ($days as $day => $total) {
            $out[] = ['date' => $day, 'total' => $total];
        }
        return $out;
    }

    private function revenue(): array
    {
        $byKind = ['order' => 0.0, 'rto_fee' => 0.0];
        $payments = 0;
        foreach ($this->repo->revenueByKind() as $r) {
            $byKind[$r['kind']] = round((float) $r['total'], 2);
            $payments += (int) $r['payments'];
        }
        return ['total' => round(array_sum($byKind), 2), 'orders' => $byKind['order'],
                'rto_fees' => $byKind['rto_fee'], 'payments' => $payments];
    }

    // Tempo médio entre a criação e a entrega (horas).
    private function deliveryTime(): array
    {
        $hours = [];
        foreach ($this->repo->deliveryTimes() as $r) {
            $start = strtotime((string) $r['created_at']);
            $end = strtotime((string) $r['delivered_at']);
            if ($start !== false && $end !== false && $end >= $start) {
                $hours[] = ($end - $start) / 3600;
            }
        }
        return [
            'delivered'     => count($hours),
            'average_hours' => $hours === [] ? null : round(array_sum($hours) / count($hours), 1),
        ];
    }

    private function rto(): array
    {
        $s = $this->repo->rtoSummary();
        $status = ['awaiting_payment' => 0, 'paid' => 0, 'returned' => 0];
        foreach ($s['by_status'] as $r) {
            $status[$r['status']] = (int) $r['total'];
        }
        return [
            'orders_with_rto' => $s['orders_with_rto'],
            'orders_handled'  => $s['orders_handled'],
            'rate_percent'    => $s['orders_handled'] === 0 ? 0.0 : round($s['orders_with_rto'] / $s['orders_handled'] * 100, 1),
            'by_status'       => $status,
        ];
    }

    private static function byType(array $rows): array
    {
        return array_map(fn(array $r): array => ['type' => $r['type_name'], 'total' => (int) $r['total']], $rows);
    }
}

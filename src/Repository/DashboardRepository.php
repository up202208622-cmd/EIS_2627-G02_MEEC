<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Admin: dashboard de análise (Guilherme) – só leitura =====
// Usa as vistas do schema.sql (v_orders_by_status, v_vehicles_by_type,
// v_couriers_by_type, v_monthly_gains) e algumas contagens simples.
// As datas são comparadas como texto 'YYYY-MM-DD HH:MM:SS', que funciona igual
// no MySQL e no SQLite dos testes.
final class DashboardRepository extends Repository
{
    // Contas por papel e estado: [ ['role' => 'courier', 'status' => 'active', 'total' => 3], ... ]
    public function accountsByRoleAndStatus(): array
    {
        return $this->fetchAll('SELECT role, status, COUNT(*) AS total FROM users GROUP BY role, status');
    }

    public function ordersByStatus(): array
    {
        return $this->fetchAll('SELECT status, total FROM v_orders_by_status');
    }

    public function vehiclesByType(): array
    {
        return $this->fetchAll('SELECT type_name, total FROM v_vehicles_by_type ORDER BY type_name');
    }

    public function couriersByType(): array
    {
        return $this->fetchAll('SELECT type_name, total FROM v_couriers_by_type ORDER BY type_name');
    }

    public function monthlyGains(): array
    {
        return $this->fetchAll('SELECT month, gains FROM v_monthly_gains WHERE month IS NOT NULL ORDER BY month');
    }

    // Receita por tipo de pagamento (só pagamentos 'paid').
    public function revenueByKind(): array
    {
        return $this->fetchAll(
            'SELECT kind, COUNT(*) AS payments, SUM(amount) AS total FROM payments WHERE status = \'paid\' GROUP BY kind'
        );
    }

    // Datas de criação e de entrega das encomendas entregues (a média calcula-se no PHP).
    public function deliveryTimes(): array
    {
        return $this->fetchAll(
            'SELECT created_at, delivered_at FROM orders WHERE status = \'Completed\' AND delivered_at IS NOT NULL'
        );
    }

    // Encomendas criadas desde uma data (para o gráfico dos últimos dias).
    public function orderDatesSince(string $since): array
    {
        return $this->fetchAll(
            'SELECT created_at FROM orders WHERE created_at >= :since',
            ['since' => $since]
        );
    }

    // Incidentes de repesagem (WP4).
    public function rtoSummary(): array
    {
        return [
            'orders_with_rto' => (int) $this->fetchValue('SELECT COUNT(DISTINCT order_id) FROM reweigh_events'),
            'by_status'       => $this->fetchAll('SELECT status, COUNT(*) AS total FROM reweigh_events GROUP BY status'),
            // encomendas que chegaram a ser aceites por um estafeta (as únicas que podem ser repesadas)
            'orders_handled'  => (int) $this->fetchValue('SELECT COUNT(*) FROM orders WHERE courier_id IS NOT NULL'),
        ];
    }
}

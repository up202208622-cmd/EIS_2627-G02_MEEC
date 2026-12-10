<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Tarifas do Admin (Guilherme) – escrita em pricing_rates =====
// O João (PricingRepository) LÊ a tarifa ativa; aqui o Admin GRAVA novas tarifas.
// Cada alteração é uma linha nova (a ativa é a de maior id), por isso fica o histórico
// e as encomendas antigas não mudam de preço.
final class RateRepository extends Repository
{
    public function history(int $limit = 10): array
    {
        return $this->fetchAll(
            'SELECT r.id, r.base_fee, r.rate_km, r.rate_kg, r.volumetric_factor, r.updated_at, u.name AS updated_by
               FROM pricing_rates r
               LEFT JOIN users u ON u.id = r.updated_by
              ORDER BY r.id DESC
              LIMIT ' . max(1, min(50, $limit))   // inteiro controlado aqui, não vem do pedido
        );
    }

    public function add(float $baseFee, float $rateKm, float $rateKg, int $volumetricFactor, int $adminId, string $now): int
    {
        return $this->insert(
            'INSERT INTO pricing_rates (base_fee, rate_km, rate_kg, volumetric_factor, updated_by, updated_at)
             VALUES (:base, :km, :kg, :factor, :admin, :now)',
            ['base' => $baseFee, 'km' => $rateKm, 'kg' => $rateKg, 'factor' => $volumetricFactor,
             'admin' => $adminId, 'now' => $now]
        );
    }
}

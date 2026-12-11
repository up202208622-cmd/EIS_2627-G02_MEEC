<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Tarifas de preço (só leitura) =====
// A tabela pricing_rates é editada pelo admin (módulo do Guilherme).
// Cada alteração cria uma linha nova; a ativa é a mais recente (maior id).
final class PricingRepository extends Repository
{
    public function currentRates(): ?array
    {
        return $this->fetchOne(
            'SELECT id, base_fee, rate_km, rate_kg, volumetric_factor
               FROM pricing_rates
              ORDER BY id DESC
              LIMIT 1'
        );
    }
}

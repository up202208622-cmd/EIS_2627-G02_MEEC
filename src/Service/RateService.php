<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\Validator;
use App\Repository\PricingRepository;
use App\Repository\RateRepository;

// ===== Admin: tarifas das encomendas (enunciado, secção 5) – Guilherme =====
// "As an administrator, I want to define the price of orders by changing the value
//  for base fee (Fee_base), rate per km (Rate_km) and rate per kg/volume (Rate_kg)."
//
// A fórmula é a do PricingService do João:
//   Preço = Fee_base + km × Rate_km + MAX(peso real, volume × 200) × Rate_kg
final class RateService
{
    private const MAX_VALUE = 1000;
    private const FIELDS = ['base_fee' => 'Base fee', 'rate_km' => 'Rate per km', 'rate_kg' => 'Rate per kg'];

    public function __construct(
        private readonly RateRepository $rates = new RateRepository(),
        private readonly PricingRepository $current = new PricingRepository(),
        private readonly PricingService $pricing = new PricingService(),
        private readonly Clock $clock = new Clock()
    ) {
    }

    // Tarifas ativas + histórico + o exemplo do enunciado calculado com elas.
    public function overview(): array
    {
        $active = $this->current->currentRates();
        return [
            'current' => $active === null ? null : self::rateJson($active),
            'history' => array_map([self::class, 'rateJson'], $this->rates->history()),
            'example' => $active === null ? null : $this->example(),
        ];
    }

    public function update(array $admin, array $data): array
    {
        $v = new Validator($data);
        foreach (self::FIELDS as $field => $label) {
            $v->required($field, $label . ' is required.');
            if ($v->hasError($field)) {
                continue;
            }
            $raw = str_replace(',', '.', $v->value($field));   // aceita "0,40" como no teclado português
            $v->rule($field, is_numeric($raw), 'Use a number, e.g. 0.40.');
            if ($v->hasError($field)) {
                continue;
            }
            $value = (float) $raw;
            $v->rule($field, $value >= 0 && $value <= self::MAX_VALUE, 'Use a value between 0 and ' . self::MAX_VALUE . ' €.')
              ->rule($field, round($value, 2) == $value, 'Use at most 2 decimal places (cents).');
        }
        $v->check();

        $num = fn(string $f): float => round((float) str_replace(',', '.', $v->value($f)), 2);
        $factor = (int) ($this->current->currentRates()['volumetric_factor'] ?? 200);   // 200 kg/m3 (enunciado)

        $this->rates->add($num('base_fee'), $num('rate_km'), $num('rate_kg'), $factor, (int) $admin['id'],
            $this->clock->nowString());
        return $this->overview();
    }

    // Exemplo do enunciado (secção 5.2): 15 km, 3 kg, 0,02 m3 -> com as tarifas iniciais dá 9,70 €.
    private function example(): array
    {
        $p = $this->pricing->price(15.0, 3.0, 0.02);
        unset($p['rates']);
        return $p;
    }

    private static function rateJson(array $r): array
    {
        return [
            'id'                => (int) $r['id'],
            'base_fee'          => (float) $r['base_fee'],
            'rate_km'           => (float) $r['rate_km'],
            'rate_kg'           => (float) $r['rate_kg'],
            'volumetric_factor' => (int) $r['volumetric_factor'],
            'updated_at'        => $r['updated_at'] ?? null,
            'updated_by'        => $r['updated_by'] ?? null,
        ];
    }
}

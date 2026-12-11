<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Gateway\OsrmDistance;
use App\Repository\OrderRepository;
use App\Repository\PricingRepository;
use RuntimeException;

// ===== Preço de uma encomenda (secção 5 do enunciado) =====
//   Preço = Base + km × Rate_km + MAX(peso real, volume × 200) × Rate_kg
// Exemplo do enunciado: 15 km, 3 kg, 0,02 m³ -> 2,50 + 6,00 + 1,20 = 9,70 €
//
// As tarifas vêm da tabela pricing_rates (o admin altera-as no módulo do Guilherme).
// A distância vem do OSRM (distância por estrada), ver Gateway/OsrmDistance.
final class PricingService
{
    public function __construct(
        private readonly PricingRepository $rates = new PricingRepository(),
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly OsrmDistance $osrm = new OsrmDistance()
    ) {
    }

    // ----- Estimativa para uma encomenda nova -----
    public function estimate(
        float $originLat,
        float $originLong,
        float $destLat,
        float $destLong,
        float $weightKg,
        float $volumeM3
    ): array {
        [$km, $source] = $this->distanceKm($originLat, $originLong, $destLat, $destLong);
        return $this->price($km, $weightKg, $volumeM3) + ['distance_source' => $source];
    }

    // ----- A fórmula, com as parcelas separadas (para mostrar ao cliente) -----
    public function price(float $distanceKm, float $weightKg, float $volumeM3): array
    {
        $r = $this->currentRates();

        // Arredonda primeiro à precisão das colunas da BD, para o preço
        // calculado agora ser igual ao que se recalcula mais tarde.
        $km = round($distanceKm, 2);
        $weight = round($weightKg, 2);
        $volume = round($volumeM3, 3);

        $volumetric = round($volume * $r['volumetric_factor'], 2);   // peso volumétrico (kg)
        $chargeable = max($weight, $volumetric);                       // o maior dos dois

        $baseFee = round($r['base_fee'], 2);
        $distanceFee = round($km * $r['rate_km'], 2);
        $weightFee = round($chargeable * $r['rate_kg'], 2);

        return [
            'distance_km'          => $km,
            'weight_kg'            => $weight,
            'volume_m3'            => $volume,
            'volumetric_weight_kg' => $volumetric,
            'chargeable_weight_kg' => $chargeable,
            'base_fee'             => $baseFee,
            'distance_fee'         => $distanceFee,
            'weight_fee'           => $weightFee,
            'total'                => round($baseFee + $distanceFee + $weightFee, 2),
            'rates'                => $r,
        ];
    }

    // ----- WP4 (Guilherme): repesagem -----
    // Uso: $r = (new PricingService())->recalculate($orderId, $pesoReal);
    // Não grava nada: só faz as contas. O módulo do Guilherme decide o que fazer
    // (registar em reweigh_events, passar a RTO, cobrar com PaymentService::createCharge).
    //
    // extra_fee  = (peso cobrável novo - peso cobrável antigo) × Rate_kg
    // return_fee = distância × Rate_km  (o regresso da origem ao destino)
    // total_due  = extra_fee + return_fee  -> é isto que o cliente paga
    public function recalculate(int $orderId, float $actualWeightKg): array
    {
        if ($actualWeightKg <= 0) {
            throw ApiException::validation(['actual_weight_kg' => 'Must be greater than 0.']);
        }
        $order = $this->orders->findById($orderId);
        if ($order === null) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }

        $r = $this->currentRates();
        $declared = (float) $order['declared_weight_kg'];
        $actual = round($actualWeightKg, 2);
        $volumetric = round((float) $order['declared_vol_m3'] * $r['volumetric_factor'], 2);

        $before = max($declared, $volumetric);
        $after = max($actual, $volumetric);
        $extraFee = round(max(0.0, $after - $before) * $r['rate_kg'], 2);
        $returnFee = round((float) $order['distance_km'] * $r['rate_km'], 2);
        $oldPrice = (float) $order['price_total'];

        return [
            'order_id'             => $orderId,
            'declared_weight_kg'   => $declared,
            'actual_weight_kg'     => $actual,
            'volumetric_weight_kg' => $volumetric,
            'chargeable_before_kg' => $before,
            'chargeable_after_kg'  => $after,
            'exceeds_declared'     => $actual > $declared,
            'old_price'            => $oldPrice,
            'new_price'            => round($oldPrice + $extraFee, 2),
            'extra_fee'            => $extraFee,
            'return_fee'           => $returnFee,
            'total_due'            => round($extraFee + $returnFee, 2),
        ];
    }

    // Tarifas ativas, já convertidas em números.
    private function currentRates(): array
    {
        $row = $this->rates->currentRates();
        if ($row === null) {
            throw new ApiException('NO_PRICING_RATES', 'The prices are not configured yet.', 500);
        }
        return [
            'base_fee'          => (float) $row['base_fee'],
            'rate_km'           => (float) $row['rate_km'],
            'rate_kg'           => (float) $row['rate_kg'],
            'volumetric_factor' => (int) $row['volumetric_factor'],
        ];
    }

    // Distância por estrada (OSRM). Se o OSRM não responder (sem rede),
    // usa a distância em linha reta, para o cliente não ficar bloqueado.
    private function distanceKm(float $oLat, float $oLong, float $dLat, float $dLong): array
    {
        try {
            return [$this->osrm->km($oLat, $oLong, $dLat, $dLong), 'osrm'];
        } catch (RuntimeException) {
            return [self::straightLineKm($oLat, $oLong, $dLat, $dLong), 'straight_line'];
        }
    }

    // Fórmula de Haversine: distância entre dois pontos na superfície da Terra.
    public static function straightLineKm(float $lat1, float $long1, float $lat2, float $long2): float
    {
        $earthRadiusKm = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLong = deg2rad($long2 - $long1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLong / 2) ** 2;
        return round($earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }
}

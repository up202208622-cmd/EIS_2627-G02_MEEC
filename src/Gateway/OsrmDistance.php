<?php
declare(strict_types=1);

namespace App\Gateway;

use RuntimeException;

// ===== Distância por estrada (OSRM, OpenStreetMap) =====
// Usado pelo PricingService para a parcela "km × Rate_km" do preço.
// Pede ao servidor público do OSRM a rota de carro entre dois pontos
// e devolve a distância em km. Se falhar (sem rede) lança RuntimeException
// e o PricingService usa a distância em linha reta.
final class OsrmDistance
{
    private const BASE_URL = 'https://router.project-osrm.org/route/v1/driving/';

    public function km(float $fromLat, float $fromLong, float $toLat, float $toLong): float
    {
        // O OSRM pede as coordenadas como "longitude,latitude".
        $url = self::BASE_URL . sprintf('%F,%F;%F,%F', $fromLong, $fromLat, $toLong, $toLat) . '?overview=false';

        $raw = self::fetch($url);
        $httpCode = $raw === null ? 0 : 200;

        $data = is_string($raw) ? json_decode($raw, true) : null;
        $meters = $data['routes'][0]['distance'] ?? null;
        if ($httpCode !== 200 || ($data['code'] ?? '') !== 'Ok' || !is_numeric($meters)) {
            throw new RuntimeException('OSRM did not return a route.');
        }
        return round($meters / 1000, 2);
    }

    // Pedido GET. Usa cURL se existir; no XAMPP a extensão pode estar desligada, então usa o PHP puro.
    // Devolve null se falhar (sem rede, erro HTTP).
    private static function fetch(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            $context = stream_context_create(['http' => [
                'timeout' => 5,
                'header'  => "Accept: application/json\r\nUser-Agent: CourierCMS (FEUP EIS project)\r\n",
            ]]);
            $body = @file_get_contents($url, false, $context);
            return $body === false ? null : $body;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'CourierCMS (FEUP EIS project)',
        ]);
        $raw = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return ($raw === false || $code !== 200) ? null : (string) $raw;
    }
}

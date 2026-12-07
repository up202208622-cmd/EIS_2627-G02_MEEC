<?php
declare(strict_types=1);

namespace App\Gateway;

use App\Core\Config;

// ===== Cliente do OSRM (Open Source Routing Machine) =====
// O OSRM é um serviço gratuito que calcula rotas pelas estradas reais
// (usa os mapas do OpenStreetMap). Damos-lhe uma lista de pontos (latitude, longitude)
// e ele devolve a distância, o tempo e o desenho do percurso.
//
// Quem usa esta classe:
//   - o WP2 (RouteService): distância e traçado da rota com várias paragens
//   - o preço por km das encomendas (PricingService do João) pode usar o mesmo método
//
// Se o OSRM não responder (sem internet, serviço em baixo), por defeito calculamos uma
// ESTIMATIVA em linha reta (x1.3 para aproximar a estrada) e dizemos isso em "source":
//   'osrm'     -> veio do OSRM (estrada real)
//   'estimate' -> estimativa em linha reta
// Assim a aplicação nunca fica parada e o utilizador sabe o que está a ver.
final class OsrmClient
{
    public const DEFAULT_URL = 'https://router.project-osrm.org';
    private const MAX_POINTS = 100;        // limite do servidor público do OSRM
    private const ROAD_FACTOR = 1.3;       // estrada ~30% mais longa do que a linha reta
    private const AVERAGE_SPEED_KMH = 35;  // velocidade média urbana, só para a estimativa

    private readonly string $baseUrl;
    private readonly int $timeout;

    /**
     * @param callable|null $http  Só para testes: fn(string $url): ?string devolve o corpo da resposta
     *                             (ou null se falhar). Por defeito usa o curl.
     */
    public function __construct(
        ?string $baseUrl = null,
        ?int $timeoutSeconds = null,
        private $http = null,
        private readonly bool $fallback = true
    ) {
        $this->baseUrl = rtrim($baseUrl ?? (string) Config::get('osrm.url', self::DEFAULT_URL), '/');
        $this->timeout = $timeoutSeconds ?? (int) Config::get('osrm.timeout', 5);
    }

    /**
     * Rota pelas estradas que passa por todos os pontos, pela ordem dada.
     *
     * @param array<int, array{lat: float, long: float}> $points  pelo menos 2 pontos
     * @return array{distance_km: float, duration_min: float, geometry: array<int, array{0: float, 1: float}>, source: string}
     *         geometry = lista de [latitude, longitude], pronta para o Leaflet desenhar
     */
    public function route(array $points): array
    {
        $points = array_values($points);
        if (count($points) < 2 || count($points) > self::MAX_POINTS) {
            throw new \InvalidArgumentException('A route needs between 2 and ' . self::MAX_POINTS . ' points.');
        }
        foreach ($points as $p) {
            if (!isset($p['lat'], $p['long']) || abs((float) $p['lat']) > 90 || abs((float) $p['long']) > 180) {
                throw new \InvalidArgumentException('Invalid coordinates.');
            }
        }

        $result = $this->fromOsrm($points);
        if ($result !== null) {
            return $result;
        }
        if (!$this->fallback) {
            throw new \RuntimeException('OSRM is not available.');
        }
        return $this->estimate($points);
    }

    /** Distância em km pela estrada entre dois pontos (atalho para o preço). */
    public function distanceKm(float $lat1, float $long1, float $lat2, float $long2): float
    {
        return $this->route([['lat' => $lat1, 'long' => $long1], ['lat' => $lat2, 'long' => $long2]])['distance_km'];
    }

    // ---------------------------------------------------------------

    private function fromOsrm(array $points): ?array
    {
        // O OSRM quer "longitude,latitude" (ao contrário do habitual) separados por ";"
        $coordinates = implode(';', array_map(
            fn (array $p): string => sprintf('%.6F,%.6F', (float) $p['long'], (float) $p['lat']),
            $points
        ));
        $url = $this->baseUrl . '/route/v1/driving/' . $coordinates . '?overview=full&geometries=geojson&steps=false';

        $body = ($this->http !== null) ? ($this->http)($url) : $this->get($url);
        if ($body === null) {
            error_log('[CourierCMS] OSRM did not answer: ' . $this->baseUrl);
            return null;
        }

        $data = json_decode($body, true);
        $route = is_array($data) ? ($data['routes'][0] ?? null) : null;
        if (!is_array($data) || ($data['code'] ?? '') !== 'Ok' || !is_array($route)) {
            error_log('[CourierCMS] OSRM answered with an error: ' . substr($body, 0, 200));
            return null;
        }

        $geometry = [];
        foreach ($route['geometry']['coordinates'] ?? [] as $c) {
            $geometry[] = [(float) $c[1], (float) $c[0]];   // de volta para [lat, long]
        }
        if ($geometry === []) {
            return null;
        }

        return [
            'distance_km'  => round(((float) $route['distance']) / 1000, 2),
            'duration_min' => round(((float) $route['duration']) / 60, 1),
            'geometry'     => $geometry,
            'source'       => 'osrm',
        ];
    }

    /** Distância e tempo aproximados, sem rede (linha reta x1.3). Para listas, onde não vale a pena chamar o OSRM. */
    public function estimateRoute(array $points): array
    {
        if (count($points) < 2) {
            return ['distance_km' => 0.0, 'duration_min' => 0.0, 'geometry' => [], 'source' => 'estimate'];
        }
        return $this->estimate(array_values($points));
    }

    /** Estimativa sem rede: linha reta entre os pontos x1.3. */
    private function estimate(array $points): array
    {
        $km = 0.0;
        $geometry = [[(float) $points[0]['lat'], (float) $points[0]['long']]];
        for ($i = 1; $i < count($points); $i++) {
            $km += self::haversineKm((float) $points[$i - 1]['lat'], (float) $points[$i - 1]['long'],
                                     (float) $points[$i]['lat'], (float) $points[$i]['long']);
            $geometry[] = [(float) $points[$i]['lat'], (float) $points[$i]['long']];
        }
        $km *= self::ROAD_FACTOR;
        return [
            'distance_km'  => round($km, 2),
            'duration_min' => round($km / self::AVERAGE_SPEED_KMH * 60, 1),
            'geometry'     => $geometry,
            'source'       => 'estimate',
        ];
    }

    private function get(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            $context = stream_context_create(['http' => ['timeout' => $this->timeout, 'header' => "User-Agent: CourierCMS-student-project\r\n"]]);
            $body = @file_get_contents($url, false, $context);
            return $body === false ? null : $body;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_USERAGENT      => 'CourierCMS-student-project',   // o servidor público pede identificação
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return ($body === false || $status !== 200) ? null : (string) $body;
    }

    private static function haversineKm(float $lat1, float $long1, float $lat2, float $long2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLong = deg2rad($long2 - $long1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLong / 2) ** 2;
        return 2 * 6371.0 * asin(min(1.0, sqrt($a)));
    }
}

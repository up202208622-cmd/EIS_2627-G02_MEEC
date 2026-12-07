<?php
declare(strict_types=1);

namespace App\Service;

// ===== Ordem das paragens de uma rota (WP2) =====
// Lógica pura (sem base de dados nem rede), por isso fácil de testar.
//
// Regra simples e fácil de explicar na defesa:
//   1. O estafeta apanha TODAS as encomendas primeiro (recolhas) e só depois entrega.
//      Por isso o peso máximo a bordo é o total, e é esse total que se compara com o veículo.
//   2. Recolhas: começa na mais próxima de onde o estafeta está (ou na primeira, se não se
//      sabe) e vai sempre para a mais próxima das que faltam (vizinho mais próximo).
//   3. Entregas: a partir da última recolha, também sempre para a mais próxima.
//
// Não é a rota ótima (isso é um problema difícil), mas dá percursos sensatos e o resultado
// é sempre o mesmo para os mesmos dados.
final class RoutePlanner
{
    /**
     * Ordem de recolha (ids das encomendas).
     *
     * @param array<int, array<string, mixed>> $orders  cada uma com id, origin_lat, origin_long
     * @param array{lat: float, long: float}|null $start  onde o estafeta está agora (se se souber)
     * @return int[]
     */
    public static function pickupOrder(array $orders, ?array $start): array
    {
        $remaining = [];
        foreach ($orders as $o) {
            $remaining[(int) $o['id']] = [(float) $o['origin_lat'], (float) $o['origin_long']];
        }
        ksort($remaining);
        return self::nearestFirst($remaining, $start === null ? null : [$start['lat'], $start['long']]);
    }

    /**
     * Paragens completas, a partir da ordem de recolha já decidida.
     *
     * @param array<int, array<string, mixed>> $orders
     * @param int[] $pickupOrder  ids pela ordem de recolha
     * @return array<int, array{seq: int, type: string, order_id: int, lat: float, long: float}>
     */
    public static function stops(array $orders, array $pickupOrder): array
    {
        $byId = [];
        foreach ($orders as $o) {
            $byId[(int) $o['id']] = $o;
        }

        $stops = [];
        $seq = 1;
        $last = null;
        foreach ($pickupOrder as $id) {
            $o = $byId[$id];
            $last = [(float) $o['origin_lat'], (float) $o['origin_long']];
            $stops[] = ['seq' => $seq++, 'type' => 'pickup', 'order_id' => $id, 'lat' => $last[0], 'long' => $last[1]];
        }

        $drops = [];
        foreach ($pickupOrder as $id) {
            $drops[$id] = [(float) $byId[$id]['dest_lat'], (float) $byId[$id]['dest_long']];
        }
        foreach (self::nearestFirst($drops, $last) as $id) {
            $stops[] = ['seq' => $seq++, 'type' => 'dropoff', 'order_id' => $id, 'lat' => $drops[$id][0], 'long' => $drops[$id][1]];
        }
        return $stops;
    }

    // ---------------------------------------------------------------

    /**
     * Vizinho mais próximo: ids ordenados, sempre o mais perto do ponto atual.
     * Empates ficam pelo id mais baixo (resultado previsível).
     *
     * @param array<int, array{0: float, 1: float}> $points  id => [lat, long]
     * @param array{0: float, 1: float}|null $from  ponto de partida (null = começa no 1.º id)
     * @return int[]
     */
    private static function nearestFirst(array $points, ?array $from): array
    {
        $order = [];
        if ($points === []) {
            return $order;
        }
        if ($from === null) {
            $firstId = array_key_first($points);
            $order[] = $firstId;
            $from = $points[$firstId];
            unset($points[$firstId]);
        }
        while ($points !== []) {
            $bestId = null;
            $bestKm = INF;
            foreach ($points as $id => $p) {
                $km = Geo::distanceKm($from[0], $from[1], $p[0], $p[1]);
                if ($km < $bestKm - 1e-9) {
                    $bestKm = $km;
                    $bestId = $id;
                }
            }
            $order[] = $bestId;
            $from = $points[$bestId];
            unset($points[$bestId]);
        }
        return $order;
    }
}

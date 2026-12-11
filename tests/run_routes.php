<?php
declare(strict_types=1);

/**
 * Testes automáticos do WP2 (rotas agrupadas) e do OsrmClient – Rafael.
 * Usam o schema.sql + seed_wp2_demo.sql convertidos para SQLite (sem MySQL) e um "falso OSRM",
 * por isso correm sem XAMPP e sem internet.
 *
 *   php tests/run_routes.php        (na raiz do repositório)
 */

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Database;
use App\Gateway\OsrmClient;
use App\Repository\RouteRepository;
use App\Service\Clock;
use App\Service\RoutePlanner;
use App\Service\RouteService;

$root = dirname(__DIR__);
require __DIR__ . '/sqlite_schema.php';

spl_autoload_register(function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$passed = 0;
$failed = 0;
function check(bool $ok, string $label): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
}
function expectError(int $status, callable $fn, string $label, ?string $code = null): ?ApiException
{
    try {
        $fn();
    } catch (ApiException $e) {
        check($e->status === $status && ($code === null || $e->errorCode === $code),
            "$label -> $status {$e->errorCode} ({$e->getMessage()})");
        return $e;
    }
    check(false, "$label -> esperava erro $status");
    return null;
}
function section(string $title): void
{
    echo "\n== $title ==\n";
}

/** Falso OSRM: 2,5 km por troço entre pontos, 3 min por troço; guarda o último URL pedido. */
$lastUrl = null;
$fakeOsrm = function (string $url) use (&$lastUrl): ?string {
    $lastUrl = $url;
    preg_match('#/driving/([^?]+)\?#', $url, $m);
    $coords = [];
    foreach (explode(';', $m[1]) as $pair) {
        [$lon, $lat] = array_map('floatval', explode(',', $pair));
        $coords[] = [$lon, $lat];
    }
    $legs = count($coords) - 1;
    return json_encode(['code' => 'Ok', 'routes' => [[
        'distance' => 2500 * $legs, 'duration' => 180 * $legs,
        'geometry' => ['type' => 'LineString', 'coordinates' => $coords],
    ]]]);
};

// ---------- Base de dados ----------
$dbFile = sys_get_temp_dir() . '/couriercms_routes_' . getmypid() . '.sqlite';
$pdo = createSqliteDatabase($dbFile, $root . '/sql/schema.sql');
$pdo->exec(mysqlSchemaToSqlite(file_get_contents($root . '/sql/seed_wp2_demo.sql')));
Config::load(['db' => ['dsn' => 'sqlite:' . $dbFile]]);
Database::connection();
$db = Database::connection();

$clock = new Clock('2026-11-30 10:00:00');
$osrm = new OsrmClient('http://osrm.test', 5, $fakeOsrm);
$routes = new RouteService(new RouteRepository(), $osrm, $clock);
$RUI = 2;
$SOFIA = 5;
$KANGOO = 1;   // carrinha 1000 kg / 8 m3, aprovada
$NMAX = 2;     // mota 30 kg / 0.18 m3, aprovada

// =====================================================================
section('OsrmClient');
// =====================================================================
$r = $osrm->route([['lat' => 41.15, 'long' => -8.61], ['lat' => 41.16, 'long' => -8.62], ['lat' => 41.17, 'long' => -8.60]]);
check($r['source'] === 'osrm' && $r['distance_km'] === 5.0 && $r['duration_min'] === 6.0, 'resposta do OSRM lida (5 km, 6 min)');
check($r['geometry'][1] === [41.16, -8.62], 'geometria vem em [lat, long] (o OSRM envia [long, lat])');
check(str_contains((string) $lastUrl, '/route/v1/driving/-8.610000,41.150000;-8.620000,41.160000;-8.600000,41.170000?'), 'URL com longitude,latitude separados por ;');
check(str_contains((string) $lastUrl, 'geometries=geojson') && str_contains((string) $lastUrl, 'overview=full'), 'pede o traçado completo em GeoJSON');

$down = new OsrmClient('http://osrm.test', 5, fn (string $u): ?string => null);
$e = $down->route([['lat' => 41.15, 'long' => -8.61], ['lat' => 41.17, 'long' => -8.60]]);
check($e['source'] === 'estimate' && $e['distance_km'] > 2 && $e['distance_km'] < 6, "sem OSRM: estimativa em linha reta ({$e['distance_km']} km)");
$bad = new OsrmClient('http://osrm.test', 5, fn (string $u): ?string => '{"code":"NoRoute"}');
check($bad->route([['lat' => 41.15, 'long' => -8.61], ['lat' => 41.17, 'long' => -8.60]])['source'] === 'estimate', 'OSRM responde "NoRoute": usa a estimativa');
$strict = new OsrmClient('http://osrm.test', 5, fn (string $u): ?string => null, false);
try {
    $strict->route([['lat' => 41.15, 'long' => -8.61], ['lat' => 41.17, 'long' => -8.60]]);
    check(false, 'sem fallback devia lançar erro');
} catch (\RuntimeException $ex) {
    check(true, 'sem fallback e sem OSRM: lança erro');
}
try {
    $osrm->route([['lat' => 41.15, 'long' => -8.61]]);
    check(false, 'um só ponto devia ser recusado');
} catch (\InvalidArgumentException $ex) {
    check(true, 'um só ponto é recusado');
}
try {
    $osrm->route([['lat' => 99.0, 'long' => -8.61], ['lat' => 41.17, 'long' => -8.60]]);
    check(false, 'latitude 99 devia ser recusada');
} catch (\InvalidArgumentException $ex) {
    check(true, 'coordenadas inválidas são recusadas');
}
check($osrm->distanceKm(41.15, -8.61, 41.17, -8.60) === 2.5, 'distanceKm() (atalho para o preço) devolve os km do OSRM');

// =====================================================================
section('RoutePlanner');
// =====================================================================
$orders = $routes->availableOrders($RUI)['orders'];
check(array_column($orders, 'id') === [101, 102, 103], 'o Rui vê só as 3 encomendas livres (101, 102, 103)');
check($routes->availableOrders($SOFIA)['orders'] === [], 'a Sofia não tem encomendas livres (a dela está em RTO)');
$raw = (new RouteRepository())->availableOrders($RUI);
$fromFoz = RoutePlanner::pickupOrder($raw, ['lat' => 41.15, 'long' => -8.68]);
check($fromFoz[0] === 101, 'a partir da Foz a primeira recolha é a 101 (a mais próxima)');
$fromMaia = RoutePlanner::pickupOrder($raw, ['lat' => 41.236, 'long' => -8.62]);
check($fromMaia[0] === 103, 'a partir da Maia a primeira recolha é a 103');
check(RoutePlanner::pickupOrder($raw, null) === RoutePlanner::pickupOrder($raw, null), 'resultado sempre igual para os mesmos dados');
check(RoutePlanner::pickupOrder($raw, null)[0] === 101, 'sem posição conhecida começa na encomenda de id mais baixo');
$stops = RoutePlanner::stops($raw, $fromFoz);
check(count($stops) === 6 && array_column(array_slice($stops, 0, 3), 'type') === ['pickup', 'pickup', 'pickup']
    && array_column(array_slice($stops, 3), 'type') === ['dropoff', 'dropoff', 'dropoff'], '6 paragens: primeiro as 3 recolhas, depois as 3 entregas');
check(array_column($stops, 'seq') === [1, 2, 3, 4, 5, 6], 'paragens numeradas de 1 a 6');
check(RoutePlanner::pickupOrder([], null) === [], 'sem encomendas: lista vazia');

// =====================================================================
section('Capacidade (pré-visualização)');
// =====================================================================
$p = $routes->preview($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [101, 102, 103]])['preview'];
check($p['capacity']['fits'] === true && $p['capacity']['weight_kg'] === 28.7 && $p['capacity']['volume_m3'] === 0.4, 'Kangoo: 28.7 kg e 0.4 m³ cabem');
check($p['capacity']['weight_pct'] === 2.9 && $p['capacity']['volume_pct'] === 5.0, 'percentagens de ocupação (2.9 % do peso, 5 % do volume)');
check($p['source'] === 'osrm' && $p['distance_km'] === 12.5 && count($p['stops']) === 6 && count($p['geometry']) === 6, 'preview traz 6 paragens, 12.5 km (5 troços) e o traçado');
$p = $routes->preview($RUI, ['vehicle_id' => $NMAX, 'order_ids' => ['101', '102']])['preview'];
check($p['capacity']['fits'] === true, 'NMAX (mota): 101 + 102 = 14.7 kg / 0.05 m³ cabem (ids como texto também servem)');
$p = $routes->preview($RUI, ['vehicle_id' => $NMAX, 'order_ids' => [101, 102, 103]])['preview'];
check($p['capacity']['fits'] === false && $p['capacity']['exceeded'] === ['volume'], 'NMAX com a 103: volume 0.4 > 0.18, só o volume excede');
$db->exec("INSERT INTO orders (id, client_id, courier_id, origin_lat, origin_long, dest_lat, dest_long, distance_km, declared_weight_kg, declared_vol_m3, price_total, status, created_at)
           VALUES (104, 1, 2, 41.15, -8.61, 41.16, -8.62, 2.0, 400, 0.02, 100, 'Initiated', '2026-11-16 13:00:00')");
$db->exec("INSERT INTO payments (order_id, kind, amount, status, paid_at) VALUES (104, 'order', 100, 'paid', '2026-11-16 13:01:00')");
$p = $routes->preview($RUI, ['vehicle_id' => $NMAX, 'order_ids' => [101, 104]])['preview'];
check($p['capacity']['fits'] === false && $p['capacity']['exceeded'] === ['weight'], 'NMAX com a de 400 kg: só o peso excede');
$p = $routes->preview($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [101, 104]])['preview'];
check($p['capacity']['fits'] === true, 'Kangoo aguenta 412.5 kg');
$db->exec("UPDATE orders SET declared_weight_kg = 30 - 12.5, declared_vol_m3 = 0.14 WHERE id = 104");   // 12.5 + 17.5 = 30 kg, 0.04 + 0.14 = 0.18 m³: exatamente o limite
$p = $routes->preview($RUI, ['vehicle_id' => $NMAX, 'order_ids' => [101, 104]])['preview'];
check($p['capacity']['fits'] === true && $p['capacity']['weight_pct'] === 100.0 && $p['capacity']['volume_pct'] === 100.0, 'exatamente no limite (30 kg e 0.18 m³) ainda cabe');

// =====================================================================
section('Validações do pedido');
// =====================================================================
$db->exec("DELETE FROM payments WHERE order_id = 104");
$db->exec("DELETE FROM orders WHERE id = 104");
$e = expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $NMAX, 'order_ids' => [101, 102, 103]]), 'rota que não cabe', 'ROUTE_OVER_CAPACITY');
check($e !== null && str_contains($e->getMessage(), 'volume 0.4 m³ is over the 0.18 m³ limit') && isset($e->fields['order_ids']), 'mensagem diz o que excede e o limite');
check((int) $db->query('SELECT COUNT(*) FROM routes')->fetchColumn() === 7, 'a rota recusada não ficou guardada');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => []]), 'sem encomendas', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($RUI, ['order_ids' => [101]]), 'sem veículo', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => ['abc']]), 'ids inválidos', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => range(1, 21)]), 'mais de 20 encomendas', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($SOFIA, ['vehicle_id' => 5, 'order_ids' => [101]]), 'encomenda de outro estafeta', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [3]]), 'encomenda que já está numa rota', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [10]]), 'encomenda já entregue', 'VALIDATION_ERROR');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [6]]), 'encomenda pendente (sem estafeta)', 'VALIDATION_ERROR');
$db->exec("INSERT INTO orders (id, client_id, courier_id, origin_lat, origin_long, dest_lat, dest_long, distance_km, declared_weight_kg, declared_vol_m3, price_total, status, created_at)
           VALUES (105, 1, 2, 41.15, -8.61, 41.16, -8.62, 2.0, 1, 0.01, 5, 'Initiated', '2026-11-16 13:00:00')");
$db->exec("INSERT INTO payments (order_id, kind, amount, status) VALUES (105, 'order', 5, 'pending')");
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [105]]), 'encomenda por pagar não entra (WP1)', 'VALIDATION_ERROR');
check(!in_array(105, array_column($routes->availableOrders($RUI)['orders'], 'id'), true), 'encomenda por pagar não aparece na lista');
expectError(404, fn () => $routes->create($RUI, ['vehicle_id' => 5, 'order_ids' => [101]]), 'veículo de outro estafeta', 'VEHICLE_NOT_FOUND');
expectError(404, fn () => $routes->create($RUI, ['vehicle_id' => 999, 'order_ids' => [101]]), 'veículo que não existe', 'VEHICLE_NOT_FOUND');
expectError(409, fn () => $routes->create($RUI, ['vehicle_id' => 3, 'order_ids' => [101]]), 'veículo por aprovar', 'VEHICLE_NOT_USABLE');
expectError(409, fn () => $routes->create($RUI, ['vehicle_id' => 4, 'order_ids' => [101]]), 'veículo reprovado', 'VEHICLE_NOT_USABLE');
$db->exec("UPDATE vehicles SET insurance_expiry_date = '2026-11-01' WHERE id = 1");
expectError(409, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [101]]), 'seguro expirado', 'VEHICLE_NOT_USABLE');
$db->exec("UPDATE vehicles SET insurance_expiry_date = '2027-03-15' WHERE id = 1");

// =====================================================================
section('Criar rotas');
// =====================================================================
$res = $routes->create($RUI, ['vehicle_id' => $NMAX, 'order_ids' => [102, 101]]);
$r1 = $res['route'];
check($r1['status'] === 'planned' && $r1['vehicle']['type'] === 'Moto' && count($r1['orders']) === 2, 'rota criada na mota com 2 encomendas (planned)');
check($r1['capacity']['weight_kg'] === 14.7 && $r1['capacity']['fits'] === true, 'capacidade guardada: 14.7 kg');
$row = $db->query("SELECT status, total_weight_kg, total_vol_m3, courier_id, vehicle_id FROM routes WHERE id = {$r1['id']}")->fetch(PDO::FETCH_ASSOC);
check($row['status'] === 'planned' && (float) $row['total_weight_kg'] === 14.7 && (float) $row['total_vol_m3'] === 0.05 && (int) $row['vehicle_id'] === $NMAX, 'linha em routes com os totais');
$seq = $db->query("SELECT id, route_id, route_sequence, status FROM orders WHERE id IN (101, 102) ORDER BY route_sequence")->fetchAll(PDO::FETCH_ASSOC);
check(count($seq) === 2 && (int) $seq[0]['route_id'] === $r1['id'] && array_column($seq, 'route_sequence') === [1, 2] && $seq[0]['status'] === 'Initiated', 'orders.route_id e route_sequence (1, 2) preenchidos; continuam Initiated');
check(count($r1['stops']) === 4 && $r1['distance_km'] === 7.5 && $r1['source'] === 'osrm' && count($r1['geometry']) === 4, 'rota traz 4 paragens, 7.5 km e o traçado');
check(array_column($r1['orders'], 'sequence') === [1, 2], 'encomendas devolvidas pela ordem de recolha');
check(!in_array(101, array_column($routes->availableOrders($RUI)['orders'], 'id'), true) && array_column($routes->availableOrders($RUI)['orders'], 'id') === [103], 'agora só a 103 está livre');
$res2 = $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [103]]);
check($res2['route']['id'] !== $r1['id'] && $res2['route']['stops'][0]['type'] === 'pickup', 'segunda rota (uma só encomenda) na carrinha');
expectError(422, fn () => $routes->create($RUI, ['vehicle_id' => $KANGOO, 'order_ids' => [103]]), 'a mesma encomenda não entra em duas rotas', 'VALIDATION_ERROR');

// Corrida: a encomenda muda entretanto -> rollback total
$repo = new RouteRepository();
$before = (int) $db->query('SELECT COUNT(*) FROM routes')->fetchColumn();
try {
    $repo->createWithOrders($RUI, $KANGOO, 1.0, 0.01, [105, 101], '2026-11-30 10:00:00');   // a 101 já está numa rota
    check(false, 'devia falhar com order-changed');
} catch (\RuntimeException $ex) {
    check($ex->getMessage() === 'order-changed', 'se uma encomenda já foi levada por outra rota, a criação falha');
}
check((int) $db->query('SELECT COUNT(*) FROM routes')->fetchColumn() === $before, 'rollback: nenhuma rota fica a meio');
check((int) $db->query('SELECT route_id FROM orders WHERE id = 105')->fetchColumn() === 0, 'rollback: a 105 continua sem rota (os UPDATE anteriores foram desfeitos)');

// =====================================================================
section('Ver, listar e outro estafeta');
// =====================================================================
$list = $routes->list($RUI)['routes'];
check($list[0]['id'] === $res2['route']['id'] && count($list) >= 4, 'lista pelas mais recentes primeiro');
$seen = array_values(array_filter($list, fn (array $x): bool => $x['id'] === $r1['id']))[0];
check($seen['orders_count'] === 2 && $seen['vehicle']['type'] === 'Moto' && $seen['weight_kg'] === 14.7, 'resumo: 2 encomendas, mota, 14.7 kg');
check($seen['vehicle']['model'] !== '' && $seen['vehicle']['license_plate'] !== '' && $seen['volume_m3'] > 0, 'a lista traz o modelo, a matrícula e o volume do veículo');
check($seen['distance_km'] > 0 && $seen['duration_min'] > 0, 'a lista traz a distância e o tempo aproximados (' . $seen['distance_km'] . ' km)');
$again = $routes->show($RUI, $r1['id'])['route'];
check($again['stops'] === $r1['stops'] && $again['distance_km'] === $r1['distance_km'], 'ver a rota outra vez dá as mesmas paragens e km (ordem guardada em route_sequence)');
expectError(404, fn () => $routes->show($SOFIA, $r1['id']), 'rota de outro estafeta', 'ROUTE_NOT_FOUND');
expectError(404, fn () => $routes->show($RUI, 9999), 'rota que não existe', 'ROUTE_NOT_FOUND');
expectError(404, fn () => $routes->start($SOFIA, $r1['id']), 'outro estafeta não pode arrancar a rota', 'ROUTE_NOT_FOUND');
expectError(404, fn () => $routes->cancel($SOFIA, $r1['id']), 'outro estafeta não pode apagar a rota', 'ROUTE_NOT_FOUND');

$done = $routes->completedOrders($RUI)['orders'];
$expectedDone = array_map('intval', $db->query("SELECT id FROM orders WHERE courier_id = $RUI AND status = 'Completed' ORDER BY delivered_at DESC, id DESC")->fetchAll(PDO::FETCH_COLUMN));
check(count($done) >= 1 && array_column($done, 'id') === $expectedDone, 'histórico: igual às encomendas Completed do Rui (' . count($done) . ')');
check(isset($done[0]['delivered_at'], $done[0]['trip_km'], $done[0]['weight_kg']), 'histórico: traz a data de entrega, os km e o peso');
check(array_diff(array_column($routes->completedOrders($SOFIA)['orders'], 'id'), $expectedDone) === array_column($routes->completedOrders($SOFIA)['orders'], 'id'), 'histórico: cada estafeta só vê as suas (nenhuma do Rui)');

// =====================================================================
section('Arrancar, cancelar e fechar');
// =====================================================================
expectError(409, fn () => $routes->start($RUI, $r1['id']), 'o Rui já tem a rota 3 em curso', 'ROUTE_ALREADY_ACTIVE');
$cancel = $routes->cancel($RUI, $res2['route']['id']);
check($cancel['status'] === 'cancelled' && (int) $db->query('SELECT COUNT(*) FROM routes WHERE id = ' . $res2['route']['id'])->fetchColumn() === 0, 'cancelar uma rota planeada apaga-a');
$o103 = $db->query('SELECT route_id, route_sequence, status FROM orders WHERE id = 103')->fetch(PDO::FETCH_ASSOC);
check($o103['route_id'] === null && $o103['route_sequence'] === null && $o103['status'] === 'Initiated', 'a encomenda 103 fica livre outra vez');
check(array_column($routes->availableOrders($RUI)['orders'], 'id') === [103], 'e volta à lista de disponíveis');
expectError(409, fn () => $routes->cancel($RUI, 3), 'não se cancela uma rota em curso', 'ROUTE_NOT_PLANNED');

// A rota 3 do Rui tem as encomendas 3 e 5 In Progress. Quando o WP5 as entregar, a rota fecha sozinha.
$routes->list($RUI);
check($db->query('SELECT status FROM routes WHERE id = 3')->fetchColumn() === 'in_progress', 'com encomendas por entregar, a rota continua em curso');
$db->exec("UPDATE orders SET status = 'Completed', delivered_at = '2026-11-30 09:50:00' WHERE id = 3");
$routes->list($RUI);
check($db->query('SELECT status FROM routes WHERE id = 3')->fetchColumn() === 'in_progress', 'uma das duas entregue: ainda em curso');
$db->exec("UPDATE orders SET status = 'Completed', delivered_at = '2026-11-30 09:55:00' WHERE id = 5");
$routes->list($RUI);
$done = $db->query('SELECT status, completed_at FROM routes WHERE id = 3')->fetch(PDO::FETCH_ASSOC);
check($done['status'] === 'completed' && $done['completed_at'] === '2026-11-30 10:00:00', 'todas entregues: a rota passa a completed');

$started = $routes->start($RUI, $r1['id'])['route'];
check($started['status'] === 'in_progress' && $started['started_at'] === '2026-11-30 10:00:00', 'agora a rota planeada arranca (in_progress)');
check(array_unique(array_column($started['orders'], 'status')) === ['In Progress'], 'as suas encomendas passam a In Progress');
expectError(409, fn () => $routes->start($RUI, $r1['id']), 'arrancar duas vezes', 'ROUTE_NOT_PLANNED');
expectError(409, fn () => $routes->cancel($RUI, $r1['id']), 'cancelar depois de arrancar', 'ROUTE_NOT_PLANNED');
$last = $routes->availableOrders($RUI)['orders'];
check(array_column($last, 'id') === [103], 'encomendas em curso já não aparecem como disponíveis');
check($routes->show($RUI, $r1['id'])['route']['stops'][0]['lat'] === $started['stops'][0]['lat'], 'o traçado continua consultável durante a rota');

// A rota 5 da Sofia só tem a encomenda 9 em RTO: não pode fechar sozinha
$routes->list($SOFIA);
check($db->query('SELECT status FROM routes WHERE id = 5')->fetchColumn() === 'in_progress', 'encomenda em RTO (WP4) não fecha a rota');

// Rota sem encomendas nunca fecha por engano
$db->exec("INSERT INTO routes (id, courier_id, vehicle_id, status, created_at) VALUES (50, 6, 8, 'in_progress', '2026-11-30 08:00:00')");
$routes->list(6);
check($db->query('SELECT status FROM routes WHERE id = 50')->fetchColumn() === 'in_progress', 'rota em curso sem encomendas não é fechada');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);

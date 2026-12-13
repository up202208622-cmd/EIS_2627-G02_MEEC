<?php
declare(strict_types=1);

/**
 * Testes automáticos do WP4 (repesagem e RTO) – Guilherme.
 * Usam o núcleo do Gonçalo, o PricingService/PaymentService do João e o schema.sql do Rafael
 * convertido para SQLite (como os testes do Miguel): não precisam do XAMPP.
 *
 *   php tests/run_reweigh.php        (na raiz do repositório)
 */

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Database;
use App\Service\Clock;
use App\Service\PaymentService;
use App\Service\ReweighService;

$root = dirname(__DIR__);
require __DIR__ . '/sqlite_schema.php';
require __DIR__ . '/pod_helper.php';

spl_autoload_register(function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// ---------- Mini framework de testes (igual ao dos outros testes) ----------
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

// ---------- Base de dados de teste ----------
$dbFile = sys_get_temp_dir() . '/couriercms_wp4_' . getmypid() . '.sqlite';
createSqliteDatabase($dbFile, $root . '/sql/schema.sql');
Config::load(['db' => ['dsn' => 'sqlite:' . $dbFile]]);   // sem 'mockgateway': pagamentos em modo local
$db = Database::connection();

$clock = new Clock('2026-11-18 10:00:00');
$service = new ReweighService(clock: $clock);
$payments = new PaymentService();

// Utilizadores do schema.sql
$rui = ['id' => 2, 'role' => 'courier'];      // estafeta das encomendas 3 e 5 (rota 3, em curso)
$carlos = ['id' => 6, 'role' => 'courier'];   // estafeta da encomenda 4 (rota 4, planeada)
$ana = ['id' => 1, 'role' => 'client'];       // cliente da encomenda 3
$bruno = ['id' => 8, 'role' => 'client'];     // cliente das encomendas 4, 5 e 9

function orderRow(PDO $db, int $id): array
{
    $s = $db->prepare('SELECT * FROM orders WHERE id = :id');
    $s->execute(['id' => $id]);
    return $s->fetch(PDO::FETCH_ASSOC);
}
function lastEvent(PDO $db, int $orderId): ?array
{
    $s = $db->prepare('SELECT * FROM reweigh_events WHERE order_id = :id ORDER BY id DESC LIMIT 1');
    $s->execute(['id' => $orderId]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

// =====================================================================
section('Estafeta: lista das encomendas que tem consigo');
$parcels = $service->courierParcels($rui);
$ids = array_column($parcels, 'order_id');
check($ids === [3, 5], 'o Rui vê as encomendas 3 e 5 (as que estão com ele)');
check($parcels[0]['can_weigh'] === true, 'uma encomenda In Progress pode ser pesada');
check(array_column($service->courierParcels(['id' => 5, 'role' => 'courier']), 'order_id') === [9],
    'a Sofia vê a encomenda 9 (em RTO no schema.sql)');

// =====================================================================
section('Estafeta: validação do peso');
expectError(422, fn() => $service->reweigh($rui, 5, []), 'peso em falta', 'VALIDATION_ERROR');
expectError(422, fn() => $service->reweigh($rui, 5, ['actual_weight_kg' => 'abc']), 'peso com letras', 'VALIDATION_ERROR');
expectError(422, fn() => $service->reweigh($rui, 5, ['actual_weight_kg' => 0]), 'peso 0', 'VALIDATION_ERROR');
expectError(422, fn() => $service->reweigh($rui, 5, ['actual_weight_kg' => -2]), 'peso negativo', 'VALIDATION_ERROR');
expectError(422, fn() => $service->reweigh($rui, 5, ['actual_weight_kg' => 5000]), 'peso acima de 1000 kg', 'VALIDATION_ERROR');
expectError(422, fn() => $service->reweigh($rui, 5, ['actual_weight_kg' => ['x']]), 'peso numa lista', 'VALIDATION_ERROR');

// =====================================================================
section('Estafeta: permissões e estados');
expectError(404, fn() => $service->reweigh($carlos, 5, ['actual_weight_kg' => 3]), 'encomenda de outro estafeta', 'ORDER_NOT_FOUND');
expectError(404, fn() => $service->reweigh($rui, 999, ['actual_weight_kg' => 3]), 'encomenda que não existe', 'ORDER_NOT_FOUND');
expectError(409, fn() => $service->reweigh(['id' => 5], 9, ['actual_weight_kg' => 3]), 'encomenda já em RTO', 'ORDER_NOT_WEIGHABLE');
expectError(409, fn() => $service->reweigh($rui, 1, ['actual_weight_kg' => 3]), 'encomenda já entregue (Completed)', 'ORDER_NOT_WEIGHABLE');

// =====================================================================
section('Peso dentro do declarado: a entrega continua');
$r = $service->reweigh($rui, 3, ['actual_weight_kg' => '13.5']);   // declarado: 14.0 kg
check($r['rto'] === false && $r['status'] === 'In Progress', 'peso 13,5 kg <= 14 kg: sem RTO');
$o3 = orderRow($db, 3);
check((float) $o3['actual_weight_kg'] === 13.5 && $o3['status'] === 'In Progress', 'peso real guardado, estado igual');
check(lastEvent($db, 3) === null, 'não cria evento de repesagem');
$r = $service->reweigh($rui, 3, ['actual_weight_kg' => 14]);
check($r['rto'] === false, 'peso igual ao declarado (14 kg): sem RTO');

// =====================================================================
section('Peso acima do declarado: RTO (encomenda 5, rota em curso)');
// Encomenda 5: 8,7 km, 1,1 kg declarados, 0,01 m3 (volumétrico 2 kg), preço 6,58 €
$r = $service->reweigh($rui, 5, ['actual_weight_kg' => 3]);
check($r['rto'] === true && $r['status'] === 'RTO', 'peso 3 kg > 1,1 kg: passa a RTO');
check($r['pricing']['chargeable_before_kg'] === 2.0 && $r['pricing']['chargeable_after_kg'] === 3.0,
    'peso cobrável: 2 kg (volumétrico) -> 3 kg (real)');
check($r['pricing']['extra_fee'] === 0.3, 'taxa extra = (3 - 2) x 0,30 = 0,30 €');
check($r['pricing']['return_fee'] === 3.48, 'taxa de distância = 8,7 km x 0,40 = 3,48 €');
check($r['pricing']['total_due'] === 3.78, 'total a pagar = 3,78 €');
$o5 = orderRow($db, 5);
check($o5['status'] === 'RTO' && (float) $o5['actual_weight_kg'] === 3.0, 'encomenda em RTO com o peso real');
$e5 = lastEvent($db, 5);
check($e5 !== null && $e5['status'] === 'awaiting_payment' && (float) $e5['extra_fee'] === 0.3
    && (float) $e5['return_fee'] === 3.48 && $e5['created_at'] === '2026-11-18 10:00:00',
    'evento em reweigh_events à espera de pagamento');
expectError(409, fn() => $service->reweigh($rui, 5, ['actual_weight_kg' => 4]), 'pesar de novo uma encomenda em RTO', 'ORDER_NOT_WEIGHABLE');
check(array_column($service->courierParcels($rui), 'rto_status')[1] === 'awaiting_payment',
    'o estafeta vê a encomenda parada à espera do cliente');

// =====================================================================
section('Cliente: explicação do RTO');
$info = $service->rto($bruno, 5);
check($info['status'] === 'awaiting_payment' && $info['total_due'] === 3.78 && $info['paid'] === false,
    'o Bruno vê o RTO da encomenda 5: 3,78 € por pagar');
check(str_contains($info['explanation'], '3 kg') && str_contains($info['explanation'], '1.1 kg'),
    'a explicação diz o peso medido e o declarado');
expectError(404, fn() => $service->rto($ana, 5), 'outro cliente não vê o RTO', 'ORDER_NOT_FOUND');
expectError(404, fn() => $service->rto($ana, 3), 'encomenda sem repesagem', 'NO_RTO');

// =====================================================================
section('Cliente: pagar a diferença e libertar a encomenda');
expectError(409, fn() => $service->release($bruno, 5), 'libertar antes de pagar', 'RTO_NOT_PAID');
$charge = $service->pay($bruno, 5);
check($charge['kind'] === 'rto_fee' && $charge['amount'] === 3.78 && $charge['status'] === 'pending',
    'cobrança rto_fee de 3,78 € criada (PaymentService do João)');
$again = $service->pay($bruno, 5);
check($again['payment_id'] === $charge['payment_id'], 'pagar duas vezes reaproveita a mesma cobrança pendente');
expectError(404, fn() => $service->pay($ana, 5), 'outro cliente não pode pagar', 'ORDER_NOT_FOUND');

$payments->simulate($charge['payment_id'], $bruno, 'failed');
check($service->rto($bruno, 5)['paid'] === false, 'pagamento falhado: continua por pagar');
expectError(409, fn() => $service->release($bruno, 5), 'libertar com o pagamento falhado', 'RTO_NOT_PAID');

$charge2 = $service->pay($bruno, 5);
check($charge2['payment_id'] !== $charge['payment_id'], 'depois de falhar, nova cobrança');
$payments->simulate($charge2['payment_id'], $bruno, 'paid');
check($service->rto($bruno, 5)['paid'] === true, 'pagamento confirmado');
expectError(409, fn() => $service->pay($bruno, 5), 'pagar outra vez depois de pago', 'RTO_ALREADY_PAID');
expectError(409, fn() => $service->returnToOrigin($bruno, 5), 'devolver depois de pagar', 'RTO_ALREADY_PAID');

$done = $service->release($bruno, 5);
check($done['status'] === 'paid' && $done['order_status'] === 'In Progress', 'libertada: volta a In Progress (rota em curso)');
$o5 = orderRow($db, 5);
check($o5['status'] === 'In Progress' && abs((float) $o5['price_total'] - 10.36) < 0.001,
    'preço total = 6,58 + 3,78 = 10,36 €');
check(lastEvent($db, 5)['resolved_at'] === '2026-11-18 10:00:00', 'evento fechado com a data');
expectError(409, fn() => $service->release($bruno, 5), 'libertar duas vezes', 'NOT_ON_HOLD');

// =====================================================================
section('Rota ainda não arrancou: volta a Initiated (encomenda 4)');
$r = $service->reweigh($carlos, 4, ['actual_weight_kg' => 2.5]);   // declarado 1,1 kg
check($r['rto'] === true, 'encomenda 4 em RTO');
$c = $service->pay($bruno, 4);
$payments->simulate($c['payment_id'], $bruno, 'paid');
check($service->release($bruno, 4)['order_status'] === 'Initiated', 'rota planeada: volta a Initiated');
expectError(409, fn() => $service->reweigh($carlos, 4, ['actual_weight_kg' => 2.5]),
    'pesar outra vez depois de o cliente pagar (não cobra duas vezes)', 'WEIGHT_SETTLED');

// =====================================================================
section('Cliente não paga: volta à origem (encomenda 9 do schema.sql)');
$info9 = $service->rto($bruno, 9);
check($info9['total_due'] === 4.34 && $info9['status'] === 'awaiting_payment', 'encomenda 9: 1,14 + 3,20 = 4,34 €');
$back = $service->returnToOrigin($bruno, 9);
check($back['status'] === 'returned' && $back['order_status'] === 'Cancelled', 'evento returned, encomenda fechada');
check((int) $db->query("SELECT COUNT(*) FROM payments WHERE order_id = 9 AND kind = 'rto_fee' AND status = 'pending'")->fetchColumn() === 0,
    'a cobrança RTO por pagar fica fechada (failed)');
expectError(409, fn() => $service->pay($bruno, 9), 'pagar depois de devolvida', 'NOT_ON_HOLD');
expectError(409, fn() => $service->returnToOrigin($bruno, 9), 'devolver duas vezes', 'NOT_ON_HOLD');

// =====================================================================
section('WP5: uma encomenda em RTO não pode ser entregue');
$service->reweigh($rui, 3, ['actual_weight_kg' => 20]);
check(orderRow($db, 3)['status'] === 'RTO', 'encomenda 3 em RTO');
expectError(409, fn() => (new App\Service\DeliveryCodeService(new App\Repository\DeliveryCodeRepository(), testProofStorage()))->confirmDelivery(3, '123456', $rui, testPod()), 'e-POD de encomenda em RTO');

// =====================================================================
section('Prazo de pagamento do RTO (extra do professor): definido pelo admin, sem reembolso');
// A encomenda 3 entrou em RTO a 2026-11-18 10:00 (relógio do teste). O prazo por defeito é 5 dias.
$admin = ['id' => 4, 'role' => 'admin'];
$at = fn (string $when) => new ReweighService(clock: new Clock($when));
$deadlineAt = fn (string $when) => new App\Service\RtoDeadlineService(clock: new Clock($when));

check($deadlineAt('2026-11-18 10:00:00')->days() === 5, 'prazo por defeito: 5 dias');
expectError(422, fn () => $deadlineAt('2026-11-18 10:00:00')->update($admin, ['days' => 0]), 'prazo 0 recusado');
expectError(422, fn () => $deadlineAt('2026-11-18 10:00:00')->update($admin, ['days' => 'abc']), 'prazo que não é número recusado');
expectError(422, fn () => $deadlineAt('2026-11-18 10:00:00')->update($admin, ['days' => 400]), 'prazo acima de 365 recusado');

$early = $at('2026-11-22 09:00:00');   // 3 dias e 23 h depois: ainda dentro do prazo
check(count(array_filter($early->courierParcels($rui), fn ($p) => $p['order_id'] === 3)) === 1, 'dentro do prazo: a encomenda 3 ainda aparece ao estafeta');
check($early->rto($ana, 3)['status'] === 'awaiting_payment', 'dentro do prazo: ainda aguarda pagamento');
check($early->rto($ana, 3)['deadline_at'] === '2026-11-23 10:00:00', 'o cliente vê a data-limite (5 dias depois)');

check($deadlineAt('2026-11-24 10:00:00')->update($admin, ['days' => 10]) === ['days' => 10], 'o admin muda o prazo para 10 dias');
$late = $at('2026-11-24 10:00:00');   // 6 dias depois
check(count(array_filter($late->courierParcels($rui), fn ($p) => $p['order_id'] === 3)) === 1, 'com 10 dias, aos 6 dias a encomenda ainda aparece');
$deadlineAt('2026-11-24 10:00:00')->update($admin, ['days' => 5]);

$parcels = $late->courierParcels($rui);
check(count(array_filter($parcels, fn ($p) => $p['order_id'] === 3)) === 0, 'passado o prazo: a encomenda 3 deixa de aparecer ao estafeta');
check(orderRow($db, 3)['status'] === 'Cancelled', 'a encomenda voltou à origem (Cancelled)');
$ev = lastEvent($db, 3);
check($ev['status'] === 'returned' && $ev['resolved_at'] !== null, 'o evento RTO ficou fechado (returned)');
check($late->rto($ana, 3)['status'] === 'returned', 'o cliente vê que foi devolvida');
expectError(409, fn () => $late->pay($ana, 3), 'depois do prazo já não se paga', 'NOT_ON_HOLD');
check((int) $db->query("SELECT COUNT(*) FROM payments WHERE order_id = 3 AND kind = 'order' AND status = 'paid'")->fetchColumn() === 1,
    'sem reembolso: o pagamento inicial continua pago');
check((int) $db->query("SELECT COUNT(*) FROM payments WHERE order_id = 3 AND status = 'refunded'")->fetchColumn() === 0, 'nenhum pagamento marcado como reembolsado');

echo "\n$passed passed, $failed failed\n";
@unlink($dbFile);
exit($failed === 0 ? 0 : 1);

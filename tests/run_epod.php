<?php
declare(strict_types=1);

/**
 * Testes do bloqueio do código de entrega (WP5) e do desbloqueio pelo Staff – revisão de integração.
 * Usam o schema.sql convertido para SQLite (sem MySQL), por isso correm sem XAMPP.
 *
 *   php tests/run_epod.php        (na raiz do repositório)
 */

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Database;
use App\Service\DeliveryCodeService;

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


$dbFile = sys_get_temp_dir() . '/couriercms_epod_' . getmypid() . '.sqlite';
$pdo = createSqliteDatabase($dbFile, $root . '/sql/schema.sql');
Config::load(['db' => ['dsn' => 'sqlite:' . $dbFile]]);
Database::connection();
$svc = new DeliveryCodeService(new App\Repository\DeliveryCodeRepository(), testProofStorage());
$rui = ['id' => 2, 'role' => 'courier'];

section('Bloqueio aos 5 códigos errados e desbloqueio pelo Staff');
// Encomenda 3: do Rui, em curso, código 159038
for ($i = 1; $i <= 5; $i++) {
    expectError(422, fn () => $svc->confirmDelivery(3, '11111' . $i, $rui, testPod()), "código errado $i");
}
expectError(423, fn () => $svc->confirmDelivery(3, '159038', $rui, testPod()), 'à 6.ª tentativa, mesmo o código certo está bloqueado', 'CODE_LOCKED');
$overview = fn (int $id) => array_values(array_filter((new App\Service\StaffOverviewService())->overview()['orders'], fn ($x) => $x['id'] === $id))[0];
check($overview(3)['code_locked'] === true, 'o Staff vê a encomenda 3 com o código bloqueado');
check($overview(5)['code_locked'] === false, 'uma encomenda sem erros não aparece bloqueada');
$u = $svc->unlock(3);
check($overview(3)['code_locked'] === false, 'depois de desbloquear já não aparece bloqueada');
check($u['attempts_left'] === 5, 'Staff desbloqueia: voltam as 5 tentativas');
$r = $svc->confirmDelivery(3, '159038', $rui, testPod());
check(is_array($r), 'depois de desbloquear, o código certo conclui a entrega');
expectError(409, fn () => $svc->unlock(3), 'não se desbloqueia uma encomenda já entregue', 'ALREADY_DELIVERED');
expectError(404, fn () => $svc->unlock(999), 'encomenda sem código', 'ORDER_NOT_FOUND');
expectError(404, fn () => $svc->confirmDelivery(4, '864721', $rui, testPod()), 'o Rui não confirma a encomenda do Carlos (IDOR)', 'ORDER_NOT_FOUND');
expectError(422, fn () => $svc->confirmDelivery(5, 'abcdef', $rui, testPod()), 'código com letras recusado');

section('e-POD: a prova de entrega vai junto com o código');
// Encomenda 5 (Rui, em curso, código 307594)
$e = expectError(422, fn () => $svc->confirmDelivery(5, '307594', $rui), 'sem e-POD não há entrega');
check(isset($e->fields['pod']), 'o erro aponta para o campo "pod"');
expectError(422, fn () => $svc->confirmDelivery(5, '307594', $rui, ['type' => 'signature', 'image' => 'data:image/png;base64,AAAA']), 'imagem que não é imagem recusada');
expectError(422, fn () => $svc->confirmDelivery(5, '307594', $rui, ['type' => 'video', 'image' => testPod()['image']]), 'tipo de prova inválido recusado');
expectError(422, fn () => $svc->confirmDelivery(5, '307594', $rui, ['type' => 'photo', 'image' => 'data:text/html;base64,PHNjcmlwdD4=']), 'HTML disfarçado de imagem recusado');
$pdo = Database::connection();
check((int) $pdo->query("SELECT failed_attempts FROM delivery_codes WHERE order_id = 5")->fetchColumn() === 0,
    'uma e-POD inválida não gasta tentativas do código');
check((int) $pdo->query("SELECT COUNT(*) FROM proofs_of_delivery WHERE order_id = 5")->fetchColumn() === 0, 'nada gravado quando a e-POD é inválida');

$svc->confirmDelivery(5, '307594', $rui, testPod('photo'));
$row = $pdo->query("SELECT type, file FROM proofs_of_delivery WHERE order_id = 5")->fetch(PDO::FETCH_ASSOC);
check($row !== false && $row['type'] === 'photo', 'a e-POD fica guardada em proofs_of_delivery');
check($row !== false && is_file(testProofRoot() . '/' . $row['file']), 'e o ficheiro existe em uploads/pod');
check($row !== false && preg_match('#^uploads/pod/[0-9a-f]{32}\.png$#', $row['file']) === 1, 'com nome aleatório (nunca o do utilizador)');

section('Staff: visão geral e imagem da e-POD');
$staffSvc = new App\Service\StaffOverviewService(new App\Repository\StaffOverviewRepository(), testProofStorage());
$ov = $staffSvc->overview();
check(count($ov['orders']) >= 10 && count($ov['routes']) >= 3, 'devolve encomendas e rotas');
check(in_array(5, array_column($ov['proofs'], 'order_id'), true), 'a e-POD acabada de gravar aparece na lista');
$route3 = array_values(array_filter($ov['routes'], fn ($r) => $r['id'] === 3))[0] ?? null;
check($route3 !== null && $route3['orders'] === [3, 5], 'a rota 3 mostra as encomendas pela ordem de entrega');
$img = $staffSvc->proofImage(5);
check($img['mime'] === 'image/png' && is_file($img['path']), 'o Staff obtém a imagem da prova');
expectError(404, fn () => $staffSvc->proofImage(4), 'encomenda sem prova', 'POD_NOT_FOUND');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);

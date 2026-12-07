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
$svc = new DeliveryCodeService();
$rui = ['id' => 2, 'role' => 'courier'];

section('Bloqueio aos 5 códigos errados e desbloqueio pelo Staff');
// Encomenda 3: do Rui, em curso, código 159038
for ($i = 1; $i <= 5; $i++) {
    expectError(422, fn () => $svc->confirmDelivery(3, '11111' . $i, $rui), "código errado $i");
}
expectError(423, fn () => $svc->confirmDelivery(3, '159038', $rui), 'à 6.ª tentativa, mesmo o código certo está bloqueado', 'CODE_LOCKED');
$u = $svc->unlock(3);
check($u['attempts_left'] === 5, 'Staff desbloqueia: voltam as 5 tentativas');
$r = $svc->confirmDelivery(3, '159038', $rui);
check(is_array($r), 'depois de desbloquear, o código certo conclui a entrega');
expectError(409, fn () => $svc->unlock(3), 'não se desbloqueia uma encomenda já entregue', 'ALREADY_DELIVERED');
expectError(404, fn () => $svc->unlock(999), 'encomenda sem código', 'ORDER_NOT_FOUND');
expectError(404, fn () => $svc->confirmDelivery(4, '864721', $rui), 'o Rui não confirma a encomenda do Carlos (IDOR)', 'ORDER_NOT_FOUND');
expectError(422, fn () => $svc->confirmDelivery(5, 'abcdef', $rui), 'código com letras recusado');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);

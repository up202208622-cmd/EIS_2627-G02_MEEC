<?php
declare(strict_types=1);

/**
 * Testes de "Seguir encomenda" (Home, sem login): estado e frase por encomenda.
 * Usam o schema.sql convertido para SQLite (sem MySQL), por isso correm sem XAMPP.
 *
 *   php tests/run_track.php        (na raiz do repositório)
 */

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Database;
use App\Service\TrackService;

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

$dbFile = sys_get_temp_dir() . '/couriercms_track_' . getmypid() . '.sqlite';
createSqliteDatabase($dbFile, $root . '/sql/schema.sql');
Config::load(['db' => ['dsn' => 'sqlite:' . $dbFile]]);
Database::connection();
$svc = new TrackService();

section('Seguir encomenda (público)');
$t = $svc->status(3);
check($t['id'] === 3 && $t['status'] === 'In Progress', 'encomenda 3 (em curso): devolve o estado');
check(str_contains($t['message'], 'way'), 'e uma frase simples');
check($svc->status(1)['status'] === 'Completed' && $svc->status(1)['message'] === 'Delivered.', 'encomenda 1 entregue');
check($svc->status(8)['status'] === 'Cancelled', 'encomenda 8 cancelada');
check($svc->status(9)['status'] === 'RTO', 'encomenda 9 em RTO');
check(str_contains($svc->status(7)['message'], 'payment'), 'encomenda 7 ainda por pagar: "Waiting for payment."');
check(str_contains($svc->status(6)['message'], 'courier'), 'encomenda 6 paga, sem estafeta: espera um estafeta');
check(array_keys($t) === ['id', 'status', 'message'], 'só sai id, estado e frase (nada pessoal)');
expectError(404, fn () => $svc->status(99999), 'encomenda que não existe', 'ORDER_NOT_FOUND');
expectError(404, fn () => $svc->status(0), 'número 0', 'ORDER_NOT_FOUND');

@unlink($dbFile);
echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);

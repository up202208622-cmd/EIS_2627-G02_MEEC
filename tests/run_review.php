<?php
declare(strict_types=1);

/**
 * Testes das correções da revisão de integração (falhas 2 a 7): tentativas do código reservadas
 * antes de comparar, arranque de rotas, entrega só com a rota iniciada, entradas inesperadas e passwords com espaços.
 * Usam o schema.sql convertido para SQLite (sem MySQL), por isso correm sem XAMPP.
 *
 *   php tests/run_review.php        (na raiz do repositório)
 */

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Validator;
use App\Gateway\OsrmClient;
use App\Repository\DeliveryCodeRepository;
use App\Repository\RouteRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\Clock;
use App\Service\DeliveryCodeService;
use App\Service\RouteService;
use App\Service\VehicleService;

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



// Como no bootstrap.php: avisos do PHP viram exceções (é isto que dava erro 500 com listas no lugar de texto).
set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    throw new ErrorException($msg, 0, $no, $file, $line);
});

$dbFile = sys_get_temp_dir() . '/couriercms_review_' . getmypid() . '.sqlite';
$pdo = createSqliteDatabase($dbFile, $root . '/sql/schema.sql');
$pdo->exec(mysqlSchemaToSqlite(file_get_contents($root . '/sql/seed_wp2_demo.sql')));
Config::load(['db' => ['dsn' => 'sqlite:' . $dbFile]]);
Database::connection();
$db = Database::connection();
$codes = new DeliveryCodeService(new App\Repository\DeliveryCodeRepository(), testProofStorage());
$rui = ['id' => 2, 'role' => 'courier'];

// =====================================================================
section('Falha 2 – limite de códigos com pedidos em paralelo');
// =====================================================================
$repo = new DeliveryCodeRepository();
$granted = 0;
for ($i = 0; $i < 100; $i++) {              // 100 "pedidos ao mesmo tempo" sobre a encomenda 3
    $granted += $repo->reserveAttempt(3, 5) ? 1 : 0;
}
check($granted === 5, "de 100 tentativas só 5 são reservadas (reservadas: $granted)");
expectError(423, fn () => $codes->confirmDelivery(3, '159038', $rui, testPod()), 'bloqueado: nem o código certo passa', 'CODE_LOCKED');
$codes->unlock(3);
$db->exec('UPDATE delivery_codes SET failed_attempts = 4 WHERE order_id = 3');
$e = expectError(422, fn () => $codes->confirmDelivery(3, '000000', $rui, testPod()), 'quinto erro: avisa que já não restam tentativas');
check($e !== null && str_contains(json_encode($e->fields), '0 attempt'), 'a mensagem diz "0 attempt(s) left"');
$codes->unlock(3);
$db->exec('UPDATE delivery_codes SET failed_attempts = 4 WHERE order_id = 3');
check(is_array($codes->confirmDelivery(3, '159038', $rui, testPod())), 'o código certo à 5.ª tentativa ainda conclui a entrega');

// =====================================================================
section('Falha 4 – só se entrega depois de a rota arrancar');
// =====================================================================
// A encomenda 101 está aceite (Initiated), sem rota iniciada
expectError(409, fn () => $codes->confirmDelivery(101, '573142', $rui, testPod()), 'encomenda Initiated não pode ser entregue', 'ORDER_NOT_STARTED');
check((int) $db->query('SELECT failed_attempts FROM delivery_codes WHERE order_id = 101')->fetchColumn() === 0, 'e esse pedido não gasta tentativas');

// =====================================================================
section('Falhas 3 e 5 – arrancar rotas');
// =====================================================================
$routes = new RouteService(new RouteRepository(), new OsrmClient('http://osrm.test', 5, fn (string $u): ?string => null), new Clock('2026-12-07 10:00:00'));
// A rota 3 do Rui tem as encomendas 3 (entregue acima) e 5 (ainda em curso): fica ativa.
check($db->query("SELECT status FROM routes WHERE id = 3")->fetchColumn() === 'in_progress', 'a rota 3 continua em curso (falta a encomenda 5)');
$a = $routes->create(2, ['vehicle_id' => 1, 'order_ids' => [101, 102]])['route']['id'];
$b = $routes->create(2, ['vehicle_id' => 1, 'order_ids' => [103]])['route']['id'];
expectError(409, fn () => $routes->start(2, $a), 'não arranca com outra rota em curso (a 3)', 'ROUTE_ALREADY_ACTIVE');
// Entrega da 5 sem ninguém abrir a lista de rotas: o start deve fechar a rota 3 sozinho (falha 5)
$codes->confirmDelivery(5, '307594', $rui, testPod());
$r = $routes->start(2, $a);
check($r['route']['status'] === 'in_progress', 'falha 5: start fecha a rota terminada e arranca a seguinte');
check($db->query("SELECT status FROM routes WHERE id = 3")->fetchColumn() === 'completed', 'a rota 3 ficou completed');
// Falha 3: o segundo arranque (outra rota planeada) é recusado dentro da transação
$direct = (new RouteRepository())->start($b, 2, '2026-12-07 10:01:00');
check($direct === 'active', 'falha 3: o repositório recusa o 2.º arranque ("active") e a rota B fica planned');
check($db->query("SELECT status FROM routes WHERE id = $b")->fetchColumn() === 'planned', 'rota B continua planned');
check((int) $db->query("SELECT COUNT(*) FROM routes WHERE courier_id = 2 AND status = 'in_progress'")->fetchColumn() === 1, 'só há uma rota em curso por estafeta');
// Agora a 101 já está In Progress e pode ser entregue
check(is_array($codes->confirmDelivery(101, '573142', $rui, testPod())), 'depois de a rota arrancar, a encomenda 101 pode ser entregue');

// =====================================================================
section('Falha 6 – entradas inesperadas dão 422, nunca 500');
// =====================================================================
$req = new Request('POST', '/auth/login', ['email' => ['x'], 'password' => ['y'], 'code' => ['1']], ['status' => ['a']]);
check($req->text('email') === '' && $req->text('code') === '' && $req->queryText('status', 'pending') === 'pending', 'Request::text() devolve o valor por defeito quando vem uma lista');
$auth = new AuthService();
expectError(422, fn () => $auth->register(['name' => ['a'], 'username' => ['b'], 'email' => ['c'], 'phone' => [], 'nif' => [], 'password' => ['p']]), 'registo com listas no lugar de texto');
expectError(422, fn () => $auth->updateProfile(['id' => 1], ['name' => ['a'], 'username' => 'abc', 'email' => 'a@b.pt', 'phone' => '912345678', 'nif' => '123456789', 'new_password' => ['x'], 'current_password' => ['y']]), 'perfil com listas no lugar de texto');
$vehicles = new VehicleService();
expectError(422, fn () => $vehicles->register(2, ['vehicle_type_id' => ['1'], 'license_plate' => ['AA-00-AA'], 'model' => ['x']], []), 'veículo com listas no lugar de texto');
check((new Validator(['p' => ['x']]))->raw('p') === '', 'Validator::raw() devolve texto vazio quando não é texto');

// =====================================================================
section('Falha 7 – password com espaços no início ou no fim');
// =====================================================================
function validNif(string $base): string
{
    $s = 0;
    foreach (str_split($base) as $i => $d) {
        $s += (int) $d * (9 - $i);
    }
    $r = $s % 11;
    return $base . ($r < 2 ? 0 : 11 - $r);
}
$user = $auth->register(['name' => 'Teste Espacos', 'username' => 'espacos1', 'email' => 'espacos1@teste.pt', 'phone' => '931234567',
    'nif' => validNif('34567812'), 'password' => '  Abc12345  ', 'password2' => '  Abc12345  ', 'role' => 'admin']);
check($user['role'] === 'client', 'o campo "role":"admin" é ignorado no registo');
$hash = (new UserRepository())->findPasswordHash((int) $user['id']);
check(password_verify('  Abc12345  ', $hash), 'o login com a password exatamente como foi escrita funciona');
check(!password_verify('Abc12345', $hash), 'e a versão sem espaços não funciona');
expectError(422, fn () => $auth->register(['name' => 'Outro Teste', 'username' => 'espacos2', 'email' => 'espacos2@teste.pt', 'phone' => '931234568',
    'nif' => validNif('34567813'), 'password' => 'Abc12345 ', 'password2' => 'Abc12345']), 'a confirmação tem de ser igual, espaços incluídos');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);

<?php
declare(strict_types=1);

/**
 * Testes automáticos do Admin (Guilherme): tarifas, dashboard e importação/exportação CSV.
 * SQLite com o schema.sql do Rafael (como os outros testes): não precisam do XAMPP.
 *
 *   php tests/run_admin.php        (na raiz do repositório)
 */

use App\Core\ApiException;
use App\Core\Config;
use App\Core\Database;
use App\Service\Clock;
use App\Service\CsvService;
use App\Service\DashboardService;
use App\Service\PricingService;
use App\Service\RateService;
use App\Service\ReweighService;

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
function count1(PDO $db, string $sql, array $p = []): int
{
    $s = $db->prepare($sql);
    $s->execute($p);
    return (int) $s->fetchColumn();
}

$dbFile = sys_get_temp_dir() . '/couriercms_admin_' . getmypid() . '.sqlite';
createSqliteDatabase($dbFile, $root . '/sql/schema.sql');
Config::load(['db' => ['dsn' => 'sqlite:' . $dbFile]]);
$db = Database::connection();

$clock = new Clock('2026-11-18 10:00:00');
$admin = ['id' => 4, 'role' => 'admin', 'name' => 'Pedro Almeida'];

// =====================================================================
section('Tarifas: exemplo do enunciado (secção 5.2)');
$rates = new RateService(clock: $clock);
$o = $rates->overview();
check($o['current']['base_fee'] === 2.5 && $o['current']['rate_km'] === 0.4 && $o['current']['rate_kg'] === 0.3,
    'tarifas do schema.sql: 2,50 € + 0,40 €/km + 0,30 €/kg');
check($o['example']['volumetric_weight_kg'] === 4.0 && $o['example']['chargeable_weight_kg'] === 4.0,
    'exemplo: 0,02 m3 x 200 = 4 kg volumétrico > 3 kg reais');
check($o['example']['distance_fee'] === 6.0 && $o['example']['weight_fee'] === 1.2 && $o['example']['total'] === 9.7,
    'exemplo: 2,50 + 6,00 + 1,20 = 9,70 €');

section('Tarifas: validação');
expectError(422, fn() => $rates->update($admin, []), 'sem valores', 'VALIDATION_ERROR');
$e = expectError(422, fn() => $rates->update($admin, ['base_fee' => 'abc', 'rate_km' => -1, 'rate_kg' => 0.305]),
    'texto, negativo e 3 casas decimais', 'VALIDATION_ERROR');
check($e !== null && isset($e->fields['base_fee'], $e->fields['rate_km'], $e->fields['rate_kg']), 'um erro por campo');
expectError(422, fn() => $rates->update($admin, ['base_fee' => 5000, 'rate_km' => 0.4, 'rate_kg' => 0.3]),
    'valor acima de 1000 €', 'VALIDATION_ERROR');
expectError(422, fn() => $rates->update($admin, ['base_fee' => ['x'], 'rate_km' => 0.4, 'rate_kg' => 0.3]),
    'valor numa lista', 'VALIDATION_ERROR');

section('Tarifas: alterar');
$o = $rates->update($admin, ['base_fee' => '3', 'rate_km' => '0,50', 'rate_kg' => 0.25]);
check($o['current']['base_fee'] === 3.0 && $o['current']['rate_km'] === 0.5 && $o['current']['rate_kg'] === 0.25,
    'novas tarifas ativas (aceita "0,50" com vírgula)');
check($o['example']['total'] === 11.5, 'exemplo com as novas tarifas: 3 + 7,50 + 1,00 = 11,50 €');
check(count($o['history']) === 2 && $o['history'][0]['updated_by'] === 'Pedro Almeida', 'histórico: 2 linhas, a nova do admin');
$p = (new PricingService())->price(15, 3, 0.02);
check($p['total'] === 11.5, 'o PricingService do João já usa as novas tarifas');
check(count1($db, 'SELECT price_total * 100 FROM orders WHERE id = 6') === 917, 'encomendas antigas mantêm o preço (9,17 €)');
$rates->update($admin, ['base_fee' => 2.5, 'rate_km' => 0.4, 'rate_kg' => 0.3]);   // volta às do enunciado

// =====================================================================
section('Dashboard');
$d = (new DashboardService(clock: $clock))->summary();
check($d['orders']['by_status'] === ['Pending' => 2, 'Initiated' => 1, 'In Progress' => 2, 'Completed' => 4, 'Cancelled' => 1, 'RTO' => 1],
    'encomendas por estado (todos os 6 estados)');
check($d['orders']['completed'] === 4 && $d['orders']['in_transit'] === 3 && $d['orders']['total'] === 11,
    '4 concluídas, 3 em trânsito, 11 no total');
check($d['accounts']['couriers_active'] === count1($db, "SELECT COUNT(*) FROM users WHERE role='courier' AND status='active'"),
    'estafetas ativos = ' . $d['accounts']['couriers_active']);
check(array_sum(array_column($d['vehicles_by_type'], 'total')) === count1($db, 'SELECT COUNT(*) FROM vehicles'),
    'veículos por tipo somam o total de veículos');
check($d['monthly_gains'] !== [] && $d['monthly_gains'][0]['month'] === '2026-10', 'ganhos por mês (a começar em 2026-10)');
$sumGains = round(array_sum(array_column($d['monthly_gains'], 'gains')), 2);
check($sumGains === $d['revenue']['total'], 'soma dos ganhos mensais = receita total (' . $sumGains . ' €)');
check(count($d['orders_last_days']) === 7 && end($d['orders_last_days'])['date'] === '2026-11-18', 'últimos 7 dias, a acabar hoje');
check($d['delivery']['delivered'] === 4 && $d['delivery']['average_hours'] !== null, 'tempo médio de entrega: ' . $d['delivery']['average_hours'] . ' h');
check($d['rto']['orders_with_rto'] === 1 && $d['rto']['by_status']['awaiting_payment'] === 1, 'RTO: 1 encomenda à espera de pagamento');

// O dashboard acompanha o WP4: nova repesagem -> mais um RTO
(new ReweighService(clock: $clock))->reweigh(['id' => 2], 5, ['actual_weight_kg' => 3]);
$d2 = (new DashboardService(clock: $clock))->summary();
check($d2['rto']['orders_with_rto'] === 2 && $d2['orders']['by_status']['RTO'] === 2, 'depois de uma repesagem: 2 RTO');

// =====================================================================
section('CSV: exportar');
$csv = new CsvService(clock: $clock);
$u = $csv->export('users');
check(str_starts_with($u['content'], "\xEF\xBB\xBF" . 'id,name,username,email'), 'users: BOM + cabeçalho');
check(!str_contains($u['content'], 'password') && !str_contains($u['content'], '$2y$'), 'nunca exporta a password nem o hash');
check(!str_contains($u['content'], 'admin@demo.com') && !str_contains($u['content'], 'staff@demo.com'),
    'users só tem clientes e estafetas');
check(str_contains($csv->export('staff')['content'], 'staff@demo.com'), 'staff exportado à parte');
$v = $csv->export('vehicles');
check($v['rows'] === count1($db, 'SELECT COUNT(*) FROM vehicles') && str_contains($v['content'], 'courier_email,vehicle_type'), 'veículos com o email do estafeta e o tipo');
$ord = $csv->export('orders');
check(str_contains($ord['content'], ',-8.') && !str_contains($ord['content'], "'-8."), 'longitudes negativas ficam números');
check($ord['filename'] === 'orders_2026-11-18.csv', 'nome do ficheiro com a data');
expectError(404, fn() => $csv->export('payments'), 'tipo desconhecido', 'UNKNOWN_ENTITY');

section('CSV: proteção contra fórmulas do Excel');
$db->exec("UPDATE users SET name = '=HYPERLINK(\"http://x\")' WHERE id = 1");
check(str_contains($csv->export('users')['content'], "\"'=HYPERLINK"), 'um nome começado por = sai com apóstrofo');
$db->exec("UPDATE users SET name = 'Ana Costa' WHERE id = 1");

// =====================================================================
section('CSV: importar utilizadores');
$good = "name,username,email,phone,nif,role,employee_number,password\n"
      . "Rita Gomes,rgomes,rita@demo.com,912000111,123456789,client,,Rita1234\n"
      . "Tiago Reis,treis,tiago@demo.com,913000222,111111110,courier,CRR-0999,Tiago1234\n";
// 123456789 já é do cliente 1 -> trocamos por NIFs livres e válidos
$good = str_replace('123456789', '242424244', $good);
$res = $csv->import($admin, 'users', $good);
check($res['imported'] === 2, '2 utilizadores importados');
$hash = (string) $db->query("SELECT password_hash FROM users WHERE email = 'rita@demo.com'")->fetchColumn();
check(str_starts_with($hash, '$2y$') && password_verify('Rita1234', $hash), 'password guardada como hash bcrypt');
$tiago = $db->query("SELECT role, status, employee_number FROM users WHERE email = 'tiago@demo.com'")->fetch(PDO::FETCH_ASSOC);
check($tiago['role'] === 'courier' && $tiago['status'] === 'active' && $tiago['employee_number'] === 'CRR-0999',
    'estafeta importado ativo, com o número CRR (pode fazer login)');

$bad = "name;username;email;phone;nif;role;employee_number;password\n"
     . "Rita Gomes;rgomes2;rita@demo.com;912000111;242424244;client;;Rita1234\n"      // email e NIF já existem
     . "Zé;z;ze@x;123;999;admin;;abc\n"                                                // tudo errado
     . "Joana Lima;jlima;joana@demo.com;914000333;199999996;courier;;Joana1234\n"     // estafeta sem CRR
     . "Joana Lima;jlima;joana2@demo.com;914000334;199999996;client;;Joana1234\n";    // username e NIF repetidos no ficheiro
$e = expectError(422, fn() => $csv->import($admin, 'users', $bad), 'ficheiro com erros (separador ;)', 'IMPORT_INVALID');
$rows = $e?->fields['rows'] ?? [];
$at = fn(int $line, string $field) => count(array_filter($rows, fn($r) => $r['line'] === $line && $r['field'] === $field)) === 1;
check($at(2, 'email') && $at(2, 'nif'), 'linha 2: email e NIF já existem');
check($at(3, 'name') && $at(3, 'username') && $at(3, 'email') && $at(3, 'role') && $at(3, 'password'), 'linha 3: vários erros');
check($at(4, 'employee_number'), 'linha 4: estafeta sem número CRR');
check($at(5, 'username') && $at(5, 'nif'), 'linha 5: repetido no próprio ficheiro');
check(count1($db, "SELECT COUNT(*) FROM users WHERE email IN ('joana@demo.com','joana2@demo.com')") === 0,
    'com erros não grava nada (nem as linhas boas)');

expectError(422, fn() => $csv->import($admin, 'users', "name,email\nA,b@c.pt\n"), 'faltam colunas', 'VALIDATION_ERROR');
expectError(422, fn() => $csv->import($admin, 'users', ''), 'ficheiro vazio', 'VALIDATION_ERROR');
expectError(422, fn() => $csv->import($admin, 'users', "name,username,email,phone,nif,role,password\n"), 'só cabeçalho', 'VALIDATION_ERROR');
expectError(422, fn() => $csv->import($admin, 'users', str_repeat('x', 1048577)), 'ficheiro com mais de 1 MB', 'VALIDATION_ERROR');

section('CSV: importar staff');
$res = $csv->import($admin, 'staff', "\xEF\xBB\xBF" . "name,username,email,phone,nif,employee_number,password,status\n"
    . "Paula Neves,pneves,paula@couriercms.com,915000444,180000004,STF-0777,Paula1234,pending\n");
check($res['imported'] === 1, 'staff importado (com BOM do Excel)');
check(count1($db, "SELECT COUNT(*) FROM users WHERE email='paula@couriercms.com' AND role='staff' AND status='pending'") === 1,
    'fica staff pendente (o admin aprova depois)');
expectError(422, fn() => $csv->import($admin, 'staff', "name,username,email,phone,nif,employee_number,password\n"
    . "Rui Paz,rpaz,rpaz@couriercms.com,915000445,180000012,CRR-0001,Rui12345\n"), 'staff com número CRR', 'IMPORT_INVALID');

section('CSV: importar veículos');
$res = $csv->import($admin, 'vehicles', "courier_email,vehicle_type,license_plate,model,insurance_expiry_date,inspection_expiry_date,approval_status\n"
    . "tiago@demo.com,van,aa-11-bb,Renault Kangoo,2027-06-30,2027-03-31,approved\n");
check($res['imported'] === 1, 'veículo importado');
$veh = $db->query("SELECT * FROM vehicles WHERE license_plate = 'AA-11-BB'")->fetch(PDO::FETCH_ASSOC);
check($veh !== false && $veh['approval_status'] === 'approved' && (int) $veh['reviewed_by'] === 4, 'matrícula em maiúsculas, aprovado pelo admin');
$e = expectError(422, fn() => $csv->import($admin, 'vehicles', "courier_email,vehicle_type,license_plate,model,insurance_expiry_date,inspection_expiry_date\n"
    . "client@demo.com,plane,123,X,2027-02-30,31/12/2027\n"), 'veículo com tudo errado', 'IMPORT_INVALID');
$fields = array_column($e?->fields['rows'] ?? [], 'field');
check(array_diff(['courier_email', 'vehicle_type', 'license_plate', 'insurance_expiry_date', 'inspection_expiry_date'], $fields) === [],
    'erros: não é estafeta, tipo, matrícula e as duas datas');
expectError(422, fn() => $csv->import($admin, 'vehicles', "courier_email,vehicle_type,license_plate,model,insurance_expiry_date,inspection_expiry_date\n"
    . "tiago@demo.com,van,AA-11-BB,X,2027-01-01,2027-01-01\n"), 'matrícula que já existe', 'IMPORT_INVALID');

section('CSV: importar encomendas');
$res = $csv->import($admin, 'orders', "client_email,origin_lat,origin_long,dest_lat,dest_long,declared_weight_kg,declared_vol_m3\n"
    . "rita@demo.com,41.178,-8.596,41.1496,-8.6109,3,0.02\n");
check($res['imported'] === 1, 'encomenda importada');
$ordRow = $db->query("SELECT o.* FROM orders o JOIN users u ON u.id = o.client_id WHERE u.email = 'rita@demo.com'")->fetch(PDO::FETCH_ASSOC);
$expected = (new PricingService())->price((float) $ordRow['distance_km'], 3, 0.02)['total'];
check($ordRow['status'] === 'Pending' && abs((float) $ordRow['price_total'] - $expected) < 0.001,
    'fica Pending, com o preço da fórmula (' . $ordRow['price_total'] . ' € para ' . $ordRow['distance_km'] . ' km)');
check(count1($db, 'SELECT COUNT(*) FROM payments WHERE order_id = :id', ['id' => $ordRow['id']]) === 0,
    'não fica paga: só aparece aos estafetas depois de o cliente pagar (WP1)');
expectError(422, fn() => $csv->import($admin, 'orders', "client_email,origin_lat,origin_long,dest_lat,dest_long,declared_weight_kg,declared_vol_m3\n"
    . "courier@demo.com,95,-8.5,41,-200,0,-1\n"), 'encomenda com coordenadas e pesos inválidos', 'IMPORT_INVALID');

section('CSV: exportar e voltar a importar (ida e volta)');
$staffCsv = $csv->export('staff')['content'];
$e = expectError(422, fn() => $csv->import($admin, 'staff', $staffCsv), 'reimportar o export sem password', 'VALIDATION_ERROR');
check(str_contains($e?->fields['file'] ?? '', 'password'), 'avisa que falta a coluna password');

echo "\n$passed passed, $failed failed\n";
@unlink($dbFile);
exit($failed === 0 ? 0 : 1);

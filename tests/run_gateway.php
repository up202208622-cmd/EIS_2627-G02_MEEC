<?php
declare(strict_types=1);

/**
 * Testes dos acessos à rede (OSRM) quando não há internet nem a extensão cURL (caso típico do XAMPP).
 * O erro-handler da aplicação transforma avisos em exceções, mas deve respeitar o operador @.
 *
 *   php tests/run_gateway.php
 *   php -d disable_functions=curl_init,curl_exec,curl_setopt_array,curl_getinfo,curl_close tests/run_gateway.php   (sem cURL)
 */

use App\Gateway\OsrmClient;
use App\Gateway\OsrmDistance;

$root = dirname(__DIR__);
spl_autoload_register(function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// O mesmo handler que o src/bootstrap.php instala.
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$passed = 0;
$failed = 0;
function check(bool $ok, string $label): void
{
    global $passed, $failed;
    if ($ok) { $passed++; } else { $failed++; echo "FAIL: $label\n"; }
}

// Porta 9 = ninguém a ouvir: o pedido falha logo.
$client = new OsrmClient('http://127.0.0.1:9', 1);
$route = $client->route([['lat' => 41.1467, 'long' => -8.611], ['lat' => 41.158, 'long' => -8.629]]);
check($route['source'] === 'estimate', 'sem OSRM a rota usa a estimativa em linha reta');
check($route['distance_km'] > 0, 'a estimativa tem distância');

$silenced = @file_get_contents('http://127.0.0.1:9/x');
check($silenced === false, '@file_get_contents falha sem lançar exceção');

$threw = false;
try { file_get_contents('http://127.0.0.1:9/x'); } catch (ErrorException) { $threw = true; }
check($threw, 'sem @ o aviso continua a ser exceção (erros reais não ficam escondidos)');

// OsrmDistance (preço): sem rede lança RuntimeException, que o PricingService apanha; nunca um Error.
try {
    (new OsrmDistance())->km(41.14, -8.61, 41.15, -8.62);
    check(true, 'OsrmDistance respondeu (há rede)');
} catch (RuntimeException) {
    check(true, 'OsrmDistance sem rede lança RuntimeException (o preço usa a linha reta)');
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);

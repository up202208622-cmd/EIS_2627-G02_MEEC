<?php
declare(strict_types=1);

namespace App\Gateway;

use App\Core\Config;
use RuntimeException;

// ===== WP1: adaptador do MockGateway (https://mockgateway.com) =====
// O MockGateway simula um gateway de pagamentos (tipo Stripe):
//   1. init:   o servidor pede um pagamento -> recebe payment_id e payment_url.
//   2. O cliente abre o payment_url e escolhe o resultado (sucesso, recusado, ...).
//   3. verify: o servidor pergunta o estado ao gateway (nunca confia no browser).
//
// Modo 'local': se não houver chave no config.php (ou se a rede falhar na defesa),
// o pagamento é simulado aqui e o cliente escolhe o resultado na própria página.
final class MockGateway
{
    private const BASE_URL = 'https://mockgateway.com/api/pg/';

    // Palavras que o gateway pode usar para "pago" e "falhado".
    private const PAID_WORDS = ['paid', 'success', 'succeeded', 'successful', 'completed', 'approved', 'captured'];
    private const FAILED_WORDS = ['failed', 'declined', 'cancelled', 'canceled', 'timeout', 'timed_out', 'expired', 'rejected', 'error'];

    private string $mode;
    private string $slug;
    private string $key;
    private string $currency;

    public function __construct(?array $settings = null)
    {
        $settings ??= self::settingsFromConfig();
        $this->slug = (string) ($settings['slug'] ?? '');
        $this->key = (string) ($settings['key'] ?? '');
        $this->currency = (string) ($settings['currency'] ?? 'EUR');

        $wantsRemote = ($settings['mode'] ?? 'remote') === 'remote';
        $this->mode = $wantsRemote && $this->slug !== '' && $this->key !== '' ? 'remote' : 'local';
    }

    public function mode(): string
    {
        return $this->mode;
    }

    // Cria o pagamento. Devolve ['payment_id' => ..., 'payment_url' => ... ou null no modo local].
    public function init(float $amount): array
    {
        if ($this->mode === 'local') {
            return ['payment_id' => 'LOCAL-' . bin2hex(random_bytes(8)), 'payment_url' => null];
        }

        // O template Stripe só aceita inteiros: o valor vai em cêntimos (9.70 € -> 970).
        $data = $this->request('POST', 'init', [
            'amount'   => (int) round($amount * 100),
            'currency' => $this->currency,
        ]);

        $id = $data['payment_id'] ?? $data['id'] ?? null;
        $url = $data['payment_url'] ?? $data['url'] ?? $data['checkout_url'] ?? null;
        if (!is_string($id) || !is_string($url)) {
            throw new RuntimeException('MockGateway answered without payment_id/payment_url.');
        }
        return ['payment_id' => $id, 'payment_url' => $url];
    }

    // Estado no gateway: 'paid', 'failed' ou 'pending'.
    public function status(string $paymentId): string
    {
        if ($this->mode === 'local') {
            return 'pending';   // no modo local quem decide é o PaymentService::simulate
        }

        $data = $this->request('GET', 'verify/' . rawurlencode($paymentId));
        $status = strtolower((string) ($data['status'] ?? $data['data']['status'] ?? ''));

        if (in_array($status, self::PAID_WORDS, true)) {
            return 'paid';
        }
        if (in_array($status, self::FAILED_WORDS, true)) {
            return 'failed';
        }
        return 'pending';
    }

    // Pedido HTTP ao MockGateway com cURL. Qualquer falha -> RuntimeException.
    private function request(string $method, string $path, ?array $body = null): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is not enabled (needed for the MockGateway).');
        }
        $curl = curl_init(self::BASE_URL . rawurlencode($this->slug) . '/' . $path);
        $headers = ['Authorization: Bearer ' . $this->key, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);

        $raw = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            throw new RuntimeException('MockGateway unreachable: ' . $error);
        }
        $data = json_decode((string) $raw, true);
        if ($httpCode >= 400 || !is_array($data)) {
            throw new RuntimeException('MockGateway error (HTTP ' . $httpCode . ').');
        }
        return $data;
    }

    // Lê a secção 'mockgateway' do config.php (fora do Git). Sem ela -> modo local.
    private static function settingsFromConfig(): array
    {
        $settings = Config::get('mockgateway', []);
        return is_array($settings) ? $settings : [];
    }
}

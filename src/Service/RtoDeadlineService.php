<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Repository\ReweighRepository;
use App\Repository\SettingsRepository;

// ===== WP4 (extra aceite pelo professor): prazo de pagamento do RTO =====
// Uma encomenda em RTO espera que o cliente pague a taxa. O administrador define X dias:
//   - passados X dias sem pagamento, a encomenda volta à origem (fica Cancelled), por isso
//     deixa de aparecer ao estafeta (nas encomendas dele e na rota);
//   - não há reembolso: o pagamento inicial fica como está.
// Não há tarefa agendada: quem precisa de ver o estado certo chama closeOverdue() antes de ler
// (a página do estafeta, a rota, a explicação do RTO do cliente, o dashboard, o Staff).
final class RtoDeadlineService
{
    public const KEY = 'rto_deadline_days';
    public const DEFAULT_DAYS = 5;
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 365;

    public function __construct(
        private readonly ReweighRepository $events = new ReweighRepository(),
        private readonly SettingsRepository $settings = new SettingsRepository(),
        private readonly Clock $clock = new Clock()
    ) {
    }

    public function days(): int
    {
        $raw = $this->settings->get(self::KEY);
        $days = $raw !== null && ctype_digit($raw) ? (int) $raw : self::DEFAULT_DAYS;
        return max(self::MIN_DAYS, min(self::MAX_DAYS, $days));
    }

    /** Admin: muda o prazo. */
    public function update(array $admin, array $data): array
    {
        $raw = $data['days'] ?? null;
        $ok = is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)));
        $days = $ok ? (int) $raw : 0;
        if (!$ok || $days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw ApiException::validation([
                'days' => 'Use a whole number of days between ' . self::MIN_DAYS . ' and ' . self::MAX_DAYS . '.',
            ]);
        }
        $this->settings->set(self::KEY, (string) $days, (int) $admin['id'], $this->clock->nowString());
        return ['days' => $days];
    }

    /** Data-limite de pagamento de um RTO criado em $createdAt. */
    public function deadlineAt(string $createdAt): string
    {
        return (new \DateTimeImmutable($createdAt))->modify('+' . $this->days() . ' days')->format('Y-m-d H:i:s');
    }

    /** Fecha os RTO cujo prazo passou sem pagamento. Devolve quantos fechou. */
    public function closeOverdue(): int
    {
        $now = $this->clock->nowString();
        $cutoff = $this->clock->now()->modify('-' . $this->days() . ' days')->format('Y-m-d H:i:s');
        $closed = 0;
        foreach ($this->events->overdueEvents($cutoff) as $event) {
            $orderId = (int) $event['order_id'];
            if ($this->events->openEventIsPaid($orderId)) {
                continue;   // já pagou: só falta continuar a entrega, não expira
            }
            try {
                $this->events->transaction(function () use ($event, $orderId, $now): void {
                    // Se outro pedido já o fechou entretanto, não há nada a fazer: desfaz e segue.
                    if (!$this->events->returnToOrigin((int) $event['id'], $orderId, $now)) {
                        throw new \RuntimeException('already closed');
                    }
                });
                $closed++;
            } catch (\RuntimeException) {
                // fechado por outro pedido ao mesmo tempo
            }
        }
        return $closed;
    }
}

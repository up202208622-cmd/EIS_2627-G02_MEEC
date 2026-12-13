<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Definições do sistema (tabela settings: nome -> valor) =====
final class SettingsRepository extends Repository
{
    public function get(string $name): ?string
    {
        $value = $this->fetchValue('SELECT value FROM settings WHERE name = :name', ['name' => $name]);
        return $value === false || $value === null ? null : (string) $value;
    }

    public function set(string $name, string $value, int $adminId, string $now): void
    {
        if ($this->get($name) === null) {
            $this->execute(
                'INSERT INTO settings (name, value, updated_by, updated_at) VALUES (:name, :value, :admin, :now)',
                ['name' => $name, 'value' => $value, 'admin' => $adminId, 'now' => $now]
            );
            return;
        }
        $this->execute(
            'UPDATE settings SET value = :value, updated_by = :admin, updated_at = :now WHERE name = :name',
            ['name' => $name, 'value' => $value, 'admin' => $adminId, 'now' => $now]
        );
    }
}

<?php
declare(strict_types=1);

namespace App\Repository;

// ===== Admin: importação/exportação CSV (Guilherme) – acesso a dados =====
// Exporta e importa utilizadores, staff, veículos e encomendas.
// Nunca exporta o password_hash. Todas as queries usam :marcadores.
final class CsvRepository extends Repository
{
    // ---------- Exportação ----------

    public function exportUsers(): array
    {
        return $this->fetchAll(
            'SELECT id, name, username, email, phone, nif, role, employee_number, status, created_at
               FROM users WHERE role IN (\'client\', \'courier\') ORDER BY id'
        );
    }

    public function exportStaff(): array
    {
        return $this->fetchAll(
            'SELECT id, name, username, email, phone, nif, employee_number, status, created_at
               FROM users WHERE role = \'staff\' ORDER BY id'
        );
    }

    public function exportVehicles(): array
    {
        return $this->fetchAll(
            'SELECT v.id, u.email AS courier_email, vt.type_name AS vehicle_type, v.license_plate, v.model,
                    v.insurance_expiry_date, v.inspection_expiry_date, v.approval_status, v.created_at
               FROM vehicles v
               JOIN users u ON u.id = v.courier_id
               JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
              ORDER BY v.id'
        );
    }

    public function exportOrders(): array
    {
        return $this->fetchAll(
            'SELECT o.id, c.email AS client_email, k.email AS courier_email, o.status,
                    o.origin_lat, o.origin_long, o.dest_lat, o.dest_long, o.distance_km,
                    o.declared_weight_kg, o.declared_vol_m3, o.actual_weight_kg, o.price_total,
                    CASE WHEN EXISTS (SELECT 1 FROM payments p
                                       WHERE p.order_id = o.id AND p.kind = \'order\' AND p.status = \'paid\')
                         THEN \'yes\' ELSE \'no\' END AS paid,
                    o.created_at, o.delivered_at
               FROM orders o
               JOIN users c ON c.id = o.client_id
               LEFT JOIN users k ON k.id = o.courier_id
              ORDER BY o.id'
        );
    }

    // ---------- Verificações para a importação ----------

    public function emailTaken(string $email): bool
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(:v)', ['v' => $email]) > 0;
    }

    public function usernameTaken(string $username): bool
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(:v)', ['v' => $username]) > 0;
    }

    public function nifTaken(string $nif): bool
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM users WHERE nif = :v', ['v' => $nif]) > 0;
    }

    public function employeeTaken(string $number): bool
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM users WHERE employee_number = :v', ['v' => $number]) > 0;
    }

    public function plateTaken(string $plate): bool
    {
        return (int) $this->fetchValue('SELECT COUNT(*) FROM vehicles WHERE license_plate = :v', ['v' => $plate]) > 0;
    }

    // Id de um utilizador ativo com aquele email e papel (ou null).
    public function userIdByEmail(string $email, string $role): ?int
    {
        $id = $this->fetchValue(
            'SELECT id FROM users WHERE LOWER(email) = LOWER(:email) AND role = :role',
            ['email' => $email, 'role' => $role]
        );
        return $id === null ? null : (int) $id;
    }

    // Tipos de veículo: ['bike' => 1, 'van' => 3, ...] (nome em minúsculas)
    public function vehicleTypes(): array
    {
        $types = [];
        foreach ($this->fetchAll('SELECT id, type_name FROM vehicle_types') as $t) {
            $types[strtolower($t['type_name'])] = (int) $t['id'];
        }
        return $types;
    }

    // ---------- Inserção ----------

    public function insertUser(array $u): int
    {
        return $this->insert(
            'INSERT INTO users (username, password_hash, email, name, phone, nif, employee_number, role, status, created_at)
             VALUES (:username, :hash, :email, :name, :phone, :nif, :employee, :role, :status, :now)',
            $u
        );
    }

    public function insertVehicle(array $v): int
    {
        return $this->insert(
            'INSERT INTO vehicles (courier_id, vehicle_type_id, license_plate, model, insurance_expiry_date,
                                   inspection_expiry_date, approval_status, reviewed_by, reviewed_at, created_at)
             VALUES (:courier, :type, :plate, :model, :insurance, :inspection, :status, :reviewer, :reviewed_at, :now)',
            $v
        );
    }

    public function insertOrder(array $o): int
    {
        return $this->insert(
            'INSERT INTO orders (client_id, origin_lat, origin_long, dest_lat, dest_long, distance_km,
                                 declared_weight_kg, declared_vol_m3, price_total, status, created_at)
             VALUES (:client, :olat, :olong, :dlat, :dlong, :km, :weight, :volume, :price, \'Pending\', :now)',
            $o
        );
    }
}

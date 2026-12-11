<?php
declare(strict_types=1);

namespace App\Service;

use App\Core\ApiException;
use App\Core\Validator;
use App\Repository\CsvRepository;

// ===== Admin: importação/exportação CSV (enunciado, secção 6) – Guilherme =====
// "Ability to seed initial data (users, vehicles, orders and staff) and export the
//  same information to .csv format."
//
// Exportar: uma linha por registo, com cabeçalho. Nunca sai o password_hash.
// Importar: valida TODAS as linhas primeiro. Se houver um erro, não grava nada e devolve
// a lista de erros por linha. Se estiver tudo certo, grava tudo numa transação.
// O separador pode ser vírgula ou ponto e vírgula (o Excel em português usa ';').
final class CsvService
{
    public const ENTITIES = ['users', 'staff', 'vehicles', 'orders'];

    // Colunas obrigatórias (e opcionais) de cada importação. Outras colunas (ex.: id) são ignoradas,
    // por isso um ficheiro exportado pode ser editado e voltar a ser importado.
    private const IMPORT_COLUMNS = [
        'users'    => ['required' => ['name', 'username', 'email', 'phone', 'nif', 'role', 'password'],
                       'optional' => ['employee_number', 'status']],
        'staff'    => ['required' => ['name', 'username', 'email', 'phone', 'nif', 'employee_number', 'password'],
                       'optional' => ['status']],
        'vehicles' => ['required' => ['courier_email', 'vehicle_type', 'license_plate', 'model',
                                      'insurance_expiry_date', 'inspection_expiry_date'],
                       'optional' => ['approval_status']],
        'orders'   => ['required' => ['client_email', 'origin_lat', 'origin_long', 'dest_lat', 'dest_long',
                                      'declared_weight_kg', 'declared_vol_m3'],
                       'optional' => []],
    ];

    // Mesmas regras do registo (AuthService do Gonçalo) e dos veículos (VehicleService do Miguel)
    private const USERNAME_RE = '/^[A-Za-z0-9._]{3,20}$/';
    private const PHONE_RE = '/^[29]\d{8}$/';
    private const PLATE_RE = '/^([A-Z]{2}-\d{2}-[A-Z]{2}|\d{2}-[A-Z]{2}-\d{2}|\d{2}-\d{2}-[A-Z]{2}|[A-Z]{2}-\d{2}-\d{2})$/';

    private const MAX_BYTES = 1048576;   // 1 MB
    private const MAX_ROWS = 2000;
    private const MAX_ERRORS = 50;

    private ?array $types = null;   // tipos de veículo (lidos uma vez por importação)

    public function __construct(
        private readonly CsvRepository $repo = new CsvRepository(),
        private readonly PricingService $pricing = new PricingService(),
        private readonly Clock $clock = new Clock()
    ) {
    }

    // =====================================================================
    //  Exportar
    // =====================================================================

    // Devolve ['filename' => ..., 'content' => texto CSV]
    public function export(string $entity): array
    {
        $entity = $this->checkEntity($entity);
        $rows = match ($entity) {
            'users'    => $this->repo->exportUsers(),
            'staff'    => $this->repo->exportStaff(),
            'vehicles' => $this->repo->exportVehicles(),
            'orders'   => $this->repo->exportOrders(),
        };

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");   // BOM: o Excel abre os acentos (ç, ã) corretamente
        $header = $rows === [] ? self::exportHeader($entity) : array_keys($rows[0]);
        fputcsv($out, $header, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'safeCell'], array_values($row)), ',', '"', '');
        }
        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);

        return ['filename' => $entity . '_' . $this->clock->today() . '.csv', 'content' => $content, 'rows' => count($rows)];
    }

    // Proteção contra "CSV injection": um texto começado por = + - @ seria executado pelo Excel
    // como fórmula. Mete-se um apóstrofo à frente. Números negativos (longitudes) ficam iguais.
    private static function safeCell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;
        if ($text !== '' && !is_numeric($text) && in_array($text[0], ['=', '+', '-', '@'], true)) {
            return "'" . $text;
        }
        return $text;
    }

    private static function exportHeader(string $entity): array
    {
        $c = self::IMPORT_COLUMNS[$entity];
        return array_values(array_diff(array_merge($c['required'], $c['optional']), ['password']));
    }

    // =====================================================================
    //  Importar
    // =====================================================================

    // $csv = conteúdo do ficheiro (texto). Devolve ['entity' => ..., 'imported' => n].
    public function import(array $admin, string $entity, string $csv): array
    {
        $entity = $this->checkEntity($entity);
        $rows = $this->parse($csv, $entity);   // [ [linha, ['coluna' => valor, ...]], ... ]

        $errors = [];
        $records = [];
        $seen = [];   // duplicados dentro do próprio ficheiro
        foreach ($rows as [$line, $row]) {
            $row['__line'] = (string) $line;   // para dizer em que linha está o original de um duplicado
            try {
                $records[] = match ($entity) {
                    'users'    => $this->userRecord($row, null, $seen),
                    'staff'    => $this->userRecord($row, 'staff', $seen),
                    'vehicles' => $this->vehicleRecord($row, $admin, $seen),
                    'orders'   => $this->orderRecord($row),
                };
            } catch (ApiException $e) {
                foreach ($e->fields as $field => $message) {
                    $errors[] = ['line' => $line, 'field' => $field, 'message' => $message];
                }
            }
            if (count($errors) >= self::MAX_ERRORS) {
                break;
            }
        }

        if ($errors !== []) {
            throw new ApiException('IMPORT_INVALID',
                'Nothing was imported: fix the lines below and try again.', 422, ['rows' => $errors]);
        }

        // Tudo válido: grava tudo de uma vez (ou nada, se algo falhar a meio).
        $this->repo->transaction(function () use ($entity, $records): void {
            foreach ($records as $r) {
                match ($entity) {
                    'users', 'staff' => $this->repo->insertUser($r),
                    'vehicles'       => $this->repo->insertVehicle($r),
                    'orders'         => $this->repo->insertOrder($r),
                };
            }
        });

        return ['entity' => $entity, 'imported' => count($records)];
    }

    // Lê o CSV: deteta o separador, valida o cabeçalho e devolve as linhas com o número da linha.
    private function parse(string $csv, string $entity): array
    {
        if (strlen($csv) > self::MAX_BYTES) {
            throw ApiException::validation(['file' => 'The file is too large (maximum 1 MB).']);
        }
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);   // tira o BOM do Excel
        if (trim($csv) === '') {
            throw ApiException::validation(['file' => 'The file is empty.']);
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            throw ApiException::validation(['file' => 'Save the file as CSV UTF-8.']);
        }

        $firstLine = strtok($csv, "\n");
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $in = fopen('php://temp', 'r+');
        fwrite($in, $csv);
        rewind($in);

        $header = fgetcsv($in, null, $delimiter, '"', '');
        $header = array_map(fn($h): string => strtolower(trim((string) $h)), $header ?: []);
        $missing = array_diff(self::IMPORT_COLUMNS[$entity]['required'], $header);
        if ($missing !== []) {
            fclose($in);
            throw ApiException::validation(['file' => 'Missing columns: ' . implode(', ', $missing) . '.']);
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($in, null, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') {
                continue;   // linha em branco
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($in);
                throw ApiException::validation(['file' => 'At most ' . self::MAX_ROWS . ' lines per file.']);
            }
            $row = [];
            foreach ($header as $i => $name) {
                $row[$name] = isset($cells[$i]) ? trim((string) $cells[$i]) : '';
            }
            $rows[] = [$line, $row];
        }
        fclose($in);

        if ($rows === []) {
            throw ApiException::validation(['file' => 'The file has no data lines.']);
        }
        return $rows;
    }

    // ----- Utilizadores (clientes e estafetas) e staff -----
    private function userRecord(array $row, ?string $forcedRole, array &$seen): array
    {
        $v = new Validator($row);
        $v->required('name')->minLength('name', 3, 'Write the full name.')->maxLength('name', 100);
        $v->required('username')->pattern('username', self::USERNAME_RE, 'Use 3 to 20 letters, numbers, dot or _.');
        $v->required('email')->email('email')->maxLength('email', 120);
        $v->required('phone')->pattern('phone', self::PHONE_RE, '9 digits, starting with 2 or 9.');
        $v->required('nif')->nif('nif');
        $v->required('password')
          ->minLength('password', 8, 'At least 8 characters.')
          ->pattern('password', '/^(?=.*[A-Za-z])(?=.*\d)/', 'Use letters and numbers.');

        $role = $forcedRole ?? strtolower($v->value('role'));
        if ($forcedRole === null) {
            $v->rule('role', in_array($role, ['client', 'courier'], true),
                'Use client or courier (staff go in the staff file; admins are never imported).');
        }
        $employee = strtoupper($v->value('employee_number'));
        if ($role === 'courier') {
            $v->rule('employee_number', preg_match('/^CRR-\d{4}$/', $employee) === 1, 'Couriers need an employee number CRR-0000.');
        } elseif ($role === 'staff') {
            $v->rule('employee_number', preg_match('/^STF-\d{4}$/', $employee) === 1, 'Staff need an employee number STF-0000.');
        } else {
            $v->rule('employee_number', $employee === '', 'Clients have no employee number.');
        }
        $status = strtolower($v->value('status')) ?: 'active';
        $v->rule('status', in_array($status, ['active', 'pending'], true), 'Use active or pending.');

        // Únicos: no ficheiro e na base de dados
        $this->unique($v, $seen, 'email', strtolower($v->value('email')), fn($x) => $this->repo->emailTaken($x));
        $this->unique($v, $seen, 'username', strtolower($v->value('username')), fn($x) => $this->repo->usernameTaken($x));
        $this->unique($v, $seen, 'nif', $v->value('nif'), fn($x) => $this->repo->nifTaken($x));
        if ($employee !== '') {
            $this->unique($v, $seen, 'employee_number', $employee, fn($x) => $this->repo->employeeTaken($x));
        }
        $v->check();

        return [
            'username' => $v->value('username'),
            'hash'     => password_hash($v->raw('password'), PASSWORD_DEFAULT),   // nunca a password em claro
            'email'    => strtolower($v->value('email')),
            'name'     => $v->value('name'),
            'phone'    => $v->value('phone'),
            'nif'      => $v->value('nif'),
            'employee' => $employee === '' ? null : $employee,
            'role'     => $role,
            'status'   => $status,
            'now'      => $this->clock->nowString(),
        ];
    }

    // ----- Veículos -----
    private function vehicleRecord(array $row, array $admin, array &$seen): array
    {
        $types = $this->types ??= $this->repo->vehicleTypes();

        $v = new Validator($row);
        $v->required('courier_email')->email('courier_email');
        $courierId = $v->hasError('courier_email') ? null : $this->repo->userIdByEmail($v->value('courier_email'), 'courier');
        if (!$v->hasError('courier_email')) {
            $v->rule('courier_email', $courierId !== null, 'No courier with this email.');
        }
        $typeName = strtolower($v->value('vehicle_type'));
        $v->required('vehicle_type')->rule('vehicle_type', isset($types[$typeName]),
            'Unknown vehicle type (use ' . implode(', ', array_map('ucfirst', array_keys($types))) . ').');
        $plate = strtoupper($v->value('license_plate'));
        $v->required('license_plate')->rule('license_plate', preg_match(self::PLATE_RE, $plate) === 1,
            'Use the format AA-00-AA, 00-AA-00, 00-00-AA or AA-00-00.');
        $v->required('model')->maxLength('model', 60);
        foreach (['insurance_expiry_date', 'inspection_expiry_date'] as $field) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $v->value($field));
            $v->required($field)->rule($field, $date !== false && $date->format('Y-m-d') === $v->value($field),
                'Use a valid date YYYY-MM-DD.');
        }
        $status = strtolower($v->value('approval_status')) ?: 'pending';
        $v->rule('approval_status', in_array($status, ['pending', 'approved'], true), 'Use pending or approved.');
        if (!$v->hasError('license_plate')) {
            $this->unique($v, $seen, 'license_plate', $plate, fn($x) => $this->repo->plateTaken($x));
        }
        $v->check();

        $now = $this->clock->nowString();
        return [
            'courier'     => $courierId,
            'type'        => $types[$typeName],
            'plate'       => $plate,
            'model'       => $v->value('model'),
            'insurance'   => $v->value('insurance_expiry_date'),
            'inspection'  => $v->value('inspection_expiry_date'),
            'status'      => $status,
            // Um veículo importado já aprovado fica registado como revisto pelo admin que importou.
            'reviewer'    => $status === 'approved' ? (int) $admin['id'] : null,
            'reviewed_at' => $status === 'approved' ? $now : null,
            'now'         => $now,
        ];
    }

    // ----- Encomendas (entram como 'Pending', por pagar) -----
    private function orderRecord(array $row): array
    {
        $v = new Validator($row);
        $v->required('client_email')->email('client_email');
        $clientId = $v->hasError('client_email') ? null : $this->repo->userIdByEmail($v->value('client_email'), 'client');
        if (!$v->hasError('client_email')) {
            $v->rule('client_email', $clientId !== null, 'No client with this email.');
        }
        $limits = ['origin_lat' => 90, 'dest_lat' => 90, 'origin_long' => 180, 'dest_long' => 180];
        foreach ($limits as $field => $max) {
            $v->required($field)->rule($field, is_numeric($v->value($field)) && abs((float) $v->value($field)) <= $max,
                'Use a number between -' . $max . ' and ' . $max . '.');
        }
        $v->required('declared_weight_kg')->rule('declared_weight_kg',
            is_numeric($v->value('declared_weight_kg')) && (float) $v->value('declared_weight_kg') > 0
            && (float) $v->value('declared_weight_kg') <= 1000, 'Use a weight between 0 and 1000 kg.');
        $v->required('declared_vol_m3')->rule('declared_vol_m3',
            is_numeric($v->value('declared_vol_m3')) && (float) $v->value('declared_vol_m3') > 0
            && (float) $v->value('declared_vol_m3') <= 50, 'Use a volume between 0 and 50 m3.');
        $v->check();

        $n = fn(string $f): float => (float) $v->value($f);
        // Distância em linha reta (o OSRM seria um pedido à internet por linha) e preço
        // calculado com a fórmula do PricingService do João e as tarifas ativas.
        $km = PricingService::straightLineKm($n('origin_lat'), $n('origin_long'), $n('dest_lat'), $n('dest_long'));
        $price = $this->pricing->price($km, $n('declared_weight_kg'), $n('declared_vol_m3'));

        return [
            'client' => $clientId,
            'olat'   => round($n('origin_lat'), 6),
            'olong'  => round($n('origin_long'), 6),
            'dlat'   => round($n('dest_lat'), 6),
            'dlong'  => round($n('dest_long'), 6),
            'km'     => $price['distance_km'],
            'weight' => $price['weight_kg'],
            'volume' => $price['volume_m3'],
            'price'  => $price['total'],
            'now'    => $this->clock->nowString(),
        ];
    }

    // Valor que tem de ser único: não pode repetir no ficheiro nem existir já na BD.
    private function unique(Validator $v, array &$seen, string $field, string $value, callable $existsInDb): void
    {
        if ($value === '' || $v->hasError($field)) {
            return;
        }
        if (isset($seen[$field][$value])) {
            $v->rule($field, false, 'Repeated in this file (line ' . $seen[$field][$value] . ').');
            return;
        }
        $v->rule($field, !$existsInDb($value), 'Already exists in the system.');
        $seen[$field][$value] = $v->value('__line') ?: 'above';
    }

    private function checkEntity(string $entity): string
    {
        if (!in_array($entity, self::ENTITIES, true)) {
            throw ApiException::notFound('Unknown data type. Use ' . implode(', ', self::ENTITIES) . '.', 'UNKNOWN_ENTITY');
        }
        return $entity;
    }
}

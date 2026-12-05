<?php
declare(strict_types=1);

// Pengaturan aplikasi yang dikelola dari menu (tabel app_settings), mis. Integrasi email.
// Nilai rahasia disimpan terenkripsi (sodium secretbox). Kuncinya:
//   - APP_KEY di .env bila diisi (teks acak bebas; pakai nilai yang sama di semua server yang
//     berbagi database / disinkronkan dengan bin/db-sync.php), atau
//   - storage/app.key, dibuat otomatis saat pertama dibutuhkan.
// Sebelum migrasi tabel app_settings dijalankan, fungsi baca mengembalikan kosong sehingga
// aplikasi tetap memakai nilai .env.

const MAIL_SETTING_FIELDS = ['host', 'port', 'secure', 'user', 'pass', 'from', 'from_name'];

function settings_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $secret = env_value('APP_KEY');
    if ($secret === null) {
        $file = dirname(__DIR__) . '/storage/app.key';
        if (!is_file($file)) {
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0775, true);
            }
            $handle = @fopen($file, 'x');
            if ($handle !== false) {
                fwrite($handle, bin2hex(random_bytes(32)));
                fclose($handle);
                @chmod($file, 0600);
            }
        }
        $secret = trim((string) @file_get_contents($file));
        if ($secret === '') {
            throw new RuntimeException('Kunci enkripsi tidak tersedia: isi APP_KEY di .env atau pastikan storage/ dapat ditulis.');
        }
    }

    return $key = sodium_crypto_generichash($secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function settings_encrypt(string $plain): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, settings_key()));
}

// null bila tidak bisa dibuka (mis. kunci berbeda dengan saat disimpan).
function settings_decrypt(string $stored): ?string
{
    if (!str_starts_with($stored, 'v1:')) {
        return null;
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return null;
    }
    $plain = sodium_crypto_secretbox_open(
        substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        settings_key()
    );

    return $plain === false ? null : $plain;
}

function settings_table_missing(PDOException $error): bool
{
    return (int) ($error->errorInfo[1] ?? 0) === 1146;
}

// Semua pengaturan berawalan $prefix: [kunci tanpa prefix => ['value', 'secret', 'updated_by', 'updated_at']].
function settings_group(string $prefix): array
{
    try {
        $statement = db()->prepare(
            "SELECT setting_key, setting_value, is_secret, updated_by, updated_at FROM app_settings
             WHERE setting_key LIKE ? ESCAPE '!'"
        );
        $statement->execute([sql_like_escape($prefix) . '%']);
    } catch (PDOException $error) {
        if (settings_table_missing($error)) {
            return [];
        }
        throw $error;
    }
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        $rows[substr((string) $row['setting_key'], strlen($prefix))] = [
            'value' => (string) $row['setting_value'],
            'secret' => (int) $row['is_secret'] === 1,
            'updated_by' => $row['updated_by'] === null ? null : (int) $row['updated_by'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    return $rows;
}

// Konfigurasi SMTP dari .env (cara lama), dalam bentuk yang sama dengan pengaturan database.
function mail_env_settings(): array
{
    $secure = strtolower(env_value('SMTP_SECURE', 'starttls') ?? 'starttls');
    $secure = in_array($secure, ['starttls', 'ssl', 'none'], true) ? $secure : 'starttls';

    return [
        'host' => env_value('SMTP_HOST', '') ?? '',
        'port' => (int) env_value('SMTP_PORT', $secure === 'ssl' ? '465' : '587'),
        'secure' => $secure,
        'user' => env_value('SMTP_USER', '') ?? '',
        'pass' => str_replace(' ', '', env_value('SMTP_PASS', '') ?? ''),
        'from' => env_value('APP_MAIL_FROM') ?? (env_value('SMTP_USER', '') ?? ''),
        'from_name' => env_value('APP_MAIL_FROM_NAME', 'Early Warning System') ?? 'Early Warning System',
    ];
}

// Pengaturan email yang berlaku. 'source': database | env | none.
// 'pass_unreadable': password tersimpan tidak bisa didekripsi (kunci berbeda).
function mail_settings(): array
{
    $rows = settings_group('mail.');
    if (($rows['host']['value'] ?? '') !== '') {
        $passStored = $rows['pass']['value'] ?? '';
        $pass = $passStored === '' ? '' : settings_decrypt($passStored);
        $settings = [
            'host' => $rows['host']['value'],
            'port' => (int) ($rows['port']['value'] ?? 587),
            'secure' => $rows['secure']['value'] ?? 'starttls',
            'user' => $rows['user']['value'] ?? '',
            'pass' => $pass ?? '',
            'from' => $rows['from']['value'] ?? '',
            'from_name' => ($rows['from_name']['value'] ?? '') !== '' ? $rows['from_name']['value'] : 'Early Warning System',
        ];
        $updated = array_reduce($rows, static fn(?array $c, array $r): ?array => $c === null || $r['updated_at'] > $c['updated_at'] ? $r : $c);

        return $settings + [
            'source' => 'database',
            'pass_set' => $passStored !== '',
            'pass_unreadable' => $passStored !== '' && $pass === null,
            'updated_at' => $updated['updated_at'] ?? null,
            'updated_by' => $updated['updated_by'] ?? null,
        ];
    }
    $env = mail_env_settings();

    return $env + [
        'source' => $env['host'] !== '' ? 'env' : 'none',
        'pass_set' => $env['pass'] !== '',
        'pass_unreadable' => false,
        'updated_at' => null,
        'updated_by' => null,
    ];
}

function mail_secure_options(): array
{
    return ['starttls' => 'STARTTLS (port 587)', 'ssl' => 'SSL/TLS (port 465)', 'none' => 'Tanpa enkripsi (tidak disarankan)'];
}

// Validasi masukan form; $keepPassword: password kosong berarti memakai yang tersimpan.
function mail_settings_validate(array $input, string $currentPass): array
{
    $host = strtolower(trim((string) ($input['host'] ?? '')));
    $port = (int) filter_var($input['port'] ?? '', FILTER_VALIDATE_INT);
    $secure = (string) ($input['secure'] ?? '');
    $user = trim((string) ($input['user'] ?? ''));
    $pass = str_replace(' ', '', (string) ($input['pass'] ?? ''));
    $from = strtolower(trim((string) ($input['from'] ?? '')));
    $fromName = trim((string) ($input['from_name'] ?? ''));

    if (preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
        throw new InvalidArgumentException('Host SMTP tidak valid (contoh: smtp.gmail.com).');
    }
    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Port SMTP harus angka 1–65535.');
    }
    if (!isset(mail_secure_options()[$secure])) {
        throw new InvalidArgumentException('Pilih jenis enkripsi yang tersedia.');
    }
    if (mb_strlen($user) > 255 || preg_match('/[\r\n]/', $user) === 1) {
        throw new InvalidArgumentException('Username SMTP tidak valid.');
    }
    if (strlen($pass) > 500 || preg_match('/[\r\n]/', $pass) === 1) {
        throw new InvalidArgumentException('Password SMTP tidak valid.');
    }
    if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Alamat pengirim harus email yang valid.');
    }
    if ($fromName === '' || mb_strlen($fromName) > 100 || preg_match('/[\r\n]/', $fromName) === 1) {
        throw new InvalidArgumentException('Nama pengirim wajib diisi (maks. 100 karakter).');
    }

    return [
        'host' => $host, 'port' => $port, 'secure' => $secure, 'user' => $user,
        'pass' => $pass !== '' ? $pass : $currentPass, 'from' => $from, 'from_name' => $fromName,
    ];
}

// Simpan pengaturan email ke database dan catat di audit (tanpa nilai password).
function save_mail_settings(array $settings, int $actorId, string $action = 'mail_updated'): void
{
    $before = mail_settings();
    $db = db();
    $now = time();
    $db->beginTransaction();
    try {
        $upsert = $db->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, is_secret, updated_by, updated_at)
             VALUES (:k, :v, :s, :by, :now)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = VALUES(is_secret),
                 updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
        );
        foreach (MAIL_SETTING_FIELDS as $field) {
            $secret = $field === 'pass';
            $value = (string) $settings[$field];
            $upsert->execute([
                'k' => 'mail.' . $field,
                'v' => $secret && $value !== '' ? settings_encrypt($value) : $value,
                's' => $secret ? 1 : 0,
                'by' => $actorId,
                'now' => $now,
            ]);
        }
        $changed = [];
        foreach (MAIL_SETTING_FIELDS as $field) {
            if ((string) $before[$field] !== (string) $settings[$field] || ($field === 'pass' && $before['pass_unreadable'])) {
                $changed[] = $field;
            }
        }
        $details = ['source_before' => $before['source'], 'changed' => $changed];
        foreach (['host', 'port', 'secure', 'user', 'from', 'from_name'] as $field) {
            $details['after'][$field] = $settings[$field];
        }
        $db->prepare(
            'INSERT INTO access_audit_log (actor_id, action, details, reason, created_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$actorId, 'settings.' . $action, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '', $now]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

// Hapus pengaturan email dari database: aplikasi kembali memakai .env.
function clear_mail_settings(int $actorId): void
{
    $db = db();
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM app_settings WHERE setting_key LIKE 'mail.%'");
        $db->prepare('INSERT INTO access_audit_log (actor_id, action, details, reason, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$actorId, 'settings.mail_cleared', '{}', '', time()]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function record_settings_event(int $actorId, string $action, array $details, string $reason = ''): void
{
    db()->prepare('INSERT INTO access_audit_log (actor_id, action, details, reason, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$actorId, 'settings.' . $action, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $reason, time()]);
}

// Simpan satu pengaturan (bukan rahasia); $actorId null untuk proses sistem (cron).
function settings_put(string $key, string $value, ?int $actorId): void
{
    db()->prepare(
        'INSERT INTO app_settings (setting_key, setting_value, is_secret, updated_by, updated_at)
         VALUES (:k, :v, 0, :by, :now)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
    )->execute(['k' => $key, 'v' => $value, 'by' => $actorId, 'now' => time()]);
}

// Simpan satu nilai rahasia (terenkripsi); string kosong menyimpan kosong.
function settings_put_secret(string $key, string $plain, ?int $actorId): void
{
    db()->prepare(
        'INSERT INTO app_settings (setting_key, setting_value, is_secret, updated_by, updated_at)
         VALUES (:k, :v, 1, :by, :now)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_secret = 1, updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
    )->execute(['k' => $key, 'v' => $plain === '' ? '' : settings_encrypt($plain), 'by' => $actorId, 'now' => time()]);
}

function settings_value(string $key): ?string
{
    try {
        $statement = db()->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
    } catch (PDOException $error) {
        if (settings_table_missing($error)) {
            return null;
        }
        throw $error;
    }

    return $value === false ? null : (string) $value;
}

<?php
declare(strict_types=1);

// Web Push untuk aplikasi mobile (PWA/APK): pemberitahuan tetap masuk walau aplikasi tertutup.
// Tanpa pustaka luar: VAPID (RFC 8292, JWT ES256) dan enkripsi isi aes128gcm (RFC 8291) memakai openssl.
// Kunci VAPID dibuat otomatis sekali dan disimpan di app_settings ('push.vapid').
// Langganan per perangkat di tabel push_subscriptions (migrasi 20261206_02).
// Penerima: setiap pengguna berlangganan yang boleh melihat stasiun itu (penugasan EWS / titik EWS).

require_once __DIR__ . '/settings.php';

const PUSH_MAX_FAILURES = 5;

function push_b64u(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function push_b64u_decode(string $text): string
{
    $decoded = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

    return $decoded === false ? '' : $decoded;
}

// Titik publik P-256 tak terkompresi (65 byte) dari kunci openssl.
function push_raw_public_key(OpenSSLAsymmetricKey $key): string
{
    $details = openssl_pkey_get_details($key);

    return "\x04" . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

// Kunci publik openssl dari titik P-256 mentah (SubjectPublicKeyInfo DER).
function push_public_key_from_raw(string $raw): OpenSSLAsymmetricKey
{
    if (strlen($raw) !== 65 || $raw[0] !== "\x04") {
        throw new InvalidArgumentException('Kunci publik langganan tidak valid.');
    }
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $key = openssl_pkey_get_public($pem);
    if ($key === false) {
        throw new InvalidArgumentException('Kunci publik langganan tidak valid.');
    }

    return $key;
}

function push_new_ec_key(): OpenSSLAsymmetricKey
{
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if ($key === false) {
        throw new RuntimeException('Tidak dapat membuat kunci EC (openssl).');
    }

    return $key;
}

// Pasangan kunci VAPID server: dibuat sekali lalu disimpan.
function push_vapid(): array
{
    static $vapid = null;
    if ($vapid !== null) {
        return $vapid;
    }
    $stored = json_decode((string) settings_value('push.vapid'), true);
    if (!is_array($stored) || !isset($stored['public'], $stored['private'])) {
        $key = push_new_ec_key();
        openssl_pkey_export($key, $privatePem);
        $stored = ['public' => push_b64u(push_raw_public_key($key)), 'private' => $privatePem, 'created_at' => time()];
        settings_put('push.vapid', json_encode($stored, JSON_UNESCAPED_SLASHES), null);
    }

    return $vapid = $stored;
}

// Tanda tangan ES256 berformat DER → r||s (64 byte) untuk JWT.
function push_der_to_jose(string $der): string
{
    $offset = 2 + ((ord($der[1]) & 0x80) !== 0 ? ord($der[1]) & 0x7f : 0);
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        $length = ord($der[$offset + 1]);
        $parts[] = str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
        $offset += 2 + $length;
    }

    return $parts[0] . $parts[1];
}

function push_vapid_subject(): string
{
    foreach (['APP_CONTACT_EMAIL', 'APP_MAIL_FROM'] as $name) {
        $email = trim((string) (env_value($name) ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return 'mailto:' . $email;
        }
    }
    $base = trim((string) (env_value('APP_BASE_URL') ?? ''));

    return str_starts_with($base, 'https://') ? rtrim($base, '/') : 'mailto:admin@localhost';
}

function push_vapid_authorization(string $endpoint): string
{
    $vapid = push_vapid();
    $parts = parse_url($endpoint);
    $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $header = push_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = push_b64u(json_encode(['aud' => $audience, 'exp' => time() + 12 * 3600, 'sub' => push_vapid_subject()], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($header . '.' . $claims, $signature, $vapid['private'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Tanda tangan VAPID gagal.');
    }

    return 'vapid t=' . $header . '.' . $claims . '.' . push_b64u(push_der_to_jose($signature)) . ', k=' . $vapid['public'];
}

// Enkripsi isi pesan untuk satu langganan (Content-Encoding: aes128gcm, satu rekaman).
// $local dan $salt hanya diisi untuk uji vektor RFC 8291; normalnya acak setiap pesan.
function push_encrypt(string $payload, string $uaPublic, string $authSecret, ?OpenSSLAsymmetricKey $local = null, ?string $salt = null): string
{
    $local ??= push_new_ec_key();
    $localPublic = push_raw_public_key($local);
    $shared = openssl_pkey_derive(push_public_key_from_raw($uaPublic), $local, 32);
    if ($shared === false) {
        throw new RuntimeException('ECDH gagal.');
    }
    $prkKey = hash_hmac('sha256', $shared, $authSecret, true);
    $ikm = hash_hmac('sha256', "WebPush: info\0" . $uaPublic . $localPublic . "\x01", $prkKey, true);
    $salt ??= random_bytes(16);
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
    $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Enkripsi pesan push gagal.');
    }

    return $salt . pack('N', 4096) . chr(65) . $localPublic . $cipher . $tag;
}

// Kirim satu pesan; kembalikan [kode HTTP, pesan galat].
function push_send(array $subscription, array $message, int $ttl = 86400, string $urgency = 'high'): array
{
    $endpoint = (string) $subscription['endpoint'];
    $body = push_encrypt(
        json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        push_b64u_decode((string) $subscription['p256dh']),
        push_b64u_decode((string) $subscription['auth_secret'])
    );
    $curl = curl_init($endpoint);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: ' . $ttl,
            'Urgency: ' . $urgency,
            'Authorization: ' . push_vapid_authorization($endpoint),
        ],
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = $response === false ? curl_error($curl) : ($status >= 300 ? mb_substr(trim((string) $response), 0, 200) : '');
    curl_close($curl);

    return [$status, $error];
}

// ---------------------------------------------------------------- langganan

function push_subscribe(int $userId, array $data, string $userAgent): void
{
    $endpoint = (string) ($data['endpoint'] ?? '');
    $p256dh = (string) ($data['keys']['p256dh'] ?? '');
    $auth = (string) ($data['keys']['auth'] ?? '');
    if (!str_starts_with($endpoint, 'https://') || strlen($endpoint) > 2000 || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException('Endpoint push tidak valid.');
    }
    if (strlen(push_b64u_decode($p256dh)) !== 65 || strlen(push_b64u_decode($auth)) !== 16) {
        throw new InvalidArgumentException('Kunci langganan push tidak valid.');
    }
    push_public_key_from_raw(push_b64u_decode($p256dh));
    // Satu endpoint = satu perangkat; bila perangkat dipakai akun lain, langganan pindah ke akun itu.
    db()->prepare(
        'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth_secret, user_agent, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth_secret = VALUES(auth_secret),
             user_agent = VALUES(user_agent), failures = 0, last_error = \'\''
    )->execute([$userId, $endpoint, hash('sha256', $endpoint), $p256dh, $auth, mb_substr($userAgent, 0, 255), time()]);
}

function push_unsubscribe(int $userId, string $endpoint): void
{
    db()->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?')->execute([$userId, hash('sha256', $endpoint)]);
}

function push_is_subscribed(int $userId, string $endpoint): bool
{
    $statement = db()->prepare('SELECT 1 FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?');
    $statement->execute([$userId, hash('sha256', $endpoint)]);

    return $statement->fetchColumn() !== false;
}

// Ada langganan sama sekali? (false juga bila tabel belum dimigrasikan)
function push_has_subscriptions(): bool
{
    try {
        return db()->query('SELECT 1 FROM push_subscriptions LIMIT 1')->fetchColumn() !== false;
    } catch (PDOException) {
        return false;
    }
}

function push_subscription_count(): int
{
    try {
        return (int) db()->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn();
    } catch (PDOException) {
        return 0;
    }
}

// Kirim ke daftar langganan; langganan kedaluwarsa (404/410) atau gagal terus dihapus.
function push_deliver(array $subscriptions, array $message): array
{
    $result = ['sent' => 0, 'failed' => 0, 'removed' => 0];
    $ok = db()->prepare("UPDATE push_subscriptions SET last_sent_at = ?, failures = 0, last_error = '' WHERE id = ?");
    $fail = db()->prepare('UPDATE push_subscriptions SET failures = failures + 1, last_error = ? WHERE id = ?');
    $remove = db()->prepare('DELETE FROM push_subscriptions WHERE id = ?');
    foreach ($subscriptions as $subscription) {
        try {
            [$status, $error] = push_send($subscription, $message);
        } catch (Throwable $exception) {
            [$status, $error] = [0, $exception->getMessage()];
        }
        if ($status >= 200 && $status < 300) {
            $ok->execute([time(), $subscription['id']]);
            $result['sent']++;
        } elseif (in_array($status, [404, 410], true) || (int) $subscription['failures'] + 1 >= PUSH_MAX_FAILURES) {
            $remove->execute([$subscription['id']]);
            $result['removed']++;
        } else {
            $fail->execute([mb_substr('HTTP ' . $status . ' ' . $error, 0, 250), $subscription['id']]);
            $result['failed']++;
        }
    }

    return $result;
}

function push_send_to_user(int $userId, array $message): array
{
    $statement = db()->prepare('SELECT * FROM push_subscriptions WHERE user_id = ?');
    $statement->execute([$userId]);

    return push_deliver($statement->fetchAll(), $message);
}

// Modul akses stasiun (dipakai juga dari cron, yang tidak memuat semuanya).
function push_require_access_modules(): void
{
    foreach (['auth', 'locations', 'sensors', 'thresholds', 'evaluator', 'weather', 'river', 'tide', 'tornado', 'ews_access', 'field_access', 'mobile', 'forecast'] as $file) {
        require_once __DIR__ . '/' . $file . '.php';
    }
}

// Kirim ke semua pengguna berlangganan yang boleh melihat stasiun ($type: weather|river|tide|tornado).
// $filter (opsional) menyaring penerima lebih lanjut, mis. hanya petugas penanganan.
function push_notify_station(string $type, string $stationCode, array $message, ?callable $filter = null): array
{
    $result = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'users' => 0];
    if (!push_has_subscriptions()) {
        return $result;
    }
    push_require_access_modules();
    static $access = [];
    $subscriptions = db()->query(
        "SELECT s.*, u.name, u.email, u.role, u.status FROM push_subscriptions s JOIN users u ON u.id = s.user_id WHERE u.status = 'active'"
    )->fetchAll();
    $targets = [];
    foreach ($subscriptions as $subscription) {
        $userId = (int) $subscription['user_id'];
        $key = $userId . ':' . $type . ':' . $stationCode;
        $user = ['id' => $userId, 'name' => $subscription['name'], 'email' => $subscription['email'], 'role' => $subscription['role'], 'status' => $subscription['status']];
        if ($filter !== null && !$filter($user)) {
            continue;
        }
        if (!array_key_exists($key, $access)) {
            try {
                $access[$key] = mobile_user_allowed($user) && forecast_station_for($user, $type, $stationCode) !== null;
            } catch (Throwable $error) {
                error_log('[PUSH] akses ' . $key . ': ' . $error->getMessage());
                $access[$key] = false;
            }
        }
        if ($access[$key]) {
            $targets[] = $subscription;
        }
    }
    $result['users'] = count(array_unique(array_column($targets, 'user_id')));

    return push_deliver($targets, $message) + $result;
}

// Isi pesan push standar.
function push_message(string $title, string $body, string $url, string $tag, string $level = 'normal'): array
{
    return ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag, 'level' => $level, 'at' => time()];
}

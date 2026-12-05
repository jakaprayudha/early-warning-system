<?php
declare(strict_types=1);

// Sesi login per perangkat: siapa masuk dari perangkat apa (browser, sistem operasi, jenis &
// model perangkat), dari IP mana, dan perkiraan lokasinya (kota/provinsi/negara/ISP dari IP;
// opsional koordinat GPS bila pengguna mengizinkan di halaman login).
//
//   - Setiap login membuat satu baris login_sessions (kunci: hash ID sesi PHP).
//   - signed_in_user() memeriksa baris itu tiap permintaan: sesi yang dikeluarkan dari halaman
//     Keamanan akun / Sesi & perangkat langsung berakhir pada permintaan berikutnya.
//   - Login dari perangkat yang belum pernah dipakai akun itu memicu email pemberitahuan
//     (bila SMTP sudah diatur), dikirim setelah respons selesai agar login tidak melambat.
// Lokasi IP diambil dari layanan publik (ipwho.is, cadangan ip-api.com), di-cache 30 hari di
// ip_geo_cache; IP lokal/privat tidak dicari. Matikan dengan IP_GEO_LOOKUP=off di .env.

const LOGIN_TOUCH_SECONDS = 60;
const IP_GEO_TTL = 2592000;

// ---------------------------------------------------------------- perangkat & IP

function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (env_value('TRUST_PROXY_HEADERS') === '1') {
        $forwarded = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if (filter_var(trim($forwarded), FILTER_VALIDATE_IP) !== false) {
            $ip = trim($forwarded);
        }
    }

    return mb_substr($ip, 0, 45);
}

// Client Hints (dikirim browser Chromium lewat HTTPS setelah header Accept-CH) melengkapi
// user agent yang sudah "dibekukan": model HP Android, Windows 11, versi macOS/Android.
function ua_client_hints(): array
{
    $clean = static fn(string $key): string => trim((string) ($_SERVER[$key] ?? ''), " \"");

    return [
        'model' => $clean('HTTP_SEC_CH_UA_MODEL'),
        'platform' => $clean('HTTP_SEC_CH_UA_PLATFORM'),
        'platform_version' => $clean('HTTP_SEC_CH_UA_PLATFORM_VERSION'),
        'brands' => (string) ($_SERVER['HTTP_SEC_CH_UA_FULL_VERSION_LIST'] ?? $_SERVER['HTTP_SEC_CH_UA'] ?? ''),
        'mobile' => (string) ($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? ''),
    ];
}

function ua_parse(string $ua, array $hints = []): array
{
    $major = static fn(string $pattern): string => preg_match($pattern, $ua, $m) === 1 ? (string) (int) $m[1] : '';
    $result = ['browser' => 'Tidak dikenal', 'os' => 'Tidak dikenal', 'device_type' => 'desktop', 'device_name' => ''];
    if ($ua === '') {
        return $result;
    }
    if (preg_match('/bot|crawl|spider|slurp|curl\/|wget|python|okhttp|go-http|postman|insomnia|httpclient|java\//i', $ua) === 1) {
        preg_match('/^([\w.\- ]+?)(?:\/|$)/', $ua, $m);

        return ['browser' => mb_substr($m[1] ?? 'Bot', 0, 40), 'os' => '—', 'device_type' => 'bot', 'device_name' => 'Skrip / bot'];
    }

    $browsers = [
        ['/EdgA?\/(\d+)/', 'Edge'], ['/OPR\/(\d+)|Opera\/(\d+)/', 'Opera'], ['/SamsungBrowser\/(\d+)/', 'Samsung Internet'],
        ['/UCBrowser\/(\d+)/', 'UC Browser'], ['/MiuiBrowser\/(\d+)/', 'Mi Browser'], ['/YaBrowser\/(\d+)/', 'Yandex'],
        ['/FBAV\/(\d+)|FBAN/', 'Facebook (dalam aplikasi)'], ['/Instagram (\d+)/', 'Instagram (dalam aplikasi)'],
        ['/WhatsApp\/(\d+)/', 'WhatsApp (dalam aplikasi)'], ['/ Line\/(\d+)/', 'LINE (dalam aplikasi)'],
        ['/Firefox\/(\d+)|FxiOS\/(\d+)/', 'Firefox'], ['/CriOS\/(\d+)/', 'Chrome'],
    ];
    foreach ($browsers as [$pattern, $name]) {
        if (preg_match($pattern, $ua, $m) === 1) {
            $version = '';
            foreach (array_slice($m, 1) as $part) {
                if ($part !== '') {
                    $version = (string) (int) $part;
                    break;
                }
            }
            $result['browser'] = trim($name . ' ' . $version);
            break;
        }
    }
    if ($result['browser'] === 'Tidak dikenal') {
        if (preg_match('/Chrome\/(\d+)/', $ua, $m) === 1) {
            $result['browser'] = (str_contains($ua, '; wv)') ? 'Android WebView ' : 'Chrome ') . (int) $m[1];
        } elseif (preg_match('/Version\/(\d+)[\d.]* (?:Mobile\/\S+ )?Safari/', $ua, $m) === 1) {
            $result['browser'] = 'Safari ' . (int) $m[1];
        } elseif (str_contains($ua, 'Safari')) {
            $result['browser'] = 'Safari';
        }
    }
    // Merek dari Client Hints (mis. Brave, Opera) lebih tepat daripada "Chrome".
    if (($hints['brands'] ?? '') !== '' && str_starts_with($result['browser'], 'Chrome')) {
        preg_match_all('/"([^"]+)";v="(\d+)/', $hints['brands'], $brands, PREG_SET_ORDER);
        foreach ($brands as [, $brand, $version]) {
            if (!preg_match('/Not.?A.?Brand|Chromium|Google Chrome/i', $brand)) {
                $result['browser'] = $brand . ' ' . (int) $version;
                break;
            }
        }
    }

    $platformMajor = (int) ($hints['platform_version'] ?? '');
    if (preg_match('/Windows NT ([\d.]+)/', $ua, $m) === 1) {
        $result['os'] = match ($m[1]) {
            '10.0' => ($hints['platform_version'] ?? '') !== '' ? ($platformMajor >= 13 ? 'Windows 11' : 'Windows 10') : 'Windows 10/11',
            '6.3' => 'Windows 8.1', '6.2' => 'Windows 8', '6.1' => 'Windows 7',
            default => 'Windows',
        };
    } elseif (preg_match('/iPad.*OS (\d+)[_.](\d+)/', $ua, $m) === 1) {
        $result['os'] = 'iPadOS ' . $m[1] . '.' . $m[2];
    } elseif (preg_match('/iPhone OS (\d+)[_.](\d+)/', $ua, $m) === 1) {
        $result['os'] = 'iOS ' . $m[1] . '.' . $m[2];
    } elseif (str_contains($ua, 'HarmonyOS')) {
        $result['os'] = 'HarmonyOS';
    } elseif (preg_match('/Android (\d+(?:\.\d+)?)/', $ua, $m) === 1) {
        // UA Chrome yang dikurangi selalu "Android 10; K": versi sebenarnya hanya dari Client Hints.
        $frozen = str_contains($ua, 'Android 10; K)');
        $result['os'] = 'Android' . (($hints['platform_version'] ?? '') !== '' && $platformMajor > 0 ? ' ' . $platformMajor : ($frozen ? '' : ' ' . $m[1]));
    } elseif (str_contains($ua, 'Android')) {
        $result['os'] = 'Android';
    } elseif (str_contains($ua, 'CrOS')) {
        $result['os'] = 'ChromeOS';
    } elseif (preg_match('/Mac OS X (\d+)[_.](\d+)/', $ua, $m) === 1) {
        $result['os'] = 'macOS' . ($platformMajor >= 11 ? ' ' . $platformMajor : ((int) $m[1] === 10 && (int) $m[2] < 15 ? ' 10.' . $m[2] : ''));
    } elseif (str_contains($ua, 'Linux')) {
        $result['os'] = str_contains($ua, 'Ubuntu') ? 'Ubuntu' : 'Linux';
    }

    if (preg_match('/iPad|Tablet|PlayBook|Kindle|Silk/i', $ua) === 1 || (str_contains($ua, 'Android') && !str_contains($ua, 'Mobile'))) {
        $result['device_type'] = 'tablet';
    } elseif (preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua) === 1 || ($hints['mobile'] ?? '') === '?1') {
        $result['device_type'] = 'mobile';
    }

    $model = $hints['model'] ?? '';
    if ($model === '' && preg_match('/Android [\d.]+; (?:[a-z]{2}[-_][a-z]{2}; )?([^;)]+?)(?: Build\/[^;)]*)?(?:;|\))/i', $ua, $m) === 1) {
        $model = trim($m[1]);
    }
    if (in_array(strtolower($model), ['k', 'wv', 'mobile', 'tablet', 'linux', 'u'], true)) {
        $model = '';
    }
    $result['device_name'] = match (true) {
        $model !== '' => mb_substr($model, 0, 120),
        str_contains($ua, 'iPhone') => 'iPhone',
        str_contains($ua, 'iPad') => 'iPad',
        str_contains($ua, 'Macintosh') => 'Mac',
        str_contains($ua, 'Windows') => 'PC Windows',
        str_contains($ua, 'CrOS') => 'Chromebook',
        $result['device_type'] === 'mobile' => 'Ponsel Android',
        $result['device_type'] === 'tablet' => 'Tablet',
        default => 'Komputer',
    };

    return $result;
}

function device_type_label(string $type): string
{
    return ['desktop' => 'Komputer', 'mobile' => 'Ponsel', 'tablet' => 'Tablet', 'bot' => 'Skrip / bot'][$type] ?? $type;
}

function device_type_icon(string $type): string
{
    return ['desktop' => '🖥', 'mobile' => '📱', 'tablet' => '📲', 'bot' => '🤖'][$type] ?? '💻';
}

// ---------------------------------------------------------------- lokasi IP

function ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

// ['city','region','country','country_code','isp','latitude','longitude'] atau [] bila tidak diketahui.
// $fetch=false: hanya dari cache (dipakai saat menampilkan daftar agar halaman tidak lambat).
function ip_geo_lookup(string $ip, bool $fetch = true): array
{
    if ($ip === '') {
        return [];
    }
    if (!ip_is_public($ip)) {
        return ['city' => '', 'region' => '', 'country' => 'Jaringan lokal', 'country_code' => '', 'isp' => '', 'latitude' => null, 'longitude' => null, 'local' => true];
    }
    try {
        $statement = db()->prepare('SELECT data, fetched_at FROM ip_geo_cache WHERE ip = ?');
        $statement->execute([$ip]);
        $cached = $statement->fetch();
    } catch (PDOException) {
        $cached = false;
    }
    if ($cached !== false) {
        $data = json_decode((string) $cached['data'], true) ?: [];
        // Hasil gagal disimpan sebagai {} dan dicoba lagi setelah 1 jam.
        $ttl = $data === [] ? 3600 : IP_GEO_TTL;
        if (time() - (int) $cached['fetched_at'] < $ttl || !$fetch) {
            return $data;
        }
    }
    if (!$fetch || strtolower((string) env_value('IP_GEO_LOOKUP', 'on')) === 'off' || !function_exists('curl_init')) {
        return [];
    }
    $data = ip_geo_fetch($ip);
    try {
        db()->prepare(
            'INSERT INTO ip_geo_cache (ip, data, fetched_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE data = VALUES(data), fetched_at = VALUES(fetched_at)'
        )->execute([$ip, json_encode($data, JSON_UNESCAPED_UNICODE), time()]);
    } catch (PDOException) {
        // cache opsional
    }

    return $data;
}

function ip_geo_fetch(string $ip): array
{
    $get = static function (string $url): ?array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'EWS-login-geo/1.0',
        ]);
        $raw = curl_exec($ch);
        unset($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($json) ? $json : null;
    };
    $a = $get('https://ipwho.is/' . rawurlencode($ip) . '?fields=success,city,region,country,country_code,latitude,longitude,connection');
    if (($a['success'] ?? false) === true) {
        return [
            'city' => (string) ($a['city'] ?? ''), 'region' => (string) ($a['region'] ?? ''),
            'country' => (string) ($a['country'] ?? ''), 'country_code' => (string) ($a['country_code'] ?? ''),
            'isp' => (string) ($a['connection']['isp'] ?? $a['connection']['org'] ?? ''),
            'latitude' => isset($a['latitude']) ? (float) $a['latitude'] : null, 'longitude' => isset($a['longitude']) ? (float) $a['longitude'] : null,
        ];
    }
    $b = $get('http://ip-api.com/json/' . rawurlencode($ip) . '?fields=status,country,countryCode,regionName,city,lat,lon,isp');
    if (($b['status'] ?? '') === 'success') {
        return [
            'city' => (string) ($b['city'] ?? ''), 'region' => (string) ($b['regionName'] ?? ''),
            'country' => (string) ($b['country'] ?? ''), 'country_code' => (string) ($b['countryCode'] ?? ''),
            'isp' => (string) ($b['isp'] ?? ''),
            'latitude' => isset($b['lat']) ? (float) $b['lat'] : null, 'longitude' => isset($b['lon']) ? (float) $b['lon'] : null,
        ];
    }

    return [];
}

function location_text(array $row): string
{
    $parts = array_values(array_unique(array_filter([
        (string) ($row['city'] ?? ''), (string) ($row['region'] ?? ''), (string) ($row['country'] ?? ''),
    ])));

    return $parts === [] ? 'Lokasi tidak diketahui' : implode(', ', $parts);
}

function country_flag(string $code): string
{
    $code = strtoupper($code);
    if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
        return '';
    }

    return mb_chr(0x1F1E6 + ord($code[0]) - 65) . mb_chr(0x1F1E6 + ord($code[1]) - 65);
}

function device_text(array $row): string
{
    return trim(($row['browser'] ?? '') . ' · ' . ($row['os'] ?? ''), ' ·');
}

// Ringkasan perangkat & lokasi permintaan saat ini, untuk detail log audit login.
function request_device_summary(bool $fetchGeo = true): array
{
    $ip = client_ip();
    $device = ua_parse((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), ua_client_hints());
    $geo = ip_geo_lookup($ip, $fetchGeo);

    return [
        'device' => device_type_label($device['device_type']) . ' — ' . $device['device_name'],
        'browser_os' => device_text($device),
        'location' => $geo === [] ? '' : location_text($geo),
        'isp' => (string) ($geo['isp'] ?? ''),
    ];
}

// ---------------------------------------------------------------- siklus sesi

function login_session_hash(): string
{
    return hash('sha256', session_id());
}

// Koordinat GPS dari formulir login (opsional, hanya bila pengguna mengizinkan).
function login_gps_from_post(array $post): ?array
{
    $lat = filter_var($post['geo_lat'] ?? '', FILTER_VALIDATE_FLOAT);
    $lng = filter_var($post['geo_lng'] ?? '', FILTER_VALIDATE_FLOAT);
    $acc = filter_var($post['geo_acc'] ?? '', FILTER_VALIDATE_FLOAT);
    if ($lat === false || $lng === false || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) {
        return null;
    }

    return ['latitude' => round($lat, 6), 'longitude' => round($lng, 6), 'accuracy' => $acc === false ? null : (int) min(max($acc, 0), 1000000)];
}

// Membuat baris sesi untuk login ini. Mengembalikan baris + apakah perangkatnya baru bagi akun.
function login_session_start(int $userId, ?array $gps = null): array
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $device = ua_parse($ua, ua_client_hints());
    $ip = client_ip();
    $geo = ip_geo_lookup($ip);
    $deviceKey = hash('sha256', $userId . '|' . preg_replace('/ \d+$/', '', $device['browser']) . '|' . preg_replace('/ [\d.\/]+$/', '', $device['os'])
        . '|' . $device['device_type'] . '|' . $device['device_name']);
    $known = db()->prepare('SELECT COUNT(*) AS total, SUM(device_key = ?) AS same FROM login_sessions WHERE user_id = ?');
    $known->execute([$deviceKey, $userId]);
    $counts = $known->fetch();
    $now = time();
    $row = [
        'user_id' => $userId, 'session_hash' => login_session_hash(), 'device_key' => $deviceKey, 'ip' => $ip,
        'user_agent' => mb_substr($ua, 0, 400), 'browser' => mb_substr($device['browser'], 0, 80), 'os' => mb_substr($device['os'], 0, 80),
        'device_type' => $device['device_type'], 'device_name' => $device['device_name'],
        'city' => mb_substr((string) ($geo['city'] ?? ''), 0, 120), 'region' => mb_substr((string) ($geo['region'] ?? ''), 0, 120),
        'country' => mb_substr((string) ($geo['country'] ?? ''), 0, 120), 'country_code' => mb_substr((string) ($geo['country_code'] ?? ''), 0, 4),
        'isp' => mb_substr((string) ($geo['isp'] ?? ''), 0, 160),
        'latitude' => $gps['latitude'] ?? ($geo['latitude'] ?? null), 'longitude' => $gps['longitude'] ?? ($geo['longitude'] ?? null),
        'accuracy_m' => $gps['accuracy'] ?? null, 'geo_source' => $gps !== null ? 'gps' : (($geo['latitude'] ?? null) !== null ? 'ip' : ''),
        'created_at' => $now, 'last_seen_at' => $now,
    ];
    db()->prepare(
        'INSERT INTO login_sessions (' . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')
         ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), user_id = VALUES(user_id), last_seen_at = VALUES(last_seen_at), ended_at = NULL, end_reason = \'\''
    )->execute($row);
    $row['id'] = (int) db()->lastInsertId();

    return ['row' => $row, 'new_device' => (int) $counts['total'] > 0 && (int) $counts['same'] === 0, 'first' => (int) $counts['total'] === 0];
}

// Dipanggil oleh signed_in_user() pada setiap permintaan. false = sesi sudah dikeluarkan.
function login_session_guard(int $userId): bool
{
    static $checked = [];
    if (isset($checked[$userId])) {
        return $checked[$userId];
    }
    try {
        $statement = db()->prepare('SELECT id, user_id, ended_at, last_seen_at, ip FROM login_sessions WHERE session_hash = ?');
        $statement->execute([login_session_hash()]);
        $row = $statement->fetch();
        if ($row === false) {
            // Sesi yang sudah ada sebelum fitur ini: catat sekarang.
            login_session_start($userId);

            return $checked[$userId] = true;
        }
        if ((int) $row['user_id'] !== $userId || $row['ended_at'] !== null) {
            return $checked[$userId] = false;
        }
        $ip = client_ip();
        if (time() - (int) $row['last_seen_at'] >= LOGIN_TOUCH_SECONDS || $ip !== $row['ip']) {
            db()->prepare('UPDATE login_sessions SET last_seen_at = ?, ip = ? WHERE id = ?')->execute([time(), $ip, $row['id']]);
        }
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1146) {
            error_log('Pemeriksaan sesi login gagal: ' . $error->getMessage());
        }
    }

    return $checked[$userId] = true;
}

function login_session_end(string $reason = 'logout'): void
{
    try {
        db()->prepare('UPDATE login_sessions SET ended_at = ?, end_reason = ? WHERE session_hash = ? AND ended_at IS NULL')
            ->execute([time(), $reason, login_session_hash()]);
    } catch (PDOException) {
        // tabel belum ada: abaikan
    }
}

function login_session_current_id(): ?int
{
    try {
        $statement = db()->prepare('SELECT id FROM login_sessions WHERE session_hash = ?');
        $statement->execute([login_session_hash()]);
        $id = $statement->fetchColumn();
    } catch (PDOException) {
        return null;
    }

    return $id === false ? null : (int) $id;
}

function login_session_lifetime(): int
{
    return max(600, (int) ini_get('session.gc_maxlifetime'));
}

// Keluarkan satu sesi. $ownerId: bila diisi, sesi harus milik akun itu (halaman Keamanan akun).
function login_session_revoke(int $sessionId, int $actorId, ?int $ownerId = null): bool
{
    $statement = db()->prepare('SELECT * FROM login_sessions WHERE id = ? AND ended_at IS NULL' . ($ownerId !== null ? ' AND user_id = ?' : ''));
    $statement->execute($ownerId !== null ? [$sessionId, $ownerId] : [$sessionId]);
    $row = $statement->fetch();
    if ($row === false) {
        return false;
    }
    db()->prepare("UPDATE login_sessions SET ended_at = ?, end_reason = 'revoked' WHERE id = ?")->execute([time(), $sessionId]);
    db()->prepare('INSERT INTO access_audit_log (actor_id, target_user_id, action, details, reason, created_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([
        $actorId, (int) $row['user_id'], 'auth.session_revoked',
        json_encode(['session' => $sessionId, 'device' => $row['device_name'], 'browser_os' => device_text($row), 'ip' => $row['ip'], 'location' => location_text($row)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        '', time(),
    ]);

    return true;
}

// Keluarkan semua sesi aktif akun selain sesi saat ini. Mengembalikan jumlahnya.
function login_session_revoke_others(int $userId, int $actorId): int
{
    $current = login_session_current_id() ?? 0;
    $statement = db()->prepare('SELECT id FROM login_sessions WHERE user_id = ? AND ended_at IS NULL AND id <> ?');
    $statement->execute([$userId, $current]);
    $count = 0;
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $count += login_session_revoke((int) $id, $actorId, $userId) ? 1 : 0;
    }

    return $count;
}

// Sesi aktif (belum berakhir dan masih dipakai dalam batas umur sesi PHP).
function login_sessions_active(?int $userId = null): array
{
    $params = [time() - login_session_lifetime()];
    $sql = 'SELECT s.*, u.name AS user_name, u.email AS user_email, u.role AS user_role
            FROM login_sessions s JOIN users u ON u.id = s.user_id
            WHERE s.ended_at IS NULL AND s.last_seen_at >= ?';
    if ($userId !== null) {
        $sql .= ' AND s.user_id = ?';
        $params[] = $userId;
    }
    $statement = db()->prepare($sql . ' ORDER BY s.last_seen_at DESC LIMIT 300');
    $statement->execute($params);

    return $statement->fetchAll();
}

// Riwayat login (berhasil & gagal) dari log audit, dengan perangkat dan lokasi.
function login_history(array $filters = [], int $limit = 50): array
{
    $where = ["l.action IN ('auth.login', 'auth.login_failed')"];
    $params = [];
    if (($filters['user_id'] ?? null) !== null) {
        $where[] = 'l.target_user_id = ?';
        $params[] = (int) $filters['user_id'];
    }
    if (($filters['status'] ?? '') === 'ok') {
        $where[] = "l.action = 'auth.login'";
    } elseif (($filters['status'] ?? '') === 'failed') {
        $where[] = "l.action = 'auth.login_failed'";
    }
    if (($filters['q'] ?? '') !== '') {
        $where[] = "(l.details LIKE ? ESCAPE '!' OR u.name LIKE ? ESCAPE '!')";
        $like = '%' . sql_like_escape((string) $filters['q']) . '%';
        array_push($params, $like, $like);
    }
    $statement = db()->prepare(
        'SELECT l.id, l.action, l.details, l.reason, l.created_at, l.target_user_id, u.name AS user_name
         FROM access_audit_log l LEFT JOIN users u ON u.id = l.target_user_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT ' . max(1, min(500, $limit))
    );
    $statement->execute($params);
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        $details = json_decode((string) $row['details'], true) ?: [];
        $device = ua_parse((string) ($details['browser'] ?? ''));
        $geo = ($details['location'] ?? '') !== '' ? null : ip_geo_lookup((string) ($details['ip'] ?? ''), false);
        $rows[] = $row + [
            'ok' => $row['action'] === 'auth.login',
            'email' => (string) ($details['email'] ?? ''),
            'ip' => (string) ($details['ip'] ?? ''),
            'device_type' => $device['device_type'],
            'device_name' => $device['device_name'],
            'browser_os' => (string) ($details['browser_os'] ?? device_text($device)),
            'location' => (string) ($details['location'] ?? ($geo === null || $geo === [] ? '' : location_text($geo))),
            'isp' => (string) ($details['isp'] ?? ($geo['isp'] ?? '')),
            'gps' => $details['gps'] ?? null,
        ];
    }

    return $rows;
}

function login_stats(int $since): array
{
    $statement = db()->prepare(
        "SELECT SUM(action = 'auth.login') AS ok, SUM(action = 'auth.login_failed') AS failed
         FROM access_audit_log WHERE created_at >= ? AND action IN ('auth.login', 'auth.login_failed')"
    );
    $statement->execute([$since]);
    $counts = $statement->fetch() ?: [];
    $devices = db()->prepare('SELECT COUNT(DISTINCT device_key) FROM login_sessions WHERE created_at >= ?');
    $devices->execute([$since]);

    return [
        'ok' => (int) ($counts['ok'] ?? 0), 'failed' => (int) ($counts['failed'] ?? 0),
        'devices' => (int) $devices->fetchColumn(), 'active' => count(login_sessions_active()),
    ];
}

// ---------------------------------------------------------------- pemberitahuan perangkat baru

// Dijadwalkan setelah respons selesai dikirim (redirect setelah login tidak menunggu SMTP).
function login_notify_new_device_later(int $userId, array $row): void
{
    register_shutdown_function(static function () use ($userId, $row): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        try {
            login_notify_new_device($userId, $row);
        } catch (Throwable $error) {
            error_log('Email login perangkat baru gagal: ' . $error->getMessage());
        }
    });
}

function login_notify_new_device(int $userId, array $row): void
{
    if (!function_exists('smtp_config') || smtp_config() === null) {
        return;
    }
    $statement = db()->prepare('SELECT name, email FROM users WHERE id = ?');
    $statement->execute([$userId]);
    $user = $statement->fetch();
    if ($user === false) {
        return;
    }
    $time = function_exists('email_alert_time') ? email_alert_time((int) $row['created_at']) : date('d M Y H:i', (int) $row['created_at']);
    $details = [
        'Waktu' => $time,
        'Perangkat' => device_type_label((string) $row['device_type']) . ' — ' . $row['device_name'],
        'Browser & sistem' => device_text($row),
        'Perkiraan lokasi' => location_text($row) . ($row['geo_source'] === 'gps' ? ' (GPS)' : ' (dari IP)'),
        'Alamat IP' => $row['ip'] . ($row['isp'] !== '' ? ' · ' . $row['isp'] : ''),
    ];
    $base = rtrim((string) (env_value('APP_BASE_URL') ?? ''), '/');
    $link = $base === '' ? null : $base . '/?page=dashboard&section=security';
    $lead = 'Akun EWS Anda (' . $user['email'] . ') baru saja masuk dari perangkat yang belum pernah dipakai sebelumnya.';
    $reason = 'Bila ini Anda, abaikan email ini. Bila bukan, buka Keamanan akun → Keluarkan sesi tersebut, lalu ganti password lewat "Lupa password".';
    $text = "Login dari perangkat baru\n\n" . $lead . "\n\n";
    foreach ($details as $label => $value) {
        $text .= str_pad($label, 18) . ': ' . $value . "\n";
    }
    $text .= "\n" . $reason . ($link !== null ? "\nKeamanan akun: " . $link : '') . "\n";
    $html = function_exists('email_alert_html')
        ? email_alert_html('watch', 'Login dari perangkat baru', $lead, $details, $link, $link === null ? null : 'Periksa sesi login', $reason)
        : null;
    send_smtp_mail((string) $user['email'], '[EWS] Login baru dari ' . $row['device_name'] . ' — ' . location_text($row), $text, $html);
}

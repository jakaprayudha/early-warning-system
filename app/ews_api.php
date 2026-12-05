<?php

declare(strict_types=1);

// Klien API sensor backend EWS (satu tempat untuk alamat, token, cache, dan pemetaan perangkat).

const EWS_API_DEFAULT_URL = 'http://72.62.124.177:3200/api/getAllDataSensorLama';

function ews_api_url(): string
{
    return env_value('EWS_SENSOR_API_URL', EWS_API_DEFAULT_URL) ?? EWS_API_DEFAULT_URL;
}

function ews_api_token(): string
{
    $token = env_value('EWS_API_TOKEN');
    if ($token === null) {
        throw new RuntimeException('EWS_API_TOKEN belum diatur di .env');
    }

    return $token;
}

function ews_api_cache_seconds(): int
{
    return max(0, min(3600, (int) (env_value('EWS_API_CACHE_SECONDS', '60') ?? '60')));
}

function ews_api_cache_file(string $deviceId): string
{
    return dirname(__DIR__) . '/storage/cache/ews-api/' . hash('sha256', ews_api_url() . '|' . $deviceId) . '.json';
}

// Seluruh baris milik satu perangkat dari backend. Respons di-cache singkat agar
// halaman, polling, dan sinkronisasi tidak memanggil backend berulang kali.
function ews_api_device_rows(string $deviceId): array
{
    static $memory = [];
    if (isset($memory[$deviceId])) {
        return $memory[$deviceId];
    }

    $ttl = ews_api_cache_seconds();
    $cacheFile = ews_api_cache_file($deviceId);
    if ($ttl > 0 && is_file($cacheFile) && time() - (int) filemtime($cacheFile) < $ttl) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            return $memory[$deviceId] = $cached;
        }
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi PHP cURL belum tersedia');
    }
    $ch = curl_init(ews_api_url());
    if ($ch === false) {
        throw new RuntimeException('Gagal menyiapkan cURL');
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['EWSid' => $deviceId, 'token' => ews_api_token()], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    unset($ch);

    if (!is_string($raw)) {
        throw new RuntimeException('Sensor API tidak dapat dihubungi: ' . $error);
    }
    if ($status !== 200) {
        throw new RuntimeException('Sensor API HTTP ' . $status . ': ' . mb_substr($raw, 0, 200));
    }
    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || ($payload['success'] ?? false) !== true || !is_array($payload['data'] ?? null)) {
        throw new RuntimeException('Format respons sensor tidak sesuai');
    }

    $rows = array_values(array_filter(
        $payload['data'],
        static fn(mixed $item): bool => is_array($item) && (string) ($item['ews_id'] ?? '') === $deviceId
    ));

    if ($ttl > 0) {
        $dir = dirname($cacheFile);
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode($rows, JSON_THROW_ON_ERROR)) !== false) {
                @rename($tmp, $cacheFile);
            }
        }
    }

    return $memory[$deviceId] = $rows;
}

// Baris satu perangkat untuk satu tanggal (Y-m-d, Asia/Jakarta), urut waktu, beserta stempel waktunya.
function ews_api_rows_for_date(string $deviceId, string $date): array
{
    $tz = new DateTimeZone('Asia/Jakarta');
    $rows = [];
    foreach (ews_api_device_rows($deviceId) as $item) {
        if (($item['tanggal'] ?? '') !== $date) {
            continue;
        }
        $time = $item['waktu'] ?? null;
        if (!is_string($time) || preg_match('/^\d{2}:\d{2}:\d{2}$/', $time) !== 1) {
            continue;
        }
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $time", $tz);
        if (!$at || $at->format('Y-m-d H:i:s') !== "$date $time") {
            continue;
        }
        $item['_at'] = $at;
        $rows[] = $item;
    }
    usort($rows, static fn(array $a, array $b): int =>
        ($a['_at']->getTimestamp() <=> $b['_at']->getTimestamp()) ?: ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0)));

    return $rows;
}

function ews_api_number(mixed $value): ?float
{
    if ($value === null || $value === '' || is_bool($value) || !is_numeric($value)) {
        return null;
    }
    $number = (float) $value;

    return is_finite($number) ? $number : null;
}

// Tinggi air (mm) dari backend: field olahan bila ada, bukan jarak radar mentah (water_level).
function ews_api_height_mm(array $item): ?float
{
    return ews_api_number($item['tinggi_air'] ?? null) ?? ews_api_number($item['water_height_mm'] ?? null);
}

// ID perangkat backend untuk kode lokasi. Diambil dari sensor lokasi dengan protokol
// HTTP API dan Endpoint berisi ID perangkat (mis. 26WDS02S); tanpa itu dipakai kode lokasi.
function ews_device_id(string $locationCode): string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $rows = db()->query(
            "SELECT l.code, trim(s.endpoint) AS device FROM sensors s
             JOIN monitoring_locations l ON l.id = s.location_id
             WHERE s.protocol = 'http_api' AND trim(s.endpoint) <> '' AND s.status <> 'inactive'
             ORDER BY s.id"
        )->fetchAll();
        foreach ($rows as $row) {
            $key = strtolower((string) $row['code']);
            if (!isset($map[$key]) && preg_match('/^[A-Za-z0-9_-]{1,32}$/', (string) $row['device']) === 1) {
                $map[$key] = (string) $row['device'];
            }
        }
    }

    return $map[strtolower($locationCode)] ?? $locationCode;
}

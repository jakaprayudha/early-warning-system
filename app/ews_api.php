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

// Katalog perangkat backend (t_ews) beserta koordinat dan jenis bahaya, untuk mencocokkan
// lokasi aplikasi ke perangkat tanpa bergantung pada kode lokasi (kode di tiap server bisa beda).
// Perangkat uji (koordinat 0,0) tidak dimasukkan. Tambahkan perangkat baru di sini.
const EWS_DEVICES = [
    ['26WDS01C', 'weather', 3.545767, 98.868967, 'Kantor BPBD Deli Serdang'],
    ['26WDS02S', 'river_flood', 3.472166, 98.806584, 'Naga Timbul, Tanjung Morawa'],
    ['26WDS03P', 'coastal_tide', 3.846125, 98.643428, 'Desa Paluh Kurau, Hamparan Perak'],
    ['26WDS04C', 'weather', 3.822343, 98.606322, 'Desa Karang Gading'],
    ['26WDS05T', 'tornado', 3.444930, 98.709417, 'Patumbak 1'],
    ['26WDS06S', 'river_flood', 3.276807, 98.534790, 'Desa Serugun'],
    ['26WDS07C', 'weather', 3.266823, 98.547029, 'Kantor Camat Sibolangit'],
    ['26WDS08P', 'coastal_tide', 3.679642, 98.909754, 'Pantai Labu'],
    ['26WDS09S', 'river_flood', 3.359281, 98.657023, 'Desa Gerat'],
    ['26WDS10S', 'river_flood', 3.539711, 98.594172, 'Tanjung Selamet'],
    ['26WDS11T', 'tornado', 3.645777, 98.550846, 'Desa Paya Bakung'],
    ['26WDS12T', 'tornado', 3.561074, 98.564832, 'Mencirim'],
    ['26WDS13T', 'tornado', 3.461626, 98.620954, 'Durin Tonggal'],
    ['26WDS14T', 'tornado', 3.453845, 98.653446, 'Jati Kusuma'],
];

// Jarak maksimum (meter) lokasi ke perangkat agar dianggap sama. Default 2000.
function ews_match_radius_m(): float
{
    return max(10.0, (float) (env_value('EWS_MATCH_RADIUS_M', '2000') ?? '2000'));
}

function ews_distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $rad = M_PI / 180;
    $a = sin(($lat2 - $lat1) * $rad / 2) ** 2
        + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

    return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function ews_is_device_id(string $value): bool
{
    return preg_match('/^[A-Za-z0-9_-]{1,32}$/', $value) === 1;
}

// Perangkat terdekat dengan jenis bahaya yang sama, dalam radius. null bila tidak ada.
function ews_nearest_device(float $lat, float $lng, array $hazards): ?array
{
    $best = null;
    foreach (EWS_DEVICES as [$id, $hazard, $dLat, $dLng, $name]) {
        if ($hazards !== [] && !in_array($hazard, $hazards, true)) {
            continue;
        }
        $distance = ews_distance_m($lat, $lng, $dLat, $dLng);
        if ($distance <= ews_match_radius_m() && ($best === null || $distance < $best['distance_m'])) {
            $best = ['ews_id' => $id, 'hazard' => $hazard, 'name' => $name, 'distance_m' => round($distance)];
        }
    }

    return $best;
}

// Pemetaan semua lokasi aktif ke perangkat backend. Urutan prioritas:
// 1) sensor lokasi dengan protokol HTTP API dan Endpoint = ID perangkat (diatur manual),
// 2) kode lokasi itu sendiri adalah ID perangkat katalog (mis. 26WDS02S),
// 3) perangkat terdekat dengan jenis bahaya sama dalam radius EWS_MATCH_RADIUS_M.
function ews_location_devices(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $explicit = [];
    $rows = db()->query(
        "SELECT s.location_id, trim(s.endpoint) AS device FROM sensors s
         WHERE s.protocol = 'http_api' AND trim(s.endpoint) <> '' AND s.status <> 'inactive'
         ORDER BY s.id"
    )->fetchAll();
    foreach ($rows as $row) {
        if (!isset($explicit[(int) $row['location_id']]) && ews_is_device_id((string) $row['device'])) {
            $explicit[(int) $row['location_id']] = (string) $row['device'];
        }
    }

    $known = array_column(EWS_DEVICES, 0);
    $map = [];
    $locations = db()->query(
        "SELECT l.id, l.code, l.name, l.latitude, l.longitude,
                (SELECT GROUP_CONCAT(hazard_code) FROM location_hazards WHERE location_id = l.id) AS hazard_codes
         FROM monitoring_locations l ORDER BY l.id"
    )->fetchAll();
    foreach ($locations as $location) {
        $id = (int) $location['id'];
        $code = (string) $location['code'];
        $hazards = array_values(array_filter(explode(',', (string) ($location['hazard_codes'] ?? ''))));
        $entry = ['location_id' => $id, 'code' => $code, 'name' => (string) $location['name'], 'hazards' => $hazards];
        if (isset($explicit[$id])) {
            $map[strtolower($code)] = $entry + ['ews_id' => $explicit[$id], 'via' => 'sensor', 'distance_m' => null];
            continue;
        }
        $upper = strtoupper($code);
        if (in_array($upper, $known, true)) {
            $map[strtolower($code)] = $entry + ['ews_id' => $upper, 'via' => 'kode', 'distance_m' => null];
            continue;
        }
        $near = ews_nearest_device((float) $location['latitude'], (float) $location['longitude'], $hazards);
        $map[strtolower($code)] = $entry + [
            'ews_id' => $near['ews_id'] ?? null,
            'via' => $near === null ? null : 'koordinat',
            'distance_m' => $near['distance_m'] ?? null,
        ];
    }

    return $map;
}

// ID perangkat backend untuk kode lokasi; tanpa kecocokan dipakai kode lokasi apa adanya.
function ews_device_id(string $locationCode): string
{
    return ews_location_devices()[strtolower($locationCode)]['ews_id'] ?? $locationCode;
}

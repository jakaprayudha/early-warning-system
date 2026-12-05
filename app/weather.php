<?php

declare(strict_types=1);

function weather_rain_levels(): array
{
    return [
        'none' => ['Tidak hujan', 0.0],
        'light' => ['Hujan ringan', 0.1],
        'moderate' => ['Hujan sedang', 5.0],
        'heavy' => ['Hujan lebat', 10.0],
        'extreme' => ['Hujan sangat lebat', 20.0],
    ];
}

function weather_rain_level(float $mmPerHour): string
{
    $level = 'none';
    foreach (weather_rain_levels() as $key => [, $min]) {
        if ($mmPerHour >= $min && $min > 0) {
            $level = $key;
        }
    }

    return $level;
}

function weather_wind_direction(float $degrees): string
{
    $names = ['U', 'TL', 'T', 'TG', 'S', 'BD', 'B', 'BL'];

    return $names[(int) round(fmod($degrees + 360, 360) / 45) % 8];
}

function weather_stations(array $user): array
{
    $stations = list_monitoring_locations($user, ['hazard' => 'weather', 'status' => 'active']);
    $labels = region_path_labels(list_managed_regions($user));
    $sensors = [];
    foreach (list_sensors($user) as $sensor) {
        $sensors[(int) $sensor['location_id']][] = $sensor;
    }
    foreach ($stations as &$station) {
        $station['region_label'] = $labels[(int) $station['region_id']] ?? $station['region_name'];
        $station['sensors'] = $sensors[(int) $station['id']] ?? [];
    }
    unset($station);

    return $stations;
}

function weather_dummy_row(string $code, int $at): array
{
    $seed = crc32($code) % 1000;
    $wave = sin($at / 420 + $seed) + 0.5 * sin($at / 130 + $seed * 2);
    $rain = max(0.0, ($wave - 0.2) * 14 + ($seed % 7));
    $rain = $seed % 4 === 0 ? max(0.0, $rain - 6) : $rain;

    return [
        'code' => $code,
        'observed_at' => gmdate('c', $at - $seed % 40),
        'rain_mm_h' => round($rain, 1),
        'temperature_c' => round(28 + 3 * sin($at / 900 + $seed) - min($rain, 10) * 0.2, 1),
        'humidity_pct' => (int) round(min(100, 72 + min($rain, 20) * 1.2 + 6 * sin($at / 600 + $seed))),
        'wind_kmh' => round(max(0, 11 + 8 * sin($at / 300 + $seed) + $rain * 0.4), 1),
        'wind_deg' => (int) (($seed * 37 + intdiv($at, 60) * 3) % 360),
        'pressure_hpa' => round(1009 + 3 * sin($at / 1800 + $seed) - min($rain, 15) * 0.15, 1),
    ];
}

// Pembangkit data simulasi; menggantikan respons JSON sensor sampai API asli tersedia.
function weather_dummy_feed(array $codes): array
{
    $now = time();

    return [
        'source' => 'dummy',
        'generated_at' => gmdate('c', $now),
        'stations' => array_map(static fn(mixed $code): array => weather_dummy_row((string) $code, $now), $codes),
    ];
}

// Riwayat simulasi 3 jam terakhir (interval 2 menit) untuk grafik halaman detail.
function weather_dummy_history(string $code): array
{
    $now = time();
    $rows = [];
    for ($i = 90; $i >= 1; $i--) {
        $rows[] = weather_dummy_row($code, $now - $i * 120);
    }

    return $rows;
}


// Pembacaan cuaca hari ini untuk satu lokasi, dari perangkat backend yang dipetakan.
function weather_sensor_today(string $code, string $today): array
{
    $rows = [];
    foreach (ews_api_rows_for_date(ews_device_id($code), $today) as $item) {
        $at = $item['_at'];
        $rows[] = [
            'id' => isset($item['id']) ? (int) $item['id'] : null,
            'code' => $code,
            'ews_id' => (string) $item['ews_id'],
            'tanggal' => $today,
            'waktu' => (string) $item['waktu'],
            'observed_at' => $at->format(DATE_ATOM),
            // curah_hujan dari backend adalah akumulasi harian (mm).
            'rain_total_mm' => ews_api_number($item['curah_hujan'] ?? null),
            'rain_mm_h' => null,
            'temperature_c' => ews_api_number($item['suhu'] ?? null),
            'humidity_pct' => ews_api_number($item['kelembapan'] ?? null),
            'wind_kmh' => ews_api_number($item['kecepatan_angin'] ?? null),
            'wind_deg' => ews_api_number($item['derajat_angin'] ?? null),
            'wind_direction' => is_string($item['arah_angin'] ?? null) ? trim($item['arah_angin']) : null,
            'pressure_hpa' => ews_api_number($item['tekanan'] ?? null),
            '_ts' => $at->getTimestamp(),
        ];
    }

    // Intensitas hujan (mm/jam) dari selisih akumulasi pada interval valid <= 15 menit.
    $prevTotal = null;
    $prevTime = null;
    foreach ($rows as &$row) {
        $total = $row['rain_total_mm'];
        if ($total !== null && $prevTotal !== null && $prevTime !== null) {
            $elapsed = $row['_ts'] - $prevTime;
            if ($elapsed > 0 && $elapsed <= 900 && $total >= $prevTotal) {
                $row['rain_mm_h'] = round(($total - $prevTotal) * 3600 / $elapsed, 2);
            }
        }
        if ($total !== null) {
            $prevTotal = $total;
            $prevTime = $row['_ts'];
        }
        unset($row['_ts']);
    }
    unset($row);

    return $rows;
}

function weather_fetch_feed(array $codes, bool $history = false): array
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $today = $now->format('Y-m-d');
    $feed = [
        'source' => 'live',
        'date' => $today,
        'generated_at' => $now->format(DATE_ATOM),
        'refresh_seconds' => 300,
        'stations' => [],
        'data' => [],
        'latest' => null,
    ];

    foreach ($codes as $code) {
        $list = weather_sensor_today((string) $code, $today);
        $last = $list === [] ? null : $list[count($list) - 1];
        // stations tetap ARRAY agar dashboard lama kompatibel.
        $feed['stations'][] = ['code' => (string) $code] + ($last ?? []);
        if ($history) {
            array_push($feed['data'], ...$list);
        }
        if (count($codes) === 1) {
            $feed['latest'] = $last;
        }
    }
    if ($history && count($codes) === 1) {
        $feed['history'] = $feed['data'];
    }

    return $feed;
}


function handle_weather_feed(array $user): never{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if (
        ($user['role'] ?? '') !== 'system_admin' &&
        !user_has_permission($user, 'dashboard')
    ) {
        http_response_code(403);
        exit('{"error":"forbidden"}');
    }

    $codes = array_map(
        static fn(array $s): string => (string) $s['code'],
        weather_stations($user)
    );

    $only = $_GET['code'] ?? null;

    if ($only !== null && !is_string($only)) {
        http_response_code(400);
        exit('{"error":"invalid_code"}');
    }

    if ($only !== null) {
        if (!in_array($only, $codes, true)) {
            http_response_code(404);
            exit('{"error":"not_found"}');
        }

        $codes = [$only];
    }

    try {
        $feed = weather_fetch_feed(
            $codes,
            $only !== null &&
            ($_GET['history'] ?? '') === '1'
        );

        echo json_encode(
            $feed,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    } catch (Throwable $e) {
        error_log('[WEATHER FEED] ' . $e->getMessage());

        http_response_code(502);
        echo '{"error":"sensor_api_unavailable"}';
    }

    exit;
}


function weather_find_station(array $user, string $code): ?array
{
    foreach (weather_stations($user) as $station) {
        if ($station['code'] === $code) {
            return $station;
        }
    }

    return null;
}

<?php

declare(strict_types=1);

function tide_levels(): array
{
    return [
        'normal' => 'Normal',
        'watch' => 'Waspada',
        'alert' => 'Siaga',
        'warning' => 'Awas',
    ];
}

function tide_region_chain(int $regionId): array
{
    $chain = [];
    $stmt = db()->prepare('SELECT parent_id FROM regions WHERE id = ?');
    while ($regionId > 0 && !in_array($regionId, $chain, true) && count($chain) < 10) {
        $chain[] = $regionId;
        $stmt->execute([$regionId]);
        $regionId = (int) $stmt->fetchColumn();
    }

    return $chain;
}

// Ambang tinggi muka air yang disetujui dan berlaku untuk lokasi/wilayah stasiun.
function tide_thresholds(array $station): array
{
    $chain = tide_region_chain((int) $station['region_id']);
    $marks = $chain === [] ? 'NULL' : implode(',', array_fill(0, count($chain), '?'));
    $stmt = db()->prepare(
        "SELECT t.severity, t.operator, t.value, p.unit FROM thresholds t
         JOIN parameters p ON p.id = t.parameter_id
         WHERE p.code = 'tide_height' AND t.approval_status = 'approved'
           AND (t.location_id = ? OR (t.location_id IS NULL AND (t.region_id IS NULL OR t.region_id IN ($marks))))
           AND t.valid_from <= date('now') AND (t.valid_until IS NULL OR t.valid_until >= date('now'))
         ORDER BY t.value"
    );
    $stmt->execute(array_merge([(int) $station['id']], $chain));
    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        if (isset(tide_levels()[$row['severity']])) {
            $result[$row['severity']] = ['op' => (string) $row['operator'], 'value' => (float) $row['value'] / ($row['unit'] === 'cm' ? 100 : 1)];
        }
    }

    return $result;
}

function tide_level(float $cm, array $thresholds): string
{
    $level = 'normal';
    foreach (['watch', 'alert', 'warning'] as $severity) {
        if (!isset($thresholds[$severity])) {
            continue;
        }
        $t = $thresholds[$severity];
        if ($t['op'] === '>' ? $cm > $t['value'] : $cm >= $t['value']) {
            $level = $severity;
        }
    }

    return $level;
}

function tide_trend(float $change): string
{
    return $change >= 0.05 ? 'rising' : ($change <= -0.05 ? 'falling' : 'steady');
}

function tide_stations(array $user): array
{
    $stations = list_monitoring_locations($user, ['hazard' => 'coastal_tide', 'status' => 'active']);
    $labels = region_path_labels(list_managed_regions($user));
    foreach ($stations as &$station) {
        $station['region_label'] = $labels[(int) $station['region_id']] ?? $station['region_name'];
        $station['thresholds'] = tide_thresholds($station);
    }
    unset($station);

    return $stations;
}

function tide_dummy_row(string $code, int $at): array
{
    $seed = crc32($code) % 1000;
    $phase = ($seed % 60) * 60;
    $level = static fn(int $t): float => max(0.1, 1.2 + 0.8 * sin(2 * M_PI * ($t + $phase) / 44712) + 0.05 * sin($t / 600 + $seed));
    $current = $level($at);

    return [
        'code' => $code,
        'observed_at' => gmdate('c', $at - $seed % 40),
        'tide_level_m' => round($current, 2),
        'change_1h_m' => round($current - $level($at - 3600), 2),
        'wave_height_m' => round(max(0.1, 0.6 + 0.4 * sin($at / 700 + $seed)), 1),
        'wind_kmh' => round(max(0.0, 14 + 8 * sin($at / 500 + $seed)), 1),
    ];
}

// Pembangkit data simulasi; menggantikan respons JSON sensor sampai API asli tersedia.
function tide_dummy_feed(array $codes): array
{
    $now = time();

    return [
        'source' => 'dummy',
        'generated_at' => gmdate('c', $now),
        'stations' => array_map(static fn(mixed $code): array => tide_dummy_row((string) $code, $now), $codes),
    ];
}

// Riwayat simulasi 3 jam terakhir (interval 2 menit) untuk grafik halaman detail.
function tide_dummy_history(string $code): array
{
    $now = time();
    $rows = [];
    for ($i = 90; $i >= 1; $i--) {
        $rows[] = tide_dummy_row($code, $now - $i * 120);
    }

    return $rows;
}


// Pembacaan tinggi pasang hari ini untuk satu lokasi, dari perangkat backend yang dipetakan (meter).
function tide_sensor_today(string $code, string $today): array
{
    $rows = [];
    foreach (ews_api_rows_for_date(ews_device_id($code), $today) as $item) {
        $at = $item['_at'];
        $heightMm = ews_api_height_mm($item);
        $distanceMm = ews_api_number($item['water_level'] ?? null);
        $rows[] = [
            'id' => isset($item['id']) ? (int) $item['id'] : null,
            'code' => $code,
            'ews_id' => (string) $item['ews_id'],
            'tanggal' => $today,
            'waktu' => (string) $item['waktu'],
            'observed_at' => $at->format(DATE_ATOM),
            'water_level' => $distanceMm,
            'tinggi_air' => $heightMm,
            'sensor_distance_m' => $distanceMm === null ? null : round($distanceMm / 1000, 3),
            'tide_level_m' => $heightMm === null ? null : round($heightMm / 1000, 3),
            'change_1h_m' => null,
            'trend' => 'TIDAK_ADA_DATA',
            '_timestamp' => $at->getTimestamp(),
        ];
    }

    $prevHeight = null;
    $prevTimestamp = null;
    foreach ($rows as $i => &$row) {
        $height = $row['tide_level_m'];
        if ($height !== null && $prevHeight !== null && $row['_timestamp'] - $prevTimestamp <= 600) {
            $delta = $height - $prevHeight;
            $row['trend'] = $delta > 0.005 ? 'NAIK' : ($delta < -0.005 ? 'TURUN' : 'STABIL');
        }
        if ($height === null) {
            continue;
        }
        $prevHeight = $height;
        $prevTimestamp = $row['_timestamp'];
        // Perubahan 1 jam: pembacaan terdekat dengan t-60 menit (toleransi 7 menit).
        $target = $row['_timestamp'] - 3600;
        $bestDiff = 421;
        $priorHeight = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($rows[$j]['_timestamp'] < $target - 420) {
                break;
            }
            if ($rows[$j]['tide_level_m'] === null) {
                continue;
            }
            $diff = abs($rows[$j]['_timestamp'] - $target);
            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $priorHeight = $rows[$j]['tide_level_m'];
            }
        }
        if ($priorHeight !== null) {
            $row['change_1h_m'] = round($height - $priorHeight, 3);
        }
    }
    unset($row);
    foreach ($rows as &$row) {
        unset($row['_timestamp']);
    }
    unset($row);

    return $rows;
}

// Feed pasang surut: stations berupa ARRAY (satu baris terbaru per pos) seperti feed EWS lain.
function tide_build_feed(array $stations, bool $withHistory = false): array
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $today = $now->format('Y-m-d');
    $feed = [
        'source' => 'live',
        'date' => $today,
        'timezone' => 'Asia/Jakarta',
        'generated_at' => $now->format(DATE_ATOM),
        'refresh_seconds' => 300,
        'thresholds' => [],
        'stations' => [],
        'data' => [],
        'latest' => null,
    ];
    foreach ($stations as $station) {
        $code = (string) $station['code'];
        $rows = tide_sensor_today($code, $today);
        $latest = $rows === [] ? null : $rows[count($rows) - 1];
        $feed['thresholds'][$code] = $station['thresholds'];
        $feed['stations'][] = [
            'code' => $code,
            'tide_level_m' => $latest['tide_level_m'] ?? null,
            'change_1h_m' => $latest['change_1h_m'] ?? null,
            'trend' => $latest['trend'] ?? 'TIDAK_ADA_DATA',
            'wave_height_m' => null,
            'wind_kmh' => null,
            'observed_at' => $latest['observed_at'] ?? null,
            'count' => count($rows),
        ];
        if (count($stations) === 1) {
            $feed['latest'] = $latest;
            $feed['data'] = $rows;
        }
    }
    if ($withHistory && count($stations) === 1) {
        $feed['history'] = $feed['data'];
    }

    return $feed;
}

function handle_tide_feed(array $user): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($user['role'] !== 'system_admin' && !user_has_permission($user, 'dashboard')) {
        http_response_code(403);
        exit('{"error":"forbidden"}');
    }
    $stations = tide_stations($user);
    $only = $_GET['code'] ?? null;
    if ($only !== null && !is_string($only)) {
        http_response_code(400);
        exit('{"error":"invalid_code"}');
    }
    if (is_string($only)) {
        $stations = array_values(array_filter(
            $stations,
            static fn(array $s): bool => (string) $s['code'] === $only
        ));
        if ($stations === []) {
            http_response_code(404);
            exit('{"error":"not_found"}');
        }
    }
    try {
        $feed = tide_build_feed($stations, is_string($only) && ($_GET['history'] ?? '') === '1');
        echo json_encode($feed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[TIDE FEED] ' . $e->getMessage());
        http_response_code(502);
        echo '{"error":"sensor_api_unavailable"}';
    }
    exit;
}


function tide_find_station(array $user, string $code): ?array
{
    foreach (tide_stations($user) as $station) {
        if ($station['code'] === $code) {
            return $station;
        }
    }

    return null;
}

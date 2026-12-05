<?php

declare(strict_types=1);

function river_levels(): array
{
    return [
        'normal' => 'Normal',
        'watch' => 'Waspada',
        'alert' => 'Siaga',
        'warning' => 'Awas',
    ];
}

function river_region_chain(int $regionId): array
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
function river_thresholds(array $station): array
{
    $chain = river_region_chain((int) $station['region_id']);
    $marks = $chain === [] ? 'NULL' : implode(',', array_fill(0, count($chain), '?'));
    $stmt = db()->prepare(
        "SELECT t.severity, t.operator, t.value FROM thresholds t
         JOIN parameters p ON p.id = t.parameter_id
         WHERE p.code = 'water_level' AND t.approval_status = 'approved'
           AND (t.location_id = ? OR (t.location_id IS NULL AND (t.region_id IS NULL OR t.region_id IN ($marks))))
           AND t.valid_from <= date('now') AND (t.valid_until IS NULL OR t.valid_until >= date('now'))
         ORDER BY t.value"
    );
    $stmt->execute(array_merge([(int) $station['id']], $chain));
    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        if (isset(river_levels()[$row['severity']])) {
            $result[$row['severity']] = ['op' => (string) $row['operator'], 'value' => (float) $row['value']];
        }
    }

    return $result;
}

function river_level(float $cm, array $thresholds): string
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

function river_trend(float $change): string
{
    return $change >= 2 ? 'rising' : ($change <= -2 ? 'falling' : 'steady');
}

function river_stations(array $user): array
{
    $stations = list_monitoring_locations($user, ['hazard' => 'river_flood', 'status' => 'active']);
    $labels = region_path_labels(list_managed_regions($user));
    foreach ($stations as &$station) {
        $station['region_label'] = $labels[(int) $station['region_id']] ?? $station['region_name'];
        $station['thresholds'] = river_thresholds($station);
    }
    unset($station);

    return $stations;
}

function river_dummy_row(string $code, int $at): array
{
    $seed = crc32($code) % 1000;
    $level = static fn(int $t): float => max(20.0, 170 + 100 * sin($t / 9000 + $seed) + 15 * sin($t / 2400 + $seed * 3));
    $current = $level($at);

    return [
        'code' => $code,
        'observed_at' => gmdate('c', $at - $seed % 40),
        'water_level_cm' => round($current, 1),
        'change_1h_cm' => round($current - $level($at - 3600), 1),
        'rain_upstream_mm_h' => round(max(0.0, 6 * sin($at / 500 + $seed) + 2), 1),
        'flow_m3s' => round($current * 0.35, 1),
    ];
}

// Pembangkit data simulasi; menggantikan respons JSON sensor sampai API asli tersedia.
function river_dummy_feed(array $codes): array
{
    $now = time();

    return [
        'source' => 'dummy',
        'generated_at' => gmdate('c', $now),
        'stations' => array_map(static fn(mixed $code): array => river_dummy_row((string) $code, $now), $codes),
    ];
}

// Riwayat simulasi 3 jam terakhir (interval 2 menit) untuk grafik halaman detail.
function river_dummy_history(string $code): array
{
    $now = time();
    $rows = [];
    for ($i = 90; $i >= 1; $i--) {
        $rows[] = river_dummy_row($code, $now - $i * 120);
    }

    return $rows;
}

// Pembacaan tinggi muka air hari ini untuk satu lokasi, dari perangkat backend yang dipetakan.
function river_sensor_today(string $code, string $today): array
{
    $rows = [];
    foreach (ews_api_rows_for_date(ews_device_id($code), $today) as $item) {
        $at = $item['_at'];
        $heightMm = ews_api_height_mm($item);
        $distanceMm = ews_api_number($item['water_level'] ?? null);
        $rows[] = [
            'id' => isset($item['id']) ? (int) $item['id'] : null,
            'ews_id' => (string) $item['ews_id'],
            'tanggal' => $today,
            'waktu' => (string) $item['waktu'],
            'observed_at' => $at->format(DATE_ATOM),
            'water_level_cm' => $heightMm === null ? null : round($heightMm / 10, 1),
            'sensor_distance_cm' => $distanceMm === null ? null : round($distanceMm / 10, 1),
            'change_1h_cm' => null,
            'trend' => 'TIDAK_ADA_DATA',
            '_timestamp' => $at->getTimestamp(),
        ];
    }

    foreach ($rows as $i => &$row) {
        $height = $row['water_level_cm'];
        if ($height === null) {
            continue;
        }
        if ($i > 0 && $rows[$i - 1]['water_level_cm'] !== null) {
            $seconds = $row['_timestamp'] - $rows[$i - 1]['_timestamp'];
            if ($seconds > 0 && $seconds <= 600) {
                $delta = $height - $rows[$i - 1]['water_level_cm'];
                $row['trend'] = $delta > 0.5 ? 'NAIK' : ($delta < -0.5 ? 'TURUN' : 'STABIL');
            }
        }
        // Perubahan 1 jam: pembacaan terdekat dengan t-60 menit (toleransi 7 menit).
        $target = $row['_timestamp'] - 3600;
        $bestDiff = 421;
        $prior = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($rows[$j]['_timestamp'] < $target - 420) {
                break;
            }
            if ($rows[$j]['water_level_cm'] === null) {
                continue;
            }
            $diff = abs($rows[$j]['_timestamp'] - $target);
            if ($diff <= 420 && $diff < $bestDiff) {
                $bestDiff = $diff;
                $prior = $rows[$j]['water_level_cm'];
            }
        }
        if ($prior !== null) {
            $row['change_1h_cm'] = round($height - $prior, 1);
        }
    }
    unset($row);
    foreach ($rows as &$row) {
        unset($row['_timestamp']);
    }
    unset($row);

    return $rows;
}

function river_build_feed(array $stations,bool $withHistory = false): array {
    $now = new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Jakarta')
    );
    $today = $now->format('Y-m-d');
    $feed = [
        'success' => true,
        'source' => 'live',
        'date' => $today,
        'generated_at' => $now->format(DATE_ATOM),
        'refresh_seconds' => 300,
        'thresholds' => [],
        'stations' => [],
        'data' => [],
        'latest' => null
    ];
    foreach ($stations as $station) {
        $code = (string) $station['code'];
        $list = river_sensor_today($code, $today);
        $latest = $list === []
            ? null
            : $list[count($list) - 1];
        $feed['thresholds'][$code] = $station['thresholds'];
        $feed['stations'][] = [
            'code' => $code,
            'water_level_cm' => $latest['water_level_cm'] ?? null,
            'sensor_distance_cm' =>
            $latest['sensor_distance_cm'] ?? null,
            'change_1h_cm' =>
            $latest['change_1h_cm'] ?? null,
            'trend' => $latest['trend'] ?? 'TIDAK_ADA_DATA',
            'observed_at' => $latest['observed_at'] ?? null
        ];
        if ($withHistory) {
            $feed['data'] = array_merge(
                $feed['data'],
                $list
            );
        }
        if (count($stations) === 1) {
            $feed['latest'] = $latest;
        }
    }
    if ($withHistory && count($stations) === 1) {
        $feed['history'] = $feed['data'];
    }
    return $feed;
}


function handle_river_feed(array $user): never{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (
        $user['role'] !== 'system_admin' &&
        !user_has_permission($user, 'dashboard')
    ) {
        http_response_code(403);
        exit('{"error":"forbidden"}');
    }
    $stations = river_stations($user);
    $only = $_GET['code'] ?? null;
    if ($only !== null && !is_string($only)) {
        http_response_code(400);
        exit('{"error":"invalid_code"}');
    }
    if ($only !== null) {
        $stations = array_values(array_filter(
            $stations,
            static fn($s) => (string) $s['code'] === $only
        ));
        if (!$stations) {
            http_response_code(404);
            exit('{"error":"not_found"}');
        }
    }
    try {
        $feed = river_build_feed(
            $stations,
            $only !== null &&
                ($_GET['history'] ?? '') === '1'
        );
        echo json_encode(
            $feed,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    } catch (Throwable $e) {
        error_log('[RIVER FEED] ' . $e->getMessage());
        http_response_code(502);
        echo '{"error":"sensor_api_unavailable"}';
    }
    exit;
}

function river_ui_level(?float $height, array $rules, ?string $observedAt): array {
    if ($height === null || !$observedAt) {
        return ['DATA TIDAK TERSEDIA', ''];
    }
    $timestamp = strtotime($observedAt);
    if (
        $timestamp === false ||
        time() - $timestamp > 900 ||
        $timestamp > time() + 60
    ) {
        return ['DATA TERLAMBAT', ''];
    }
    $w = $rules['watch']['value'] ?? null;
    $a = $rules['alert']['value'] ?? null;
    $d = $rules['warning']['value'] ?? null;
    if (
        !is_numeric($w) ||
        !is_numeric($a) ||
        !is_numeric($d) ||
        !(
            (float) $w < (float) $a &&
            (float) $a < (float) $d
        )
    ) {
        return ['AMBANG BELUM DIATUR', ''];
    }
    $level = river_level($height, $rules);
    return [river_levels()[$level], $level];
}


function river_find_station(array $user, string $code): ?array
{
    foreach (river_stations($user) as $station) {
        if ($station['code'] === $code) {
            return $station;
        }
    }

    return null;
}

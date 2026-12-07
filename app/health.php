<?php

declare(strict_types=1);

function health_ews_live_data(?int $now = null): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = [];
    if (!function_exists('ews_sync_sensors') || !function_exists('ews_api_rows_for_date')) {
        return $cache;
    }

    $now ??= time();
    $cutoff24h = $now - 86400;
    $maxTs = $now + (defined('INGEST_FUTURE_TOLERANCE') ? INGEST_FUTURE_TOLERANCE : 300);
    $tz = new DateTimeZone('Asia/Jakarta');
    $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
    $dates = [$today->modify('-1 day')->format('Y-m-d'), $today->format('Y-m-d')];

    try {
        $mapped = ews_sync_sensors();
    } catch (Throwable) {
        return $cache;
    }

    $byDevice = [];
    $started = microtime(true);
    $consecutiveErrors = 0;
    foreach ($mapped as $sensor) {
        $device = (string) $sensor['device'];
        if (!array_key_exists($device, $byDevice)) {
            if ($consecutiveErrors >= 2 || microtime(true) - $started > 15.0) {
                $byDevice[$device] = ['latest' => null, 'timestamps' => []];
            } else {
                try {
                    $seen = [];
                    $latest = null;
                    foreach ($dates as $date) {
                        foreach (ews_api_rows_for_date($device, $date) as $item) {
                            $ts = $item['_at']->getTimestamp();
                            if ($ts > $maxTs) {
                                continue;
                            }
                            if ($latest === null || $ts > $latest) {
                                $latest = $ts;
                            }
                            if ($ts >= $cutoff24h) {
                                $seen[$ts] = true;
                            }
                        }
                    }
                    $timestamps = array_keys($seen);
                    sort($timestamps);
                    $byDevice[$device] = ['latest' => $latest, 'timestamps' => $timestamps];
                    $consecutiveErrors = 0;
                } catch (Throwable) {
                    $byDevice[$device] = ['latest' => null, 'timestamps' => []];
                    $consecutiveErrors++;
                }
            }
        }
        $cache[(int) $sensor['id']] = $byDevice[$device];
    }

    return $cache;
}

function health_sensor_rows(array $user): array
{
    $now = time();
    $liveBySensor = health_ews_live_data($now);
    $rows = [];
    foreach (list_sensors($user) as $sensor) {
        $dbLast = max((int) ($sensor['last_heartbeat_at'] ?? 0), (int) ($sensor['last_data_at'] ?? 0));
        $liveLast = (int) ($liveBySensor[(int) $sensor['id']]['latest'] ?? 0);
        $last = max($dbLast, $liveLast);
        if ($liveLast > $dbLast && $sensor['status'] === 'active') {
            $sensor['last_data_at'] = max((int) ($sensor['last_data_at'] ?? 0), $liveLast);
            $sensor['health'] = sensor_health($sensor, $now);
        }
        $interval = (int) $sensor['expected_interval_minutes'] * 60;
        $sensor['last_seen'] = $last > 0 ? $last : null;
        $sensor['overdue_seconds'] = $last > 0 && $sensor['health'] === 'delayed' ? $now - $last - $interval : 0;
        $rows[] = $sensor;
    }
    $order = ['delayed' => 0, 'unknown' => 1, 'maintenance' => 2, 'healthy' => 3, 'inactive' => 4];
    usort($rows, static fn(array $a, array $b): int => [$order[$a['health']], -$a['overdue_seconds']] <=> [$order[$b['health']], -$b['overdue_seconds']]);

    return $rows;
}

function health_service_checks(): array
{
    $checks = [];
    $path = dirname(__DIR__) . '/storage';
    $start = microtime(true);
    try {
        // Dibandingkan sebagai angka: PHP 8.0 mengembalikan "1" (string), PHP 8.1+ mengembalikan 1.
        $ok = (int) db()->query('SELECT 1')->fetchColumn() === 1;
        $latency = (int) round((microtime(true) - $start) * 1000);
        $checks[] = ['Database', $ok ? 'ok' : 'fail', $ok ? 'Terhubung, respons ' . $latency . ' ms.' : 'Query uji gagal.'];
        $version = (string) db()->query('SELECT VERSION()')->fetchColumn();
        $checks[] = ['Server database', 'ok', 'MySQL/MariaDB ' . $version . ', database ' . env_value('DB_DATABASE', 'db_ews') . '.'];
        $size = (float) db()->query(
            'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()'
        )->fetchColumn();
        $checks[] = ['Ukuran database', 'ok', round($size / 1048576, 2) . ' MB.'];
    } catch (Throwable) {
        $checks[] = ['Database', 'fail', 'Tidak dapat terhubung.'];
    }
    $checks[] = ['Penyimpanan', is_writable($path) ? 'ok' : 'fail', is_writable($path) ? 'Folder penyimpanan dapat ditulis.' : 'Folder penyimpanan tidak dapat ditulis.'];
    $free = @disk_free_space($path);
    $total = @disk_total_space($path);
    if ($free !== false && $total) {
        $pct = (int) round($free / $total * 100);
        $checks[] = ['Ruang disk', $pct < 5 ? 'fail' : ($pct < 15 ? 'warn' : 'ok'), $pct . '% kosong (' . round($free / 1073741824, 1) . ' GB).'];
    }
    $https = (($_SERVER['HTTPS'] ?? '') === 'on') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $checks[] = ['Koneksi aman (HTTPS)', $https ? 'ok' : 'warn', $https ? 'Permintaan memakai HTTPS.' : 'Permintaan ini tidak memakai HTTPS; wajib untuk produksi.'];
    $checks[] = ['Versi PHP', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'fail', PHP_VERSION];
    $extensions = ['pdo_mysql', 'mbstring', 'json', 'sodium'];
    $missing = array_filter($extensions, static fn(string $ext): bool => !extension_loaded($ext));
    $checks[] = ['Ekstensi PHP', $missing === [] ? 'ok' : 'fail', $missing === [] ? implode(', ', $extensions) . ' tersedia.' : 'Tidak ada: ' . implode(', ', $missing)];

    return $checks;
}

function health_ingest_stats(array $user): array
{
    $now = time();
    $liveBySensor = health_ews_live_data($now);
    $scopedSensors = $liveBySensor === [] ? [] : list_sensors($user);
    $rows = [];
    foreach ([['1 jam', 3600], ['24 jam', 86400]] as [$label, $seconds]) {
        $windowStart = $now - $seconds;
        $params = [$windowStart];
        $scope = ingest_scope_filter($user, $params);
        $statement = db()->prepare(
            'SELECT COUNT(*) AS total,
                    SUM(sensor_readings.status IN ("accepted", "late")) AS good,
                    MAX(sensor_readings.received_at) AS latest
             FROM sensor_readings JOIN sensors ON sensors.id = sensor_readings.sensor_id
             JOIN monitoring_locations ON monitoring_locations.id = sensors.location_id
             WHERE sensor_readings.received_at >= ? AND ' . $scope
        );
        $statement->execute($params);
        $row = $statement->fetch();
        $total = (int) $row['total'];
        $good = (int) $row['good'];
        $latest = $row['latest'] === null ? null : (int) $row['latest'];

        foreach ($scopedSensors as $sensor) {
            $live = $liveBySensor[(int) $sensor['id']] ?? null;
            if ($live === null || $live['timestamps'] === []) {
                continue;
            }
            $dbCutoff = (int) ($sensor['last_data_at'] ?? 0);
            foreach ($live['timestamps'] as $ts) {
                if ($ts >= $windowStart && $ts > $dbCutoff) {
                    $total++;
                    $good++;
                    if ($latest === null || $ts > $latest) {
                        $latest = $ts;
                    }
                }
            }
        }

        $rows[$label] = ['total' => $total, 'good' => $good, 'latest' => $latest];
    }

    return $rows;
}

function health_overview(array $sensors, array $checks): array
{
    $counts = array_fill_keys(array_keys(sensor_health_labels()), 0);
    foreach ($sensors as $sensor) {
        $counts[$sensor['health']]++;
    }
    $failed = count(array_filter($checks, static fn(array $c): bool => $c[1] === 'fail'));
    $warned = count(array_filter($checks, static fn(array $c): bool => $c[1] === 'warn'));
    $level = $failed > 0 || $counts['delayed'] > 0 ? 'bad' : ($warned > 0 || $counts['unknown'] > 0 ? 'warn' : 'ok');

    return ['counts' => $counts, 'level' => $level, 'failed' => $failed, 'warned' => $warned];
}

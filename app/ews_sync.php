<?php

declare(strict_types=1);

// Sinkronisasi pembacaan backend EWS ke sensor_readings agar tersimpan, masuk riwayat,
// dan dievaluasi aturan peringatan. Sensor yang ikut: lihat ews_sync_sensors().

const EWS_SYNC_DEFAULT_DAYS = 1;

// Nilai satu baris backend untuk satu parameter, dalam satuan sensor. $state menyimpan
// akumulasi hujan sebelumnya karena backend mengirim curah hujan kumulatif harian.
function ews_sync_value(string $parameterCode, string $sensorUnit, array $item, array &$state): ?float
{
    $ts = $item['_at']->getTimestamp();
    switch ($parameterCode) {
        case 'water_level':
        case 'tide_height':
            $mm = ews_api_height_mm($item);
            return $mm === null ? null : round(eval_convert_unit($mm, 'mm', $sensorUnit), 3);
        case 'wind_speed':
            return ews_api_number($item['kecepatan_angin'] ?? null);
        case 'rain_1h':
            $total = ews_api_number($item['curah_hujan'] ?? null);
            $prev = $state['rain'] ?? null;
            if ($total !== null) {
                $state['rain'] = ['total' => $total, 'ts' => $ts, 'date' => $item['tanggal'] ?? ''];
            }
            if ($total === null || $prev === null || $prev['date'] !== ($item['tanggal'] ?? '')) {
                return null;
            }
            $elapsed = $ts - $prev['ts'];
            if ($elapsed <= 0 || $elapsed > 900 || $total < $prev['total']) {
                return null;
            }
            $increment = $total - $prev['total'];
            // Sensor mm/jam menyimpan intensitas; sensor mm menyimpan tambahan hujan per interval.
            return str_contains($sensorUnit, '/jam')
                ? round($increment * 3600 / $elapsed, 2)
                : round($increment, 2);
        default:
            return null;
    }
}

// Sensor aktif yang datanya diambil dari backend, beserta ID perangkatnya (kolom device):
// sensor HTTP API dengan Endpoint terisi, atau sensor tanpa Endpoint dengan parameter yang
// didukung di lokasi yang cocok ke perangkat backend (kode/koordinat, lihat ews_location_devices).
function ews_sync_sensors(): array
{
    $byLocation = [];
    foreach (ews_location_devices() as $entry) {
        if ($entry['ews_id'] !== null) {
            $byLocation[$entry['location_id']] = $entry['ews_id'];
        }
    }

    $sensors = [];
    $rows = db()->query(
        "SELECT s.*, p.code AS parameter_code FROM sensors s
         JOIN parameters p ON p.id = s.parameter_id
         WHERE s.status = 'active'
           AND p.code IN ('water_level', 'tide_height', 'wind_speed', 'rain_1h')
         ORDER BY s.id"
    )->fetchAll();
    foreach ($rows as $sensor) {
        $endpoint = trim((string) $sensor['endpoint']);
        if ($sensor['protocol'] === 'http_api' && $endpoint !== '') {
            $device = ews_is_device_id($endpoint) ? $endpoint : null;
        } elseif ($endpoint === '') {
            $device = $byLocation[(int) $sensor['location_id']] ?? null;
        } else {
            $device = null; // sensor dengan endpoint lain (MQTT/dll.) tidak disentuh
        }
        if ($device !== null) {
            $sensors[] = $sensor + ['device' => $device];
        }
    }

    return $sensors;
}

// Mengambil data backend untuk semua sensor terpetakan dan menyimpan pembacaan yang belum ada.
function ews_sync_readings(?int $days = null): array
{
    $days = max(1, min(31, $days ?? (int) (env_value('EWS_SYNC_DAYS', (string) EWS_SYNC_DEFAULT_DAYS) ?? 1)));
    $tz = new DateTimeZone('Asia/Jakarta');
    $today = new DateTimeImmutable('today', $tz);
    $dates = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $dates[] = $today->modify("-$i day")->format('Y-m-d');
    }

    $summary = ['sensors' => 0, 'stored' => 0, 'skipped' => 0, 'by_status' => [], 'errors' => []];
    $lastStmt = db()->prepare(
        'SELECT MAX(source_ts) FROM sensor_readings WHERE sensor_id = ? AND status IN ("accepted", "late", "out_of_range")'
    );

    foreach (ews_sync_sensors() as $sensor) {
        $device = (string) $sensor['device'];
        $summary['sensors']++;
        try {
            $items = [];
            foreach ($dates as $date) {
                array_push($items, ...ews_api_rows_for_date($device, $date));
            }
        } catch (Throwable $error) {
            $summary['errors'][] = $sensor['code'] . ' (' . $device . '): ' . $error->getMessage();
            continue;
        }

        $lastStmt->execute([(int) $sensor['id']]);
        $lastTs = (int) ($lastStmt->fetchColumn() ?: 0);
        $state = [];
        foreach ($items as $item) {
            $value = ews_sync_value((string) $sensor['parameter_code'], (string) $sensor['unit'], $item, $state);
            $ts = $item['_at']->getTimestamp();
            if ($ts <= $lastTs) {
                continue;
            }
            if ($value === null) {
                $summary['skipped']++;
                continue;
            }
            $result = ingest_reading($sensor, $value, $ts, 'api');
            $summary['stored']++;
            $summary['by_status'][$result['status']] = ($summary['by_status'][$result['status']] ?? 0) + 1;
        }
    }

    if ($summary['stored'] > 0) {
        evaluate_alert_rules_safely();
    }

    return $summary;
}

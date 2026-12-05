<?php
declare(strict_types=1);

// Cek pemetaan lokasi aplikasi -> perangkat backend EWS di database server ini.
//   php bin/ews-devices.php           tampilkan pemetaan (tidak mengubah apa pun)
//   php bin/ews-devices.php --apply   simpan hasil pencocokan ke sensor lokasi tsb.
//                                     (protokol HTTP API, Endpoint = ID perangkat) agar permanen
// Lokasi dicocokkan lewat sensor HTTP API, kode lokasi, atau koordinat + jenis bahaya.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/ews_api.php';
require dirname(__DIR__) . '/app/ews_sync.php';

$apply = in_array('--apply', array_slice($argv, 1), true);
$map = ews_location_devices();
$used = [];
$unmatched = 0;

printf("%-34s %-14s %-10s %-10s %s\n", 'LOKASI', 'BAHAYA', 'PERANGKAT', 'VIA', 'JARAK');
foreach ($map as $entry) {
    if ($entry['ews_id'] === null) {
        $unmatched++;
    } else {
        $used[$entry['ews_id']][] = $entry['code'];
    }
    printf(
        "%-34s %-14s %-10s %-10s %s\n",
        mb_strimwidth($entry['code'], 0, 34),
        mb_strimwidth(implode(',', $entry['hazards']) ?: '-', 0, 14),
        $entry['ews_id'] ?? '-',
        $entry['via'] ?? 'TIDAK COCOK',
        $entry['distance_m'] === null ? '' : $entry['distance_m'] . ' m'
    );
}

$missing = array_diff(array_column(EWS_DEVICES, 0), array_keys($used));
echo PHP_EOL, 'Lokasi tanpa perangkat: ', $unmatched, PHP_EOL;
echo 'Perangkat backend tanpa lokasi: ', $missing === [] ? '-' : implode(', ', $missing), PHP_EOL;
foreach ($used as $device => $codes) {
    if (count($codes) > 1) {
        echo "PERINGATAN: $device dipakai beberapa lokasi: ", implode(', ', $codes), PHP_EOL;
    }
}

$sensors = ews_sync_sensors();
echo 'Sensor yang akan disinkronkan ke database: ', count($sensors), PHP_EOL;
$withSensor = array_unique(array_map(static fn(array $s): int => (int) $s['location_id'], $sensors));
foreach ($map as $entry) {
    if ($entry['ews_id'] !== null && !in_array($entry['location_id'], $withSensor, true)) {
        echo "  - {$entry['code']} cocok ke {$entry['ews_id']} tapi belum punya sensor aktif ",
            "(parameter water_level/tide_height/wind_speed/rain_1h); datanya tampil tapi tidak tersimpan.", PHP_EOL;
    }
}

if ($apply) {
    $stmt = db()->prepare(
        "UPDATE sensors SET protocol = 'http_api', endpoint = ?, updated_at = ?
         WHERE id = ? AND trim(endpoint) = ''"
    );
    $count = 0;
    foreach ($sensors as $sensor) {
        $stmt->execute([$sensor['device'], time(), (int) $sensor['id']]);
        $count += $stmt->rowCount();
    }
    echo PHP_EOL, "Disimpan: $count sensor diisi Endpoint perangkat backend.", PHP_EOL;
}

<?php
declare(strict_types=1);

// Hitung ulang prediksi 24 jam semua stasiun EWS (app/forecast.php), simpan ke cache dan ews_forecasts,
// lalu kirim peringatan dini dari prediksi (app/forecast_alerts.php: email, WhatsApp, push aplikasi).
// Jalankan tiap jam lewat cron:  5 * * * * php /path/ke/aplikasi/bin/forecast-ews.php
// Opsi: --type=tide|river|weather|tornado  hanya satu jenis EWS.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (['bootstrap', 'auth', 'locations', 'sensors', 'thresholds', 'evaluator', 'email_alerts', 'weather', 'river', 'tide', 'tornado', 'ews_access', 'field_access', 'mobile', 'forecast', 'forecast_alerts'] as $file) {
    require_once $root . '/app/' . $file . '.php';
}
set_time_limit(600);

$only = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--type=(weather|river|tide|tornado)$/', $arg, $match) === 1) {
        $only = $match[1];
    }
}

// Konteks administrator sistem: semua stasiun aktif tanpa batas wilayah.
$admin = db()->query("SELECT id, name, email, role, status FROM users WHERE role = 'system_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetch();
if ($admin === false) {
    fwrite(STDERR, "Tidak ada administrator aktif.\n");
    exit(1);
}

$results = [];
$summary = ['stations' => 0, 'errors' => [], 'levels' => [], 'at' => date(DATE_ATOM)];
foreach (array_keys(forecast_meta()) as $type) {
    if ($only !== null && $type !== $only) {
        continue;
    }
    foreach (ews_stations_for($admin, $type) as $station) {
        try {
            $result = forecast_get($type, $station, mobile_station_thresholds($type, $station), true);
            $results[] = $result;
            $summary['stations']++;
            $level = $result['summary']['level'] ?? 'tanpa_data';
            $summary['levels'][$level] = ($summary['levels'][$level] ?? 0) + 1;
        } catch (Throwable $error) {
            $summary['errors'][] = $type . ' ' . $station['code'] . ': ' . $error->getMessage();
        }
    }
}
// Satu jenis EWS saja (--type) tetap boleh memberi peringatan untuk jenis itu.
$summary['forecast_alerts'] = forecast_alert_run_safely($results);
echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;

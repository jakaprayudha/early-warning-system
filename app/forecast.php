<?php

declare(strict_types=1);

// Prediksi (forecasting) 24 jam ke depan untuk tiap stasiun EWS.
//
// Basis pengetahuan: seluruh pembacaan yang tersimpan di sensor_readings (dirata-rata per jam),
// digabung dengan prakiraan cuaca eksternal (Google Weather API bila GOOGLE_WEATHER_API_KEY diisi,
// selain itu Open-Meteo) dan model pasang surut laut Open-Meteo Marine.
//
// Model per jenis EWS (sederhana, dapat dijelaskan, tanpa pustaka tambahan):
//   tide     harmonik pasang surut (M2, K1, M4, O1, S2, N2 sesuai panjang data) atau model laut yang
//            dikalibrasi ke stasiun; dipilih lewat uji 12 jam terakhir.
//   river    respons tinggi muka air terhadap hujan (regresi dari riwayat) lalu disimulasikan
//            memakai prakiraan hujan di lokasi sungai.
//   weather  prakiraan hujan per jam dengan koreksi bias dari curah hujan terukur di stasiun.
//   tornado  prakiraan hembusan angin yang dikalibrasi ke anemometer stasiun.
// Setiap hasil disimpan di ews_forecasts (bila tabel ada) agar akurasi dapat dihitung terhadap data aktual.

const FORECAST_HORIZON_HOURS = 24;
const FORECAST_HISTORY_DAYS = 60;
const FORECAST_CACHE_SECONDS = 1800;

function forecast_meta(): array
{
    return [
        'weather' => ['parameter' => 'rain_1h', 'unit' => 'mm/jam', 'decimals' => 1, 'agg' => 'AVG', 'label' => 'Intensitas hujan'],
        'river' => ['parameter' => 'water_level', 'unit' => 'cm', 'decimals' => 1, 'agg' => 'AVG', 'label' => 'Tinggi muka air'],
        'tide' => ['parameter' => 'tide_height', 'unit' => 'm', 'decimals' => 2, 'agg' => 'AVG', 'label' => 'Tinggi pasang'],
        'tornado' => ['parameter' => 'wind_speed', 'unit' => 'km/jam', 'decimals' => 1, 'agg' => 'MAX', 'label' => 'Kecepatan angin'],
    ];
}

function forecast_level(float $value, array $thresholds): string
{
    $level = 'normal';
    foreach (['watch', 'alert', 'warning'] as $severity) {
        if (!isset($thresholds[$severity]['value'])) {
            continue;
        }
        $limit = (float) $thresholds[$severity]['value'];
        if (($thresholds[$severity]['op'] ?? '>=') === '>' ? $value > $limit : $value >= $limit) {
            $level = $severity;
        }
    }

    return $level;
}

function forecast_rank(string $level): int
{
    return ['normal' => 1, 'watch' => 2, 'alert' => 3, 'warning' => 4][$level] ?? 0;
}

function forecast_iso(int $ts): string
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format(DATE_ATOM);
}

// ---------------------------------------------------------------- data tersimpan

// Rata-rata (atau maksimum, untuk angin) per jam dari pembacaan sensor di lokasi stasiun, dalam satuan tampilan.
function forecast_hourly_observed(int $locationId, string $type, int $days = FORECAST_HISTORY_DAYS): array
{
    $meta = forecast_meta()[$type];
    $agg = $meta['agg'] === 'MAX' ? 'MAX' : 'AVG';
    $statement = db()->prepare(
        "SELECT FLOOR(r.source_ts / 3600) * 3600 AS hour_ts, $agg(r.value) AS value, s.unit
         FROM sensor_readings r
         JOIN sensors s ON s.id = r.sensor_id
         JOIN parameters p ON p.id = s.parameter_id
         WHERE s.location_id = ? AND p.code = ? AND r.status IN ('accepted', 'late') AND r.source_ts >= ?
         GROUP BY hour_ts, s.unit
         ORDER BY hour_ts"
    );
    $statement->execute([$locationId, $meta['parameter'], time() - $days * 86400]);
    $series = [];
    foreach ($statement->fetchAll() as $row) {
        $value = eval_convert_unit((float) $row['value'], (string) $row['unit'], $meta['unit']);
        $hour = (int) $row['hour_ts'];
        $series[$hour] = isset($series[$hour]) ? ($meta['agg'] === 'MAX' ? max($series[$hour], $value) : ($series[$hour] + $value) / 2) : $value;
    }
    ksort($series);

    return $series;
}

// Pembacaan terakhir (bukan rata-rata jam) sebagai titik awal prediksi.
function forecast_latest_observed(int $locationId, string $type): ?array
{
    $meta = forecast_meta()[$type];
    $statement = db()->prepare(
        "SELECT r.value, r.source_ts, s.unit FROM sensor_readings r
         JOIN sensors s ON s.id = r.sensor_id
         JOIN parameters p ON p.id = s.parameter_id
         WHERE s.location_id = ? AND p.code = ? AND r.status IN ('accepted', 'late')
         ORDER BY r.source_ts DESC LIMIT 1"
    );
    $statement->execute([$locationId, $meta['parameter']]);
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }

    return ['t' => (int) $row['source_ts'], 'v' => eval_convert_unit((float) $row['value'], (string) $row['unit'], $meta['unit'])];
}

// ---------------------------------------------------------------- sumber prakiraan eksternal

function forecast_cache_dir(): string
{
    $dir = dirname(__DIR__) . '/storage/cache/forecast';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    return $dir;
}

// GET JSON dengan cache berkas. Bila layanan gagal, cache lama tetap dipakai (lebih baik daripada kosong).
function forecast_http_json(string $url, int $ttl, string $label): ?array
{
    $file = forecast_cache_dir() . '/ext-' . hash('sha256', $url) . '.json';
    if (is_file($file) && filemtime($file) > time() - $ttl) {
        $cached = json_decode((string) file_get_contents($file), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $body = null;
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'EWS-Forecast/1.0',
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if (is_string($response) && $status >= 200 && $status < 300) {
            $body = $response;
        } else {
            error_log('[FORECAST] ' . $label . ' HTTP ' . $status);
        }
    }
    $data = $body === null ? null : json_decode($body, true);
    if (is_array($data)) {
        @file_put_contents($file, $body, LOCK_EX);

        return $data;
    }
    if (is_file($file)) {
        $cached = json_decode((string) file_get_contents($file), true);

        return is_array($cached) ? $cached : null;
    }

    return null;
}

// Prakiraan cuaca per jam (lalu + depan): [jam => [rain mm, prob %, wind km/jam, gust km/jam]].
function forecast_weather_series(float $lat, float $lng): array
{
    $key = trim((string) (env_value('GOOGLE_WEATHER_API_KEY') ?? ''));
    if ($key !== '') {
        $google = forecast_google_series($lat, $lng, $key);
        if ($google['hours'] !== []) {
            return $google;
        }
    }

    return forecast_openmeteo_series($lat, $lng);
}

function forecast_openmeteo_series(float $lat, float $lng): array
{
    $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
        'latitude' => round($lat, 3),
        'longitude' => round($lng, 3),
        'hourly' => 'precipitation,precipitation_probability,wind_speed_10m,wind_gusts_10m',
        'wind_speed_unit' => 'kmh',
        'timeformat' => 'unixtime',
        'timezone' => 'UTC',
        'past_days' => 7,
        'forecast_days' => 3,
    ]);
    $data = forecast_http_json($url, 3600, 'Open-Meteo');
    $hours = [];
    $hourly = $data['hourly'] ?? [];
    foreach (($hourly['time'] ?? []) as $i => $ts) {
        $hours[(int) $ts] = [
            'rain' => isset($hourly['precipitation'][$i]) ? (float) $hourly['precipitation'][$i] : null,
            'prob' => isset($hourly['precipitation_probability'][$i]) ? (float) $hourly['precipitation_probability'][$i] : null,
            'wind' => isset($hourly['wind_speed_10m'][$i]) ? (float) $hourly['wind_speed_10m'][$i] : null,
            'gust' => isset($hourly['wind_gusts_10m'][$i]) ? (float) $hourly['wind_gusts_10m'][$i] : null,
        ];
    }

    return ['source' => 'Open-Meteo', 'hours' => $hours];
}

// Google Maps Platform Weather API: riwayat 24 jam + prakiraan 72 jam (per halaman 24 jam).
function forecast_google_series(float $lat, float $lng, string $key): array
{
    $hours = [];
    $read = static function (array $items) use (&$hours): void {
        foreach ($items as $item) {
            $start = strtotime((string) ($item['interval']['startTime'] ?? ''));
            if ($start === false) {
                continue;
            }
            $hour = intdiv($start, 3600) * 3600;
            $hours[$hour] = [
                'rain' => isset($item['precipitation']['qpf']['quantity']) ? (float) $item['precipitation']['qpf']['quantity'] : null,
                'prob' => isset($item['precipitation']['probability']['percent']) ? (float) $item['precipitation']['probability']['percent'] : null,
                'wind' => isset($item['wind']['speed']['value']) ? (float) $item['wind']['speed']['value'] : null,
                'gust' => isset($item['wind']['gust']['value']) ? (float) $item['wind']['gust']['value'] : null,
            ];
        }
    };
    $base = ['key' => $key, 'location.latitude' => round($lat, 4), 'location.longitude' => round($lng, 4), 'unitsSystem' => 'METRIC', 'pageSize' => 24];
    $history = forecast_http_json('https://weather.googleapis.com/v1/history/hours:lookup?' . http_build_query($base + ['hours' => 24]), 3600, 'Google Weather (riwayat)');
    $read($history['historyHours'] ?? []);
    $token = '';
    for ($page = 0; $page < 3; $page++) {
        $data = forecast_http_json('https://weather.googleapis.com/v1/forecast/hours:lookup?' . http_build_query($base + ['hours' => 72] + ($token === '' ? [] : ['pageToken' => $token])), 3600, 'Google Weather');
        $read($data['forecastHours'] ?? []);
        $token = (string) ($data['nextPageToken'] ?? '');
        if ($token === '') {
            break;
        }
    }
    ksort($hours);

    return ['source' => 'Google Weather', 'hours' => $hours];
}

// Model tinggi muka laut (pasang surut astronomis) Open-Meteo Marine, meter terhadap MSL.
function forecast_marine_series(float $lat, float $lng): array
{
    $url = 'https://marine-api.open-meteo.com/v1/marine?' . http_build_query([
        'latitude' => round($lat, 3),
        'longitude' => round($lng, 3),
        'hourly' => 'sea_level_height_msl',
        'timeformat' => 'unixtime',
        'timezone' => 'UTC',
        'past_days' => 30,
        'forecast_days' => 3,
    ]);
    $data = forecast_http_json($url, 3 * 3600, 'Open-Meteo Marine');
    $series = [];
    foreach (($data['hourly']['time'] ?? []) as $i => $ts) {
        $value = $data['hourly']['sea_level_height_msl'][$i] ?? null;
        if (is_numeric($value)) {
            $series[(int) $ts] = (float) $value;
        }
    }

    return $series;
}

// ---------------------------------------------------------------- statistik

// Kuadrat terkecil (ridge) lewat persamaan normal dan eliminasi Gauss; null bila singular.
function forecast_solve(array $rows, array $targets, float $ridge = 1e-6): ?array
{
    $k = count($rows[0] ?? []);
    if ($k === 0 || count($rows) < $k) {
        return null;
    }
    $a = array_fill(0, $k, array_fill(0, $k + 1, 0.0));
    foreach ($rows as $n => $row) {
        for ($i = 0; $i < $k; $i++) {
            for ($j = 0; $j < $k; $j++) {
                $a[$i][$j] += $row[$i] * $row[$j];
            }
            $a[$i][$k] += $row[$i] * $targets[$n];
        }
    }
    for ($i = 0; $i < $k; $i++) {
        $a[$i][$i] += $ridge;
    }
    for ($col = 0; $col < $k; $col++) {
        $pivot = $col;
        for ($r = $col + 1; $r < $k; $r++) {
            if (abs($a[$r][$col]) > abs($a[$pivot][$col])) {
                $pivot = $r;
            }
        }
        if (abs($a[$pivot][$col]) < 1e-12) {
            return null;
        }
        [$a[$col], $a[$pivot]] = [$a[$pivot], $a[$col]];
        for ($r = 0; $r < $k; $r++) {
            if ($r === $col) {
                continue;
            }
            $factor = $a[$r][$col] / $a[$col][$col];
            for ($c = $col; $c <= $k; $c++) {
                $a[$r][$c] -= $factor * $a[$col][$c];
            }
        }
    }
    $beta = [];
    for ($i = 0; $i < $k; $i++) {
        $beta[] = $a[$i][$k] / $a[$i][$i];
    }

    return $beta;
}

function forecast_rmse(array $errors): float
{
    if ($errors === []) {
        return 0.0;
    }
    $sum = 0.0;
    foreach ($errors as $error) {
        $sum += $error * $error;
    }

    return sqrt($sum / count($errors));
}

function forecast_percentile(array $values, float $p): float
{
    if ($values === []) {
        return 0.0;
    }
    sort($values);

    return (float) $values[(int) floor(($p / 100) * (count($values) - 1))];
}

// Jam-jam yang diprediksi: mulai jam penuh berikutnya.
function forecast_target_hours(): array
{
    $start = (intdiv(time(), 3600) + 1) * 3600;
    $hours = [];
    for ($h = 0; $h < FORECAST_HORIZON_HOURS; $h++) {
        $hours[] = $start + $h * 3600;
    }

    return $hours;
}

// ---------------------------------------------------------------- model pasang surut

const FORECAST_TIDE_CONSTITUENTS = [
    // nama => [periode jam, panjang data minimal (jam) agar terpisah dari konstituen tetangga]
    'M2' => [12.4206012, 24],
    'K1' => [23.93447213, 24],
    'M4' => [6.210300601, 24],
    'O1' => [25.81933871, 330],
    'S2' => [12.0, 356],
    'N2' => [12.65834751, 663],
];

function forecast_tide_harmonic_fit(array $obs): ?array
{
    if (count($obs) < 20) {
        return null;
    }
    $times = array_keys($obs);
    $span = (end($times) - $times[0]) / 3600;
    $names = array_keys(array_filter(FORECAST_TIDE_CONSTITUENTS, static fn(array $c): bool => $span >= $c[1]));
    if ($names === [] || count($obs) < 2 * count($names) + 8) {
        return null;
    }
    $ref = end($times);
    $design = static function (int $ts) use ($names, $ref): array {
        $t = ($ts - $ref) / 3600;
        $row = [1.0];
        foreach ($names as $name) {
            $w = 2 * M_PI / FORECAST_TIDE_CONSTITUENTS[$name][0];
            $row[] = cos($w * $t);
            $row[] = sin($w * $t);
        }

        return $row;
    };
    $rows = [];
    $targets = [];
    foreach ($obs as $ts => $value) {
        $rows[] = $design($ts);
        $targets[] = $value;
    }
    $beta = forecast_solve($rows, $targets, 1e-6);
    if ($beta === null) {
        return null;
    }
    $predict = static function (int $ts) use ($design, $beta): float {
        $sum = 0.0;
        foreach ($design($ts) as $i => $x) {
            $sum += $beta[$i] * $x;
        }

        return $sum;
    };

    return ['predict' => $predict, 'label' => 'Harmonik pasang surut (' . implode(', ', $names) . ')'];
}

// Model laut eksternal dikalibrasi ke stasiun: obs ≈ a·laut(t + geser) + b, geser −3…+3 jam.
function forecast_tide_marine_fit(array $obs, array $marine): ?array
{
    if (count($marine) < 24) {
        return null;
    }
    $best = null;
    for ($lag = -3; $lag <= 3; $lag++) {
        $rows = [];
        $targets = [];
        foreach ($obs as $ts => $value) {
            $m = $marine[$ts + $lag * 3600] ?? null;
            if ($m !== null) {
                $rows[] = [$m, 1.0];
                $targets[] = $value;
            }
        }
        if (count($rows) < 12) {
            continue;
        }
        $beta = forecast_solve($rows, $targets, 1e-6);
        if ($beta === null || $beta[0] < 0.2 || $beta[0] > 5) {
            continue;
        }
        $errors = [];
        foreach ($rows as $i => $row) {
            $errors[] = $targets[$i] - ($beta[0] * $row[0] + $beta[1]);
        }
        $rmse = forecast_rmse($errors);
        if ($best === null || $rmse < $best['rmse']) {
            $best = ['a' => $beta[0], 'b' => $beta[1], 'lag' => $lag, 'rmse' => $rmse];
        }
    }
    if ($best === null) {
        return null;
    }
    $predict = static function (int $ts) use ($best, $marine): ?float {
        $m = $marine[$ts + $best['lag'] * 3600] ?? null;

        return $m === null ? null : $best['a'] * $m + $best['b'];
    };

    return ['predict' => $predict, 'label' => 'Model pasang surut laut (Open-Meteo Marine) dikalibrasi ke stasiun'];
}

function forecast_model_tide(array $station, array $obs, ?array $latest): array
{
    $marine = $station['lat'] !== null ? forecast_marine_series((float) $station['lat'], (float) $station['lng']) : [];
    $builders = [
        'harmonic' => static fn(array $data): ?array => forecast_tide_harmonic_fit($data),
        'marine' => static fn(array $data): ?array => forecast_tide_marine_fit($data, $marine),
    ];
    // Pilih model dengan galat terkecil pada 12 jam terakhir yang tidak ikut dilatih.
    $scores = [];
    if (count($obs) >= 48) {
        $train = array_slice($obs, 0, -12, true);
        $test = array_slice($obs, -12, null, true);
        foreach ($builders as $name => $build) {
            $fit = $build($train);
            if ($fit === null) {
                continue;
            }
            $errors = [];
            foreach ($test as $ts => $value) {
                $p = ($fit['predict'])($ts);
                if ($p !== null) {
                    $errors[] = $value - $p;
                }
            }
            if (count($errors) >= 6) {
                $scores[$name] = forecast_rmse($errors);
            }
        }
    }
    $order = $scores !== [] ? array_keys($scores) : ['marine', 'harmonic'];
    if ($scores !== []) {
        asort($scores);
        $order = array_keys($scores);
    }
    $chosen = null;
    $name = null;
    foreach ($order as $candidate) {
        $chosen = $builders[$candidate]($obs);
        if ($chosen !== null) {
            $name = $candidate;
            break;
        }
    }
    if ($chosen === null) {
        return forecast_model_persistence($obs, $latest, 0.05);
    }
    $errors = [];
    foreach ($obs as $ts => $value) {
        $p = ($chosen['predict'])($ts);
        if ($p !== null) {
            $errors[] = $value - $p;
        }
    }
    $rmse = max($scores[$name] ?? forecast_rmse($errors), 0.02);
    // Koreksi gelombang/surge: selisih 3 jam terakhir diteruskan dan meluruh (12 jam).
    $recent = array_slice($errors, -3);
    $offset = $recent === [] ? 0.0 : array_sum($recent) / count($recent);
    $points = [];
    foreach (forecast_target_hours() as $i => $ts) {
        $p = ($chosen['predict'])($ts);
        if ($p === null) {
            continue;
        }
        $v = $p + $offset * exp(-($i + 1) / 12);
        $points[] = ['t' => $ts, 'v' => $v, 'lo' => $v - 1.64 * $rmse, 'hi' => $v + 1.64 * $rmse];
    }

    return [
        'name' => $chosen['label'],
        'kind' => $name,
        'rmse' => $rmse,
        'points' => $points,
        'basis' => count($obs) . ' jam data stasiun' . ($name === 'marine' ? ' + model laut' : ''),
    ];
}

// ---------------------------------------------------------------- model sungai

function forecast_rain_window(array $rain, int $ts, int $from, int $to): float
{
    $sum = 0.0;
    for ($h = $from; $h <= $to; $h++) {
        $sum += (float) ($rain[$ts - $h * 3600] ?? 0.0);
    }

    return $sum;
}

function forecast_model_river(array $station, array $obs, ?array $latest, array $weather): array
{
    if ($latest === null) {
        return forecast_model_persistence($obs, $latest, 2.0);
    }
    $rain = [];
    foreach ($weather['hours'] as $ts => $hour) {
        if ($hour['rain'] !== null) {
            $rain[$ts] = $hour['rain'];
        }
    }
    $base = forecast_percentile(array_values($obs), 10);
    $features = static fn(float $level, int $ts): array => [
        $level - $base,
        forecast_rain_window($rain, $ts, 0, 1),
        forecast_rain_window($rain, $ts, 2, 5),
        forecast_rain_window($rain, $ts, 6, 11),
        1.0,
    ];
    $rows = [];
    $targets = [];
    $rainSeen = 0.0;
    foreach ($obs as $ts => $level) {
        if (!isset($obs[$ts + 3600])) {
            continue;
        }
        $row = $features($level, $ts);
        $rows[] = $row;
        $targets[] = $obs[$ts + 3600] - $level;
        $rainSeen += $row[1];
    }
    $learned = count($rows) >= 24;
    $beta = $learned ? forecast_solve($rows, $targets, 0.05 * count($rows)) : null;
    if ($beta === null) {
        $beta = [-0.03, 0.0, 0.0, 0.0, 0.0];
        $learned = false;
    }
    // Batas fisik: air surut menuju aliran dasar, hujan hanya menaikkan.
    $beta[0] = max(-0.5, min(0.0, $beta[0]));
    for ($i = 1; $i <= 3; $i++) {
        $beta[$i] = max(0.0, min(5.0, $beta[$i]));
    }
    $beta[4] = max(-0.5, min(0.5, $beta[4]));
    $errors = [];
    foreach ($rows as $n => $row) {
        $step = 0.0;
        foreach ($row as $i => $x) {
            $step += $beta[$i] * $x;
        }
        $errors[] = $targets[$n] - $step;
    }
    $rmse = max(forecast_rmse($errors), 0.5);

    $level = (float) $latest['v'];
    $ts = intdiv((int) $latest['t'], 3600) * 3600;
    $targetsHours = forecast_target_hours();
    $last = end($targetsHours);
    $points = [];
    $step = 0;
    while ($ts < $last) {
        $delta = 0.0;
        foreach ($features($level, $ts) as $i => $x) {
            $delta += $beta[$i] * $x;
        }
        $level = max(0.0, $level + $delta);
        $ts += 3600;
        $step++;
        if ($ts >= $targetsHours[0]) {
            $band = 1.64 * $rmse * sqrt($step);
            $points[] = ['t' => $ts, 'v' => $level, 'lo' => max(0.0, $level - $band), 'hi' => $level + $band];
        }
    }

    return [
        'name' => $learned && $rainSeen >= 1 ? 'Respons sungai terhadap hujan (dipelajari dari riwayat)' : 'Resesi aliran + hujan (respons hujan belum cukup data)',
        'kind' => 'river',
        'rmse' => $rmse,
        'points' => $points,
        'basis' => count($obs) . ' jam data stasiun + prakiraan hujan ' . $weather['source'],
    ];
}

// ---------------------------------------------------------------- model cuaca & angin

function forecast_model_weather(array $obs, array $weather): array
{
    $now = time();
    $sumObs = 0.0;
    $sumModel = 0.0;
    $pairs = [];
    foreach ($weather['hours'] as $ts => $hour) {
        if ($ts >= $now || $hour['rain'] === null || !isset($obs[$ts])) {
            continue;
        }
        $sumObs += $obs[$ts];
        $sumModel += $hour['rain'];
        $pairs[] = [$obs[$ts], $hour['rain']];
    }
    $factor = count($pairs) >= 24 && $sumModel >= 2 ? max(0.25, min(4.0, $sumObs / $sumModel)) : 1.0;
    $errors = array_map(static fn(array $p): float => $p[0] - $factor * $p[1], $pairs);
    $rmse = max(forecast_rmse($errors), 0.5);
    $points = [];
    foreach (forecast_target_hours() as $ts) {
        $hour = $weather['hours'][$ts] ?? null;
        if ($hour === null || $hour['rain'] === null) {
            continue;
        }
        $v = max(0.0, $hour['rain'] * $factor);
        $points[] = ['t' => $ts, 'v' => $v, 'lo' => max(0.0, $v - 1.64 * $rmse), 'hi' => $v + 1.64 * $rmse, 'prob' => $hour['prob']];
    }

    return [
        'name' => 'Prakiraan hujan ' . $weather['source'] . ($factor !== 1.0 ? ' dikoreksi data stasiun (×' . number_format($factor, 2, ',', '.') . ')' : ''),
        'kind' => 'weather',
        'rmse' => $rmse,
        'points' => $points,
        'basis' => count($pairs) . ' jam pembanding prakiraan vs terukur',
    ];
}

function forecast_model_tornado(array $obs, array $weather): array
{
    $now = time();
    $rows = [];
    $targets = [];
    foreach ($weather['hours'] as $ts => $hour) {
        $model = $hour['gust'] ?? $hour['wind'];
        if ($ts >= $now || $model === null || !isset($obs[$ts])) {
            continue;
        }
        $rows[] = [$model, 1.0];
        $targets[] = $obs[$ts];
    }
    $a = 1.0;
    $b = 0.0;
    $calibrated = false;
    if (count($rows) >= 12) {
        $beta = forecast_solve($rows, $targets, 1e-3);
        if ($beta !== null) {
            $a = max(0.1, min(3.0, $beta[0]));
            $b = max(-20.0, min(20.0, $beta[1]));
            $calibrated = true;
        }
    }
    $errors = [];
    foreach ($rows as $i => $row) {
        $errors[] = $targets[$i] - max(0.0, $a * $row[0] + $b);
    }
    $rmse = max(forecast_rmse($errors), 1.5);
    $points = [];
    foreach (forecast_target_hours() as $ts) {
        $hour = $weather['hours'][$ts] ?? null;
        $model = $hour === null ? null : ($hour['gust'] ?? $hour['wind']);
        if ($model === null) {
            continue;
        }
        $v = max(0.0, $a * $model + $b);
        $points[] = ['t' => $ts, 'v' => $v, 'lo' => max(0.0, $v - 1.64 * $rmse), 'hi' => $v + 1.64 * $rmse];
    }

    return [
        'name' => 'Prakiraan hembusan angin ' . $weather['source'] . ($calibrated ? ' dikalibrasi ke anemometer stasiun' : ' (belum dikalibrasi)'),
        'kind' => 'tornado',
        'rmse' => $rmse,
        'points' => $points,
        'basis' => count($rows) . ' jam pembanding prakiraan vs terukur',
    ];
}

function forecast_model_persistence(array $obs, ?array $latest, float $minSpread): array
{
    $points = [];
    if ($latest !== null) {
        $values = array_values(array_slice($obs, -24));
        $spread = max($minSpread, $values === [] ? 0.0 : (max($values) - min($values)) / 2);
        foreach (forecast_target_hours() as $i => $ts) {
            $band = $spread * min(1.0, sqrt(($i + 1) / 6));
            $points[] = ['t' => $ts, 'v' => (float) $latest['v'], 'lo' => (float) $latest['v'] - $band, 'hi' => (float) $latest['v'] + $band];
        }
    }

    return [
        'name' => 'Persistensi (data riwayat belum cukup untuk model)',
        'kind' => 'persistence',
        'rmse' => $minSpread,
        'points' => $points,
        'basis' => count($obs) . ' jam data stasiun',
    ];
}

// ---------------------------------------------------------------- hasil per stasiun

function forecast_build(string $type, array $station, array $thresholds): array
{
    $meta = forecast_meta()[$type];
    $locationId = (int) $station['id'];
    $obs = forecast_hourly_observed($locationId, $type);
    $latest = forecast_latest_observed($locationId, $type);
    $hasCoords = is_numeric($station['latitude'] ?? null) && is_numeric($station['longitude'] ?? null);
    $coords = ['lat' => $hasCoords ? (float) $station['latitude'] : null, 'lng' => $hasCoords ? (float) $station['longitude'] : null];
    $weather = $hasCoords && $type !== 'tide' ? forecast_weather_series($coords['lat'], $coords['lng']) : ['source' => '—', 'hours' => []];
    $model = match ($type) {
        'tide' => forecast_model_tide($coords, $obs, $latest),
        'river' => forecast_model_river($coords, $obs, $latest, $weather),
        'weather' => $weather['hours'] === [] ? forecast_model_persistence($obs, $latest, 0.5) : forecast_model_weather($obs, $weather),
        'tornado' => $weather['hours'] === [] ? forecast_model_persistence($obs, $latest, 2.0) : forecast_model_tornado($obs, $weather),
    };

    $decimals = $meta['decimals'];
    $points = [];
    $peak = null;
    $first = [];
    $maxLevel = 'normal';
    foreach ($model['points'] as $point) {
        $level = forecast_level($point['v'], $thresholds);
        $entry = [
            't' => forecast_iso($point['t']),
            'v' => round($point['v'], $decimals + 1),
            'lo' => round($point['lo'], $decimals + 1),
            'hi' => round($point['hi'], $decimals + 1),
            'level' => $level,
        ];
        if (isset($point['prob'])) {
            $entry['prob'] = $point['prob'] === null ? null : (int) round($point['prob']);
        }
        $points[] = $entry;
        if ($peak === null || $point['v'] > $peak['v']) {
            $peak = $entry;
        }
        if (forecast_rank($level) >= 2 && !isset($first[$level])) {
            $first[$level] = $entry['t'];
        }
        if (forecast_rank($level) > forecast_rank($maxLevel)) {
            $maxLevel = $level;
        }
    }
    $notes = [];
    if ($type === 'river' || $type === 'weather') {
        $total = 0.0;
        $prob = 0.0;
        foreach (forecast_target_hours() as $ts) {
            $total += (float) ($weather['hours'][$ts]['rain'] ?? 0);
            $prob = max($prob, (float) ($weather['hours'][$ts]['prob'] ?? 0));
        }
        if ($weather['hours'] !== []) {
            $notes[] = 'Prakiraan hujan 24 jam di lokasi: ' . number_format($total, 1, ',', '.') . ' mm (peluang maks. ' . (int) round($prob) . '%) · ' . $weather['source'];
        }
    }
    if ($latest !== null && $latest['t'] < time() - 3 * 3600) {
        $notes[] = 'Data stasiun terakhir ' . forecast_iso((int) $latest['t']) . ' — prediksi kurang andal sampai data kembali masuk.';
    }
    $observed = [];
    foreach (array_slice($obs, -24, null, true) as $ts => $value) {
        $observed[] = ['t' => forecast_iso($ts), 'v' => round($value, $decimals + 1)];
    }
    $obsTimes = array_keys($obs);

    $result = [
        'type' => $type,
        'code' => (string) $station['code'],
        'name' => (string) $station['name'],
        'unit' => $meta['unit'],
        'label' => $meta['label'],
        'decimals' => $decimals,
        'generated_at' => forecast_iso(time()),
        'horizon_hours' => FORECAST_HORIZON_HOURS,
        'thresholds' => $thresholds,
        'model' => [
            'name' => $model['name'],
            'kind' => $model['kind'],
            'basis' => $model['basis'],
            'history_days' => $obsTimes === [] ? 0 : round((end($obsTimes) - $obsTimes[0]) / 86400, 1),
            'rmse' => round($model['rmse'], $decimals + 1),
        ],
        'latest' => $latest === null ? null : ['t' => forecast_iso((int) $latest['t']), 'v' => round((float) $latest['v'], $decimals + 1)],
        'observed' => $observed,
        'points' => $points,
        'summary' => [
            'level' => $points === [] ? null : $maxLevel,
            'peak' => $peak,
            'first' => $first,
        ],
        'notes' => $notes,
        'skill' => null,
    ];
    $result['skill'] = forecast_skill($type, (string) $station['code'], $obs, $decimals);
    forecast_store($result);

    return $result;
}

function forecast_cache_file(string $type, string $code): string
{
    return forecast_cache_dir() . '/st-' . $type . '-' . hash('sha256', $code) . '.json';
}

// Hasil dari cache (≤ 30 menit) atau dihitung ulang.
function forecast_get(string $type, array $station, array $thresholds, bool $refresh = false): array
{
    $file = forecast_cache_file($type, (string) $station['code']);
    if (!$refresh && is_file($file) && filemtime($file) > time() - FORECAST_CACHE_SECONDS) {
        $cached = json_decode((string) file_get_contents($file), true);
        if (is_array($cached) && (array) ($cached['thresholds'] ?? []) == $thresholds) {
            return forecast_normalize($cached);
        }
    }
    $result = forecast_build($type, $station, $thresholds);
    @file_put_contents($file, json_encode(forecast_normalize($result), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

    return forecast_normalize($result);
}

// Hasil prediksi dari cache saja (tanpa menghitung ulang atau memanggil API luar), untuk halaman
// publik dan ringkasan harian; null bila belum ada atau lebih tua dari $maxAge detik.
function forecast_cached(string $type, string $code, int $maxAge): ?array
{
    $file = forecast_cache_file($type, $code);
    if (!is_file($file) || filemtime($file) < time() - $maxAge) {
        return null;
    }
    $cached = json_decode((string) file_get_contents($file), true);

    return is_array($cached) && isset($cached['points'], $cached['summary']) ? $cached : null;
}

// Peta (bukan daftar) di JSON meskipun kosong.
function forecast_normalize(array $result): array
{
    $result['summary']['first'] = (object) (array) $result['summary']['first'];
    $result['thresholds'] = (object) (array) $result['thresholds'];

    return $result;
}

// ---------------------------------------------------------------- penyimpanan & akurasi

// Simpan satu putaran prediksi per jam (abaikan bila tabel ews_forecasts belum dibuat).
function forecast_store(array $result): void
{
    if ($result['points'] === []) {
        return;
    }
    $issued = intdiv(time(), 3600) * 3600;
    try {
        $statement = db()->prepare(
            'INSERT IGNORE INTO ews_forecasts (ews_type, station_code, issued_at, target_at, value, lower_value, upper_value, model)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($result['points'] as $point) {
            $statement->execute([
                $result['type'], $result['code'], $issued, strtotime($point['t']),
                $point['v'], $point['lo'], $point['hi'], $result['model']['kind'],
            ]);
        }
        if (random_int(1, 50) === 1) {
            db()->prepare('DELETE FROM ews_forecasts WHERE issued_at < ?')->execute([time() - 45 * 86400]);
        }
    } catch (PDOException) {
        // tabel belum dimigrasikan: prediksi tetap tampil tanpa riwayat akurasi
    }
}

// Rata-rata selisih absolut prediksi lama vs data aktual 7 hari terakhir (lead 1–6 jam dan 7–24 jam).
function forecast_skill(string $type, string $code, array $obs, int $decimals): ?array
{
    try {
        $statement = db()->prepare(
            'SELECT issued_at, target_at, value FROM ews_forecasts
             WHERE ews_type = ? AND station_code = ? AND target_at BETWEEN ? AND ?'
        );
        $statement->execute([$type, $code, time() - 7 * 86400, time() - 3600]);
        $rows = $statement->fetchAll();
    } catch (PDOException) {
        return null;
    }
    $short = [];
    $long = [];
    foreach ($rows as $row) {
        $actual = $obs[(int) $row['target_at']] ?? null;
        if ($actual === null) {
            continue;
        }
        $lead = ((int) $row['target_at'] - (int) $row['issued_at']) / 3600;
        $error = abs($actual - (float) $row['value']);
        if ($lead <= 6) {
            $short[] = $error;
        } else {
            $long[] = $error;
        }
    }
    if ($short === [] && $long === []) {
        return null;
    }

    return [
        'mae_short' => $short === [] ? null : round(array_sum($short) / count($short), $decimals + 1),
        'mae_long' => $long === [] ? null : round(array_sum($long) / count($long), $decimals + 1),
        'samples' => count($short) + count($long),
    ];
}

// ---------------------------------------------------------------- akses pengguna

// Stasiun yang boleh dilihat pengguna untuk satu jenis EWS, beserta ambang dalam satuan tampilan.
function forecast_station_for(array $user, string $type, string $code): ?array
{
    if (!isset(forecast_meta()[$type]) || !user_can_view_ews($user, $type)) {
        return null;
    }
    foreach (ews_stations_for($user, $type) as $station) {
        if ((string) $station['code'] === $code) {
            return $station;
        }
    }

    return null;
}

// Stasiun yang diprediksi mencapai Waspada atau lebih, hanya dari cache (tanpa menghitung model),
// untuk kartu ringkasan & halaman monitoring. Urut level tertinggi lalu jam mulai paling awal.
function forecast_cached_risk_for(array $user, int $maxAge = 3 * 3600): array
{
    $items = [];
    foreach (array_keys(forecast_meta()) as $type) {
        if (!user_can_view_ews($user, $type)) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            $cached = forecast_cached($type, (string) $station['code'], $maxAge);
            $level = (string) ($cached['summary']['level'] ?? 'normal');
            if ($cached === null || forecast_rank($level) < forecast_rank('watch')) {
                continue;
            }
            $first = (array) ($cached['summary']['first'] ?? []);
            $items[] = [
                'type' => $type,
                'code' => (string) $station['code'],
                'name' => (string) $station['name'],
                'level' => $level,
                'first' => isset($first['watch']) ? (string) $first['watch'] : null,
            ];
        }
    }
    usort($items, static fn(array $a, array $b): int => forecast_rank($b['level']) <=> forecast_rank($a['level']) ?: strcmp($a['first'] ?? 'z', $b['first'] ?? 'z'));

    return $items;
}

// Ringkasan prediksi semua stasiun yang boleh dilihat pengguna (tanpa deret titik).
function forecast_summary_for(array $user): array
{
    $items = [];
    foreach (array_keys(forecast_meta()) as $type) {
        if (!user_can_view_ews($user, $type)) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            try {
                $result = forecast_get($type, $station, mobile_station_thresholds($type, $station));
            } catch (Throwable $error) {
                error_log('[FORECAST] ' . $type . ' ' . $station['code'] . ': ' . $error->getMessage());
                continue;
            }
            $items[] = [
                'type' => $type,
                'code' => $result['code'],
                'name' => $result['name'],
                'unit' => $result['unit'],
                'decimals' => $result['decimals'],
                'level' => $result['summary']['level'],
                'peak' => $result['summary']['peak'],
                'first' => (object) (array) $result['summary']['first'],
                'model' => $result['model']['kind'],
                'generated_at' => $result['generated_at'],
            ];
        }
    }

    return $items;
}

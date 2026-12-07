<?php

declare(strict_types=1);

// Halaman status publik (?page=status, tanpa login): status terkini semua stasiun EWS aktif,
// prediksi 24 jam (hanya dari cache prediksi, tidak pernah memicu perhitungan atau API luar),
// dan peta. Bisa disematkan di situs lain lewat ?page=status&embed=1 (opsional &type=river).
// Hanya data publik: nama stasiun, wilayah, koordinat dibulatkan (±100 m), nilai, level, ambang.
// Matikan dengan PUBLIC_STATUS_PAGE=0 di .env.

const PUBLIC_STATUS_TTL = 60;
const PUBLIC_STATUS_FORECAST_MAX_AGE = 3 * 3600;
const PUBLIC_STATUS_STALE_SECONDS = 3 * 3600;

function public_status_enabled(): bool
{
    $value = strtolower(trim((string) (env_value('PUBLIC_STATUS_PAGE') ?? '1')));

    return !in_array($value, ['0', 'false', 'off', 'no'], true);
}

function public_status_cache_file(): string
{
    return forecast_cache_dir() . '/public-status.json';
}

// Ringkasan semua stasiun (dibuat ulang paling sering tiap PUBLIC_STATUS_TTL detik).
function public_status_snapshot(): array
{
    $file = public_status_cache_file();
    if (is_file($file) && filemtime($file) > time() - PUBLIC_STATUS_TTL) {
        $cached = json_decode((string) file_get_contents($file), true);
        if (is_array($cached) && isset($cached['stations'])) {
            return $cached;
        }
    }
    $snapshot = public_status_build();
    @file_put_contents($file, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

    return $snapshot;
}

function public_status_build(): array
{
    $now = time();
    $stations = [];
    // Konteks administrator sistem (seperti cron prediksi): semua stasiun aktif tanpa batas wilayah.
    $admin = db()->query("SELECT id, name, email, role, status FROM users WHERE role = 'system_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetch();
    if ($admin !== false) {
        foreach (forecast_meta() as $type => $meta) {
            foreach (ews_stations_for($admin, $type) as $station) {
                try {
                    $stations[] = public_status_station($type, $meta, $station, $now);
                } catch (Throwable $error) {
                    error_log('[STATUS] ' . $type . ' ' . ($station['code'] ?? '?') . ': ' . $error->getMessage());
                }
            }
        }
    }

    return ['generated_at' => $now, 'stations' => $stations];
}

function public_status_station(string $type, array $meta, array $station, int $now): array
{
    $thresholds = mobile_station_thresholds($type, $station);
    $latest = forecast_latest_observed((int) $station['id'], $type);
    $fresh = $latest !== null && $latest['t'] >= $now - PUBLIC_STATUS_STALE_SECONDS;
    $decimals = (int) $meta['decimals'];
    $forecast = null;
    $cached = forecast_cached($type, (string) $station['code'], PUBLIC_STATUS_FORECAST_MAX_AGE);
    if ($cached !== null && $cached['points'] !== []) {
        $points = [];
        foreach ($cached['points'] as $point) {
            $points[] = [strtotime((string) $point['t']), round((float) $point['v'], $decimals + 1)];
        }
        $peak = (array) ($cached['summary']['peak'] ?? []);
        $first = (array) ($cached['summary']['first'] ?? []);
        $forecast = [
            'level' => (string) ($cached['summary']['level'] ?? 'normal'),
            'peak_v' => isset($peak['v']) ? (float) $peak['v'] : null,
            'peak_t' => isset($peak['t']) ? strtotime((string) $peak['t']) : null,
            'first' => array_map(static fn(mixed $t): int => (int) strtotime((string) $t), $first),
            'points' => $points,
        ];
    }
    $lat = is_numeric($station['latitude'] ?? null) ? round((float) $station['latitude'], 3) : null;
    $lng = is_numeric($station['longitude'] ?? null) ? round((float) $station['longitude'], 3) : null;

    return [
        'type' => $type,
        'name' => (string) $station['name'],
        // Hanya bagian wilayah terakhir (mis. kecamatan) dari label "Provinsi › Kabupaten › Kecamatan".
        'region' => trim((string) preg_replace('/^.*›/u', '', (string) ($station['region_label'] ?? $station['region_name'] ?? ''))),
        'lat' => $lat,
        'lng' => $lng,
        'unit' => (string) $meta['unit'],
        'label' => (string) $meta['label'],
        'decimals' => $decimals,
        'value' => $latest === null ? null : round((float) $latest['v'], $decimals),
        'at' => $latest === null ? null : (int) $latest['t'],
        'level' => $fresh ? forecast_level((float) $latest['v'], $thresholds) : 'offline',
        'thresholds' => array_map(static fn(array $t): float => (float) $t['value'], $thresholds),
        'forecast' => $forecast,
    ];
}

function public_status_level_labels(): array
{
    return forecast_level_labels() + ['offline' => 'Tanpa data terbaru'];
}

function public_status_rank(string $level): int
{
    return $level === 'offline' ? 0 : forecast_rank($level);
}

function public_status_time(?int $ts): string
{
    return $ts === null ? '—' : forecast_clock(forecast_iso($ts));
}

// Garis prediksi 24 jam kecil dengan garis ambang Waspada/Siaga/Awas yang masuk rentang.
function public_status_sparkline(array $station): string
{
    $points = $station['forecast']['points'] ?? [];
    if (count($points) < 2) {
        return '';
    }
    $values = array_column($points, 1);
    $lo = min($values);
    $hi = max($values);
    foreach ($station['thresholds'] as $limit) {
        if ($limit <= $hi * 1.25 + 0.0001) {
            $hi = max($hi, $limit);
        }
    }
    $lo = min($lo, 0.0);
    $span = $hi - $lo ?: 1.0;
    $w = 200;
    $h = 44;
    $n = count($points) - 1;
    $coords = [];
    foreach ($points as $i => $point) {
        $coords[] = round($i / $n * $w, 1) . ',' . round($h - 3 - ($point[1] - $lo) / $span * ($h - 6), 1);
    }
    $svg = '<svg class="ps-spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">';
    foreach ($station['thresholds'] as $severity => $limit) {
        if ($limit >= $lo && $limit <= $hi) {
            $y = round($h - 3 - ($limit - $lo) / $span * ($h - 6), 1);
            $svg .= '<line class="ps-th ps-th-' . e((string) $severity) . '" x1="0" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '"/>';
        }
    }

    return $svg . '<polyline class="ps-line ps-line-' . e((string) $station['forecast']['level']) . '" points="' . implode(' ', $coords) . '"/></svg>';
}

function render_public_status_page(): never
{
    if (!public_status_enabled()) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Halaman status publik tidak diaktifkan.';
        exit;
    }
    $embed = ($_GET['embed'] ?? '') === '1';
    $only = is_string($_GET['type'] ?? null) && isset(forecast_meta()[$_GET['type']]) ? (string) $_GET['type'] : null;
    if ($embed) {
        // Boleh disematkan (iframe) di situs mana pun; halaman ini hanya berisi data publik tanpa formulir.
        header_remove('X-Frame-Options');
        header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data: https://tile.openstreetmap.org; form-action 'none'; frame-ancestors *; base-uri 'none'");
    }
    header('Cache-Control: public, max-age=60');

    try {
        $snapshot = public_status_snapshot();
    } catch (Throwable $error) {
        error_log('[STATUS] ' . $error->getMessage());
        $snapshot = ['generated_at' => time(), 'stations' => []];
    }
    $types = forecast_type_labels();
    $labels = public_status_level_labels();
    $all = $snapshot['stations'];
    $stations = array_values(array_filter($all, static fn(array $s): bool => $only === null || $s['type'] === $only));
    usort($stations, static function (array $a, array $b): int {
        $rank = max(public_status_rank($b['level']), forecast_rank((string) ($b['forecast']['level'] ?? '')))
            <=> max(public_status_rank($a['level']), forecast_rank((string) ($a['forecast']['level'] ?? '')));

        return $rank !== 0 ? $rank : strcmp($a['name'], $b['name']);
    });
    $counts = array_fill_keys(['warning', 'alert', 'watch', 'normal', 'offline'], 0);
    $predicted = 0;
    foreach ($stations as $station) {
        $counts[$station['level']] = ($counts[$station['level']] ?? 0) + 1;
        if (forecast_rank((string) ($station['forecast']['level'] ?? '')) >= 2) {
            $predicted++;
        }
    }
    $mapPoints = [];
    foreach ($stations as $index => $station) {
        if ($station['lat'] !== null && $station['lng'] !== null) {
            $mapPoints[] = ['i' => $index, 'lat' => $station['lat'], 'lng' => $station['lng'], 'level' => $station['level'], 'name' => $station['name'], 'type' => $types[$station['type']] ?? $station['type']];
        }
    }
    $base = '/?page=status' . ($embed ? '&embed=1' : '');
    $target = $embed ? ' target="_blank" rel="noopener"' : '';
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta http-equiv="refresh" content="300">
        <meta name="description" content="Status terkini dan prediksi 24 jam stasiun Early Warning System (cuaca, sungai, pasang surut, angin).">
        <title>Status EWS · Early Warning System</title>
        <link rel="stylesheet" href="<?= e(asset_url('styles.css')) ?>">
        <script src="<?= e(asset_url('status.js')) ?>" defer></script>
    </head>
    <body class="ps-body<?= $embed ? ' ps-embed' : '' ?>">
    <?php if (!$embed): ?>
        <header class="ps-header">
            <div class="ps-container ps-nav">
                <a class="brand" href="/?page=home" aria-label="EWS beranda">
                    <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
                    <span>EARLY WARNING <strong>SYSTEM</strong></span>
                </a>
                <a class="ps-login" href="/?page=login">Masuk petugas</a>
            </div>
        </header>
    <?php endif; ?>
    <main class="ps-container ps-main">
        <div class="ps-head">
            <div>
                <p class="ps-eyebrow">Status publik</p>
                <h1><?= $only === null ? 'Status stasiun EWS' : 'Status EWS ' . e($types[$only]) ?></h1>
                <p class="ps-updated">Diperbarui <?= e(public_status_time((int) $snapshot['generated_at'])) ?> WIB · halaman memuat ulang otomatis tiap 5 menit</p>
            </div>
            <div class="ps-counts" aria-label="Ringkasan status">
                <?php foreach ($counts as $level => $count): ?>
                    <?php if ($count > 0 || in_array($level, ['warning', 'alert', 'watch', 'normal'], true)): ?>
                        <span class="ps-count ps-lv-<?= e($level) ?>"><strong><?= $count ?></strong> <?= e($labels[$level]) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <span class="ps-count ps-count-fc"><strong><?= $predicted ?></strong> diprediksi naik ≥ Waspada (24 jam)</span>
            </div>
        </div>

        <nav class="ps-tabs" aria-label="Jenis EWS">
            <a class="<?= $only === null ? 'is-active' : '' ?>" href="<?= e($base) ?>">Semua</a>
            <?php foreach ($types as $code => $label): ?>
                <a class="<?= $only === $code ? 'is-active' : '' ?>" href="<?= e($base . '&type=' . $code) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if ($mapPoints !== []): ?>
            <div class="ps-map" data-ps-map role="region" aria-label="Peta stasiun">
                <div class="ps-map-tiles" data-ps-tiles></div>
                <div class="ps-map-markers" data-ps-markers></div>
                <div class="ps-map-zoom">
                    <button type="button" data-ps-zoom="1" aria-label="Perbesar">+</button>
                    <button type="button" data-ps-zoom="-1" aria-label="Perkecil">−</button>
                </div>
                <p class="ps-map-credit">© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a></p>
            </div>
            <script type="application/json" id="ps-data"><?= json_encode($mapPoints, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        <?php endif; ?>

        <?php if ($stations === []): ?>
            <p class="ps-empty">Belum ada stasiun yang dapat ditampilkan.</p>
        <?php else: ?>
            <div class="ps-grid">
                <?php foreach ($stations as $index => $station): ?>
                    <?php $fc = $station['forecast']; ?>
                    <article class="ps-card ps-card-<?= e($station['level']) ?>" id="st-<?= $index ?>">
                        <div class="ps-card-top">
                            <div>
                                <p class="ps-type"><?= e($types[$station['type']] ?? $station['type']) ?><?= $station['region'] !== '' ? ' · ' . e($station['region']) : '' ?></p>
                                <h2><?= e($station['name']) ?></h2>
                            </div>
                            <span class="ps-badge ps-lv-<?= e($station['level']) ?>"><?= e($labels[$station['level']] ?? $station['level']) ?></span>
                        </div>
                        <p class="ps-value">
                            <strong><?= e(forecast_fmt($station['value'], $station['decimals'])) ?></strong> <?= e($station['unit']) ?>
                            <small><?= e($station['label']) ?> · <?= e(public_status_time($station['at'])) ?></small>
                        </p>
                        <?php if ($station['thresholds'] !== []): ?>
                            <p class="ps-thresholds">
                                <?php foreach ($station['thresholds'] as $severity => $limit): ?>
                                    <span class="ps-th-chip ps-lv-<?= e((string) $severity) ?>"><?= e($labels[$severity] ?? $severity) ?> ≥ <?= e(forecast_fmt($limit, $station['decimals'])) ?></span>
                                <?php endforeach; ?>
                            </p>
                        <?php endif; ?>
                        <div class="ps-fc">
                            <?php if ($fc === null): ?>
                                <p class="ps-fc-text">Prediksi 24 jam belum tersedia.</p>
                            <?php else: ?>
                                <?php
                                $firstLevel = null;
                                foreach (['warning', 'alert', 'watch'] as $severity) {
                                    if (isset($fc['first'][$severity])) {
                                        $firstLevel = $severity;
                                        break;
                                    }
                                }
                                ?>
                                <p class="ps-fc-text">
                                    Prediksi 24 jam: <span class="ps-badge ps-badge-sm ps-lv-<?= e($fc['level']) ?>"><?= e($labels[$fc['level']] ?? $fc['level']) ?></span>
                                    <?php if ($fc['peak_v'] !== null): ?>
                                        · puncak <?= e(forecast_fmt($fc['peak_v'], $station['decimals'])) ?> <?= e($station['unit']) ?> (<?= e(public_status_time($fc['peak_t'])) ?>)
                                    <?php endif; ?>
                                    <?php if ($firstLevel !== null && forecast_rank($firstLevel) > public_status_rank($station['level'])): ?>
                                        <br><strong><?= e($labels[$firstLevel]) ?></strong> diperkirakan mulai <?= e(public_status_time($fc['first'][$firstLevel])) ?>
                                    <?php endif; ?>
                                </p>
                                <?= public_status_sparkline($station) ?>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <p class="ps-note">Data dikirim otomatis oleh sensor EWS dan dapat terlambat atau terganggu. Prediksi adalah perkiraan model, bukan kepastian. Selalu ikuti arahan resmi BPBD dan aparat setempat.</p>
        <footer class="ps-footer">
            <a href="/?page=home"<?= $target ?>>Early Warning System</a>
            <?php if (!$embed): ?>
                · <a href="/?page=privacy">Kebijakan Privasi</a>
            <?php endif; ?>
        </footer>
    </main>
    </body>
    </html>
    <?php
    exit;
}

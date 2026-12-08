<?php

declare(strict_types=1);

// Laporan situasi (sitrep) per kejadian, siap cetak/PDF: ?page=sitrep&id=N
// Layar posko / command center (layar penuh, diperbarui otomatis): ?page=posko

// ---------------------------------------------------------------- umum

// Stasiun EWS yang menjadi lokasi kejadian (location_id, atau nama lokasi yang sama), dalam akses pengguna.
function ops_station_for_event(array $user, array $event): ?array
{
    foreach (array_keys(forecast_meta()) as $type) {
        if (!user_can_view_ews($user, $type)) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            if (($event['location_id'] !== null && (int) $station['id'] === (int) $event['location_id'])
                || ($event['location_id'] === null && trim((string) $station['name']) === trim((string) $event['location_name']))) {
                return ['type' => $type, 'station' => $station];
            }
        }
    }

    return null;
}

function ops_time(?int $ts, string $format = 'd/m/Y H.i', bool $zone = true): string
{
    return $ts === null ? '—' : (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format($format) . ($zone ? ' WIB' : '');
}

function ops_duration(int $seconds): string
{
    $minutes = intdiv(max(0, $seconds), 60);
    $days = intdiv($minutes, 1440);
    $hours = intdiv($minutes % 1440, 60);
    $mins = $minutes % 60;

    return trim(($days > 0 ? $days . ' hari ' : '') . ($hours > 0 ? $hours . ' jam ' : '') . ($days === 0 ? $mins . ' menit' : ''));
}

// Grafik deret per jam dengan garis ambang dan penanda waktu (mis. mulai/ditutup kejadian).
function ops_series_svg(array $series, array $thresholds, string $unit, array $marks, string $label): string
{
    if (count($series) < 2) {
        return '<p class="scope-hint">Belum ada data sensor untuk periode ini.</p>';
    }
    $values = array_values($series);
    foreach ($thresholds as $sev => $t) {
        if ($sev === 'watch' || (float) $t['value'] <= max($values) * 1.3) {
            $values[] = (float) $t['value'];
        }
    }
    $min = min(0.0, min($values));
    $max = max($values);
    $max += ($max - $min) * 0.08 ?: 1.0;
    $t0 = min(array_keys($series));
    $t1 = max(array_merge(array_keys($series), array_keys($marks)));
    [$w, $h, $left, $right, $top, $bottom] = [960, 250, 52, 16, 14, 28];
    $x = static fn(int $t): float => round($left + ($t - $t0) / max(1, $t1 - $t0) * ($w - $left - $right), 1);
    $y = static fn(float $v): float => round($top + ($max - $v) / max(1e-9, $max - $min) * ($h - $top - $bottom), 1);
    $fmt = static fn(float $v): string => number_format($v, $max - $min < 3 ? 2 : ($max - $min < 30 ? 1 : 0), ',', '.');
    $out = '<svg class="fc-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e($label) . '">';
    for ($i = 0; $i <= 4; $i++) {
        $v = $min + ($max - $min) * $i / 4;
        $out .= '<line class="fc-grid" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/><text class="fc-axis" x="' . ($left - 6) . '" y="' . ($y($v) + 4) . '" text-anchor="end">' . e($fmt($v)) . '</text>';
    }
    $span = $t1 - $t0;
    $step = $span > 4 * 86400 ? 86400 : ($span > 36 * 3600 ? 43200 : ($span > 12 * 3600 ? 21600 : 10800));
    $zone = new DateTimeZone('Asia/Jakarta');
    for ($t = intdiv($t0, $step) * $step + $step; $t < $t1; $t += $step) {
        $out .= '<text class="fc-axis" x="' . $x($t) . '" y="' . ($h - 8) . '" text-anchor="middle">' . e((new DateTimeImmutable('@' . $t))->setTimezone($zone)->format($step >= 86400 ? 'd/m' : 'd/m H.i')) . '</text>';
    }
    foreach ($thresholds as $sev => $t) {
        $v = (float) $t['value'];
        if ($v <= $max && $v >= $min) {
            $out .= '<line class="fc-th fc-th-' . e((string) $sev) . '" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/>';
        }
    }
    foreach ($marks as $t => $text) {
        $out .= '<line class="ops-mark" x1="' . $x($t) . '" x2="' . $x($t) . '" y1="' . $top . '" y2="' . ($h - $bottom) . '"/><text class="ops-mark-label" x="' . ($x($t) + 4) . '" y="' . ($top + 10) . '">' . e($text) . '</text>';
    }
    $path = '';
    $prev = null;
    foreach ($series as $t => $v) {
        $path .= ($prev !== null && $t - $prev <= 3600 ? ' L' : ' M') . $x($t) . ',' . $y($v);
        $prev = $t;
    }

    return $out . '<path class="acc-obs" d="' . trim($path) . '"/></svg><ul class="fc-legend acc-legend"><li>Terukur (rata-rata per jam, ' . e($unit) . ')</li><li class="acc-l-th">Ambang</li></ul>';
}

// ---------------------------------------------------------------- sitrep

function sitrep_sop_runs(string $type, string $code, int $from, int $to): array
{
    try {
        $statement = db()->prepare(
            'SELECT r.*, u.name AS started_by_name FROM sop_runs r LEFT JOIN users u ON u.id = r.started_by
             WHERE r.ews_type = ? AND r.station_code = ? AND r.started_at BETWEEN ? AND ? ORDER BY r.started_at'
        );
        $statement->execute([$type, $code, $from, $to]);
        $runs = $statement->fetchAll();
        $checks = db()->prepare('SELECT c.*, u.name AS checked_by_name FROM sop_checks c LEFT JOIN users u ON u.id = c.checked_by WHERE c.run_id = ? ORDER BY c.checked_at');
        foreach ($runs as &$run) {
            $checks->execute([(int) $run['id']]);
            $run['checks'] = $checks->fetchAll();
            $run['total'] = count(sop_steps($type, (string) $run['level']));
        }
        unset($run);

        return $runs;
    } catch (PDOException) {
        return [];
    }
}

function render_sitrep_page(array $user, int $id): never
{
    if (!alert_event_is_visible($user, $id)) {
        http_response_code(404);
        render_access_denied();
        exit;
    }
    $event = alert_event_by_id($id);
    $now = time();
    $start = (int) $event['started_at'];
    $end = $event['closed_at'] !== null ? (int) $event['closed_at'] : $now;
    $from = max($start - 12 * 3600, $end - 7 * 86400);
    $to = min($now, $end + 3 * 3600);
    $levels = forecast_level_labels() + ['watch' => 'Waspada', 'alert' => 'Siaga', 'warning' => 'Awas'];
    $hazard = alert_hazards()[$event['hazard_type']] ?? $event['hazard_type'];
    $match = ops_station_for_event($user, $event);
    $type = $match['type'] ?? null;
    $station = $match['station'] ?? null;
    $meta = $type !== null ? forecast_meta()[$type] : null;

    $series = [];
    $thresholds = [];
    $reports = [];
    $runs = [];
    $forecast = null;
    $upstream = [];
    if ($station !== null) {
        $thresholds = mobile_station_thresholds($type, $station);
        $obs = forecast_hourly_observed((int) $station['id'], $type, (int) ceil(($now - $from) / 86400) + 1);
        $series = array_filter($obs, static fn(int $t): bool => $t >= $from && $t <= $to, ARRAY_FILTER_USE_KEY);
        try {
            foreach (field_report_list($user, ['type' => $type, 'code' => (string) $station['code'], 'since' => $from], 50) as $row) {
                if ((int) $row['created_at'] <= $to) {
                    $reports[] = $row;
                }
            }
        } catch (PDOException) {
            $reports = [];
        }
        $reports = array_reverse($reports);
        $runs = sitrep_sop_runs($type, (string) $station['code'], $from, $to);
        $forecast = $event['handling_status'] === 'open' ? forecast_cached($type, (string) $station['code'], 3 * 3600) : null;
        if ($type === 'river') {
            $upstream = array_values(array_filter(river_links_status_for($user), static fn(array $s): bool => $s['down_code'] === (string) $station['code']));
        }
    }

    // Kronologi gabungan: tindakan kejadian, laporan lapangan, dan centang SOP.
    $timeline = [];
    foreach (alert_event_timeline($id) as $log) {
        $timeline[] = ['t' => (int) $log['created_at'], 'kind' => 'event', 'title' => alert_action_label((string) $log['action']), 'text' => (string) ($log['details'] ?? ''), 'by' => $log['actor_name'] ?? 'Sistem'];
    }
    foreach ($reports as $row) {
        $timeline[] = ['t' => (int) $row['created_at'], 'kind' => 'report', 'title' => 'Laporan lapangan: ' . (field_report_categories()[$row['category']] ?? $row['category']), 'text' => (string) $row['note'], 'by' => $row['reporter_name'] ?? 'Akun dihapus'];
        if ($row['handled_at'] !== null) {
            $timeline[] = ['t' => (int) $row['handled_at'], 'kind' => 'report', 'title' => 'Laporan #' . (int) $row['id'] . ' → ' . (field_report_statuses()[$row['status']] ?? $row['status']), 'text' => (string) ($row['response_note'] ?? ''), 'by' => $row['handler_name'] ?? '—'];
        }
    }
    foreach ($runs as $run) {
        $timeline[] = ['t' => (int) $run['started_at'], 'kind' => 'sop', 'title' => 'Checklist SOP ' . ($levels[$run['level']] ?? $run['level']) . ' dimulai' . ($run['mode'] === 'forecast' ? ' (persiapan dari prediksi)' : ''), 'text' => '', 'by' => $run['started_by_name'] ?? '—'];
        foreach ($run['checks'] as $check) {
            $timeline[] = ['t' => (int) $check['checked_at'], 'kind' => 'sop', 'title' => 'SOP: ' . $check['step_title'], 'text' => (string) $check['note'], 'by' => $check['checked_by_name'] ?? '—'];
        }
    }
    usort($timeline, static fn(array $a, array $b): int => $a['t'] <=> $b['t']);
    $peak = $series === [] ? null : max($series);
    $peakAt = $peak === null ? null : array_search($peak, $series, true);
    $title = 'Laporan situasi kejadian EWS-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    $roles = role_labels();
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($title) ?> · EWS</title>
        <link rel="stylesheet" href="<?= e(asset_url('styles.css')) ?>">
        <script src="<?= e(asset_url('ops.js')) ?>" defer></script>
    </head>
    <body class="sitrep-body">
    <div class="sitrep-toolbar">
        <a href="/?page=<?= $event['handling_status'] === 'open' ? 'alerts' : 'history' ?>">← Kembali</a>
        <button type="button" class="save-button" data-print>Cetak / simpan PDF</button>
    </div>
    <main class="sitrep">
        <header class="sitrep-head">
            <div>
                <p class="eyebrow">EARLY WARNING SYSTEM · LAPORAN SITUASI</p>
                <h1><?= e($hazard) ?> — <?= e((string) $event['location_name']) ?></h1>
                <p>EWS-<?= str_pad((string) $id, 5, '0', STR_PAD_LEFT) ?> · Wilayah <?= e((string) $event['region_name']) ?> · Disusun <?= e(ops_time($now)) ?> oleh <?= e((string) $user['name']) ?></p>
            </div>
            <div class="sitrep-badges">
                <span class="sitrep-sev sitrep-sev-<?= e((string) $event['severity']) ?>"><?= e($levels[$event['severity']] ?? $event['severity']) ?></span>
                <span class="sitrep-state"><?= $event['handling_status'] === 'open' ? 'Masih ditangani' : 'Ditutup' ?></span>
            </div>
        </header>

        <section class="sitrep-section">
            <h2>Ringkasan</h2>
            <dl class="sitrep-facts">
                <dt>Mulai</dt><dd><?= e(ops_time($start)) ?></dd>
                <dt>Durasi</dt><dd><?= e(ops_duration($end - $start)) ?><?= $event['handling_status'] === 'open' ? ' (berlangsung)' : '' ?></dd>
                <dt>Diakui</dt><dd><?= $event['acknowledged_at'] === null ? 'Belum diakui' : e(($event['acknowledger_name'] ?? '—') . ' · ' . ops_time((int) $event['acknowledged_at']) . ' (' . ops_duration((int) $event['acknowledged_at'] - $start) . ' setelah mulai)') ?></dd>
                <dt>Penanggung jawab</dt><dd><?= e($event['assignee_name'] ?? 'Belum ditetapkan') ?></dd>
                <dt>Pemicu</dt><dd><?= e(trim((string) $event['trigger_indicator'] . ': ' . $event['trigger_value'], ': ')) ?><?= trim((string) $event['threshold_value']) !== '' ? ' (ambang ' . e((string) $event['threshold_value']) . ')' : '' ?></dd>
                <dt>Sumber</dt><dd><?= e((string) $event['source_label'] ?: '—') ?></dd>
                <?php if ($peak !== null): ?><dt>Puncak terukur</dt><dd><?= e(forecast_fmt($peak, (int) $meta['decimals'])) ?> <?= e($meta['unit']) ?> · <?= e(ops_time((int) $peakAt)) ?> (<?= e($levels[forecast_level($peak, $thresholds)] ?? '') ?>)</dd><?php endif; ?>
                <?php if ($event['handling_status'] !== 'open'): ?><dt>Ditutup</dt><dd><?= e(ops_time((int) $event['closed_at'])) ?> — <?= e((string) $event['close_reason']) ?></dd><?php endif; ?>
            </dl>
        </section>

        <?php if ($station !== null): ?>
            <section class="sitrep-section">
                <h2>Data sensor · <?= e((string) $station['name']) ?></h2>
                <?= ops_series_svg($series, $thresholds, (string) $meta['unit'], array_filter([$start => 'Mulai', $event['closed_at'] !== null ? (int) $event['closed_at'] : null => 'Ditutup'], static fn($v, $k): bool => $k !== '' && $k !== null && $k <= $to, ARRAY_FILTER_USE_BOTH), $meta['label'] . ' ' . $station['name']) ?>
                <?php if ($forecast !== null): $fp = (array) ($forecast['summary']['peak'] ?? []); $ff = (array) ($forecast['summary']['first'] ?? []); ?>
                    <p class="sitrep-note"><strong>Prediksi 24 jam:</strong> <?= e($levels[$forecast['summary']['level']] ?? '') ?><?= isset($fp['v']) ? ', puncak ' . e(forecast_fmt((float) $fp['v'], (int) $meta['decimals'])) . ' ' . e($meta['unit']) . ' ' . e(forecast_clock((string) $fp['t'])) : '' ?><?= isset($ff['watch']) ? ', Waspada mulai ' . e(forecast_clock((string) $ff['watch'])) : '' ?>.</p>
                <?php endif; ?>
                <?php foreach ($upstream as $s): ?>
                    <p class="sitrep-note"><strong>Hulu (<?= e($s['up_name']) ?>):</strong> <?= $s['active'] ? e(river_link_sentence($s)) : 'tidak ada kenaikan berarti; jeda rambat ' . e(river_link_lag_text($s['lag'])) . '.' ?></p>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="sitrep-section">
            <h2>Kronologi <span><?= count($timeline) ?></span></h2>
            <?php if ($timeline === []): ?><p class="scope-hint">Belum ada catatan.</p><?php else: ?>
                <ol class="sitrep-timeline">
                    <?php foreach ($timeline as $item): ?>
                        <li class="sitrep-tl-<?= e($item['kind']) ?>">
                            <time><?= e(ops_time($item['t'], 'd/m H.i', false)) ?></time>
                            <div><strong><?= e($item['title']) ?></strong><?php if ($item['text'] !== ''): ?><p><?= e($item['text']) ?></p><?php endif; ?><small><?= e((string) $item['by']) ?></small></div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>

        <?php if ($reports !== []): ?>
            <section class="sitrep-section">
                <h2>Laporan lapangan <span><?= count($reports) ?></span></h2>
                <div class="sitrep-reports">
                    <?php foreach ($reports as $row): $r = field_report_json($row, $user); ?>
                        <figure>
                            <?php if ($r['photo'] !== null): ?><img src="<?= e($r['photo']) ?>" alt="Foto laporan #<?= (int) $r['id'] ?>"><?php endif; ?>
                            <figcaption><strong><?= e($r['category_label']) ?><?= $r['level'] ? ' · ' . e($levels[$r['level']] ?? $r['level']) : '' ?></strong>
                                <?php if ((string) $r['note'] !== ''): ?><span><?= e((string) $r['note']) ?></span><?php endif; ?>
                                <small><?= e($r['reporter']) ?> · <?= e(ops_time((int) $row['created_at'], 'd/m H.i')) ?> · <?= e($r['status_label']) ?><?= $row['latitude'] !== null ? ' · GPS ' . e(number_format((float) $row['latitude'], 5, '.', '') . ', ' . number_format((float) $row['longitude'], 5, '.', '')) : '' ?></small></figcaption>
                        </figure>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($runs !== []): ?>
            <section class="sitrep-section">
                <h2>Pelaksanaan SOP</h2>
                <?php foreach ($runs as $run): ?>
                    <div class="sitrep-sop">
                        <strong>Level <?= e($levels[$run['level']] ?? $run['level']) ?> · <?= count($run['checks']) ?>/<?= (int) $run['total'] ?> langkah selesai</strong>
                        <small>Dimulai <?= e($run['started_by_name'] ?? '—') ?> · <?= e(ops_time((int) $run['started_at'], 'd/m H.i')) ?><?= $run['mode'] === 'forecast' ? ' (persiapan dari prediksi)' : '' ?></small>
                        <ul><?php foreach ($run['checks'] as $c): ?><li>✓ <?= e((string) $c['step_title']) ?> <small>— <?= e($c['checked_by_name'] ?? '—') ?>, <?= e(ops_time((int) $c['checked_at'], 'H.i')) ?></small></li><?php endforeach; ?></ul>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <footer class="sitrep-sign">
            <div><p>Disusun oleh,</p><span></span><strong><?= e((string) $user['name']) ?></strong><small><?= e($roles[$user['role']] ?? $user['role']) ?></small></div>
            <div><p>Mengetahui,</p><span></span><strong>(.................................)</strong><small>Jabatan</small></div>
        </footer>
        <p class="sitrep-foot">Dibuat otomatis dari Early Warning System. Data sensor dirata-rata per jam; prediksi bersifat perkiraan.</p>
    </main>
    </body>
    </html>
    <?php
    exit;
}

// ---------------------------------------------------------------- layar posko

function render_posko_page(array $user): never
{
    $now = time();
    $types = forecast_type_labels();
    $levels = public_status_level_labels();
    $stations = [];
    foreach (forecast_meta() as $type => $meta) {
        if (!user_can_view_ews($user, $type)) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            try {
                $row = public_status_station($type, $meta, $station, $now);
                $row['code'] = (string) $station['code'];
                $stations[] = $row;
            } catch (Throwable $error) {
                error_log('[POSKO] ' . $type . ' ' . ($station['code'] ?? '?') . ': ' . $error->getMessage());
            }
        }
    }
    usort($stations, static fn(array $a, array $b): int => public_status_rank($b['level']) <=> public_status_rank($a['level'])
        ?: forecast_rank((string) ($b['forecast']['level'] ?? '')) <=> forecast_rank((string) ($a['forecast']['level'] ?? ''))
        ?: strcmp($a['name'], $b['name']));
    $count = static fn(string $level): int => count(array_filter($stations, static fn(array $s): bool => $s['level'] === $level));
    $rising = array_values(array_filter($stations, static fn(array $s): bool => $s['forecast'] !== null && forecast_rank((string) $s['forecast']['level']) >= forecast_rank('watch')));
    $events = list_alert_events($user, [], true);
    try {
        $reports = array_map(static fn(array $row): array => field_report_json($row, $user), field_report_list($user, [], 5));
        $newReports = (int) field_report_counts($user)['new'];
    } catch (PDOException) {
        $reports = [];
        $newReports = 0;
    }
    $upstream = array_values(array_filter(river_links_status_for($user), static fn(array $s): bool => $s['active']));
    $mapPoints = [];
    foreach ($stations as $index => $s) {
        if ($s['lat'] !== null && $s['lng'] !== null) {
            $mapPoints[] = ['i' => $index, 'lat' => $s['lat'], 'lng' => $s['lng'], 'level' => $s['level'], 'name' => $s['name'], 'type' => $types[$s['type']] ?? $s['type']];
        }
    }
    $alertLevels = alert_severities();
    $hazards = alert_hazards();
    header('Cache-Control: no-store');
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <noscript><meta http-equiv="refresh" content="60"></noscript>
        <title>Layar posko · EWS</title>
        <link rel="stylesheet" href="<?= e(asset_url('styles.css')) ?>">
        <script src="<?= e(asset_url('status.js')) ?>" defer></script>
        <script src="<?= e(asset_url('ops.js')) ?>" defer></script>
    </head>
    <body class="posko-body">
    <main class="posko">
        <header class="posko-head">
            <div class="posko-brand"><span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span><div><strong>Layar posko EWS</strong><small>Diperbarui otomatis tiap menit · data <?= e(ops_time($now, 'H.i.s')) ?></small></div></div>
            <div class="posko-clock"><strong data-clock><?= e(ops_time($now, 'H.i')) ?></strong><small data-date><?= e((new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('d/m/Y')) ?></small></div>
            <div class="posko-actions"><button type="button" data-fullscreen>Layar penuh</button><a href="/?page=dashboard">Keluar dari layar posko</a></div>
        </header>

        <section class="posko-kpis">
            <article class="posko-kpi k-warning"><span>Awas</span><strong><?= $count('warning') ?></strong></article>
            <article class="posko-kpi k-alert"><span>Siaga</span><strong><?= $count('alert') ?></strong></article>
            <article class="posko-kpi k-watch"><span>Waspada</span><strong><?= $count('watch') ?></strong></article>
            <article class="posko-kpi k-normal"><span>Normal</span><strong><?= $count('normal') ?></strong></article>
            <article class="posko-kpi k-offline"><span>Tanpa data</span><strong><?= $count('offline') ?></strong></article>
            <article class="posko-kpi k-rise"><span>Diprediksi naik 24 jam</span><strong><?= count($rising) ?></strong></article>
            <article class="posko-kpi k-event"><span>Kejadian aktif</span><strong><?= count($events) ?></strong></article>
            <article class="posko-kpi k-report"><span>Laporan baru</span><strong><?= $newReports ?></strong></article>
        </section>

        <div class="posko-grid">
            <section class="posko-map-wrap">
                <?php if ($mapPoints !== []): ?>
                    <div class="ps-map posko-map" data-ps-map role="region" aria-label="Peta stasiun">
                        <div class="ps-map-tiles" data-ps-tiles></div>
                        <div class="ps-map-markers" data-ps-markers></div>
                        <div class="ps-map-zoom"><button type="button" data-ps-zoom="1" aria-label="Perbesar">+</button><button type="button" data-ps-zoom="-1" aria-label="Perkecil">−</button></div>
                        <p class="ps-map-credit">© OpenStreetMap</p>
                    </div>
                    <script type="application/json" id="ps-data"><?= json_encode($mapPoints, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
                <?php endif; ?>
                <div class="posko-stations">
                    <?php foreach ($stations as $index => $s): $fc = $s['forecast']; ?>
                        <article class="posko-st ps-card-<?= e($s['level']) ?>" id="st-<?= $index ?>">
                            <div><strong><?= e($s['name']) ?></strong><small><?= e($types[$s['type']] ?? $s['type']) ?></small></div>
                            <div class="posko-st-val"><b><?= $s['value'] === null ? '—' : e(forecast_fmt((float) $s['value'], (int) $s['decimals'])) ?></b> <small><?= e($s['unit']) ?></small></div>
                            <span class="posko-lv posko-lv-<?= e($s['level']) ?>"><?= e($levels[$s['level']] ?? $s['level']) ?></span>
                            <?php if ($fc !== null && forecast_rank((string) $fc['level']) >= forecast_rank('watch')): ?><span class="posko-fc">↗ <?= e($levels[$fc['level']] ?? '') ?><?= isset($fc['first']['watch']) ? ' ' . e(ops_time((int) $fc['first']['watch'], 'H.i')) : '' ?></span><?php endif; ?>
                            <?= public_status_sparkline($s) ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>

            <aside class="posko-side">
                <section class="posko-panel">
                    <h2>Kejadian aktif <span><?= count($events) ?></span></h2>
                    <?php if ($events === []): ?><p class="posko-empty">Tidak ada kejadian aktif.</p><?php endif; ?>
                    <?php foreach (array_slice($events, 0, 6) as $event): ?>
                        <a class="posko-event posko-ev-<?= e((string) $event['severity']) ?>" href="/?page=sitrep&amp;id=<?= (int) $event['id'] ?>">
                            <span class="posko-lv posko-lv-<?= e((string) $event['severity']) ?>"><?= e($alertLevels[$event['severity']] ?? $event['severity']) ?></span>
                            <div><strong><?= e((string) $event['location_name']) ?></strong>
                                <small><?= e($hazards[$event['hazard_type']] ?? $event['hazard_type']) ?> · <?= e(ops_duration($now - (int) $event['started_at'])) ?> · <?= $event['acknowledged_at'] === null ? '<b class="posko-unack">belum diakui</b>' : 'PJ ' . e($event['assignee_name'] ?? '—') ?></small></div>
                        </a>
                    <?php endforeach; ?>
                </section>

                <?php if ($upstream !== []): ?>
                    <section class="posko-panel posko-upstream">
                        <h2>Hulu → hilir <span><?= count($upstream) ?></span></h2>
                        <?php foreach ($upstream as $u): ?><p><?= e(river_link_sentence($u)) ?></p><?php endforeach; ?>
                    </section>
                <?php endif; ?>

                <section class="posko-panel">
                    <h2>Diprediksi naik (24 jam) <span><?= count($rising) ?></span></h2>
                    <?php if ($rising === []): ?><p class="posko-empty">Tidak ada stasiun diprediksi mencapai Waspada.</p><?php endif; ?>
                    <?php foreach (array_slice($rising, 0, 6) as $s): ?>
                        <div class="posko-row"><span class="posko-lv posko-lv-<?= e((string) $s['forecast']['level']) ?>"><?= e($levels[$s['forecast']['level']] ?? '') ?></span>
                            <div><strong><?= e($s['name']) ?></strong><small><?= isset($s['forecast']['first']['watch']) ? 'mulai ' . e(ops_time((int) $s['forecast']['first']['watch'], 'd/m H.i')) : '' ?><?= $s['forecast']['peak_v'] !== null ? ' · puncak ' . e(forecast_fmt((float) $s['forecast']['peak_v'], (int) $s['decimals'])) . ' ' . e($s['unit']) : '' ?></small></div></div>
                    <?php endforeach; ?>
                </section>

                <section class="posko-panel">
                    <h2>Laporan lapangan terbaru</h2>
                    <?php if ($reports === []): ?><p class="posko-empty">Belum ada laporan.</p><?php endif; ?>
                    <?php foreach ($reports as $r): ?>
                        <div class="posko-report">
                            <?php if ($r['photo'] !== null): ?><img src="<?= e($r['photo']) ?>" alt=""><?php endif; ?>
                            <div><strong><?= e($r['category_label']) ?> · <?= e((string) $r['station']) ?></strong>
                                <?php if ((string) $r['note'] !== ''): ?><p><?= e(mb_strimwidth((string) $r['note'], 0, 90, '…')) ?></p><?php endif; ?>
                                <small><?= e($r['reporter']) ?> · <?= e(ops_time((int) strtotime((string) $r['created_at']), 'H.i')) ?> · <?= e($r['status_label']) ?></small></div>
                        </div>
                    <?php endforeach; ?>
                </section>
            </aside>
        </div>
    </main>
    </body>
    </html>
    <?php
    exit;
}

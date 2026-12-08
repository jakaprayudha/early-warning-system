<?php

declare(strict_types=1);

// Menu Prediksi di dashboard web: ringkasan prediksi 24 jam semua stasiun dan detail per stasiun.
// Data dari forecast_get() (cache 30 menit, diperbarui cron bin/forecast-ews.php).

function forecast_level_labels(): array
{
    return ['normal' => 'Normal', 'watch' => 'Waspada', 'alert' => 'Siaga', 'warning' => 'Awas'];
}

function forecast_type_labels(): array
{
    return ['weather' => 'Cuaca', 'river' => 'Sungai', 'tide' => 'Pasang surut', 'tornado' => 'Tornado'];
}

function forecast_fmt(?float $value, int $decimals): string
{
    return $value === null ? '—' : number_format($value, $decimals, ',', '.');
}

// Jam lokal; tambahkan nama hari bila bukan hari ini.
function forecast_clock(?string $iso, bool $withDay = true): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    $zone = new DateTimeZone('Asia/Jakarta');
    $time = (new DateTimeImmutable($iso))->setTimezone($zone);
    $today = new DateTimeImmutable('today', $zone);
    $days = (int) $today->diff($time->setTime(0, 0))->format('%r%a');
    $prefix = !$withDay || $days === 0 ? '' : ($days === 1 ? 'besok ' : ($days === -1 ? 'kemarin ' : $time->format('d/m ')));

    return $prefix . $time->format('H.i');
}

function forecast_in_hours(string $iso): string
{
    $hours = (int) round((strtotime($iso) - time()) / 3600);

    return $hours <= 0 ? 'sekarang' : $hours . ' jam lagi';
}

function forecast_first_time(array $result): ?string
{
    $first = (array) $result['summary']['first'];

    return $first['watch'] ?? $first['alert'] ?? $first['warning'] ?? null;
}

// Semua hasil prediksi yang boleh dilihat pengguna (opsional satu jenis), diurutkan dari paling berisiko.
function forecast_results_for(array $user, ?string $only = null): array
{
    $results = [];
    foreach (array_keys(forecast_meta()) as $type) {
        if (($only !== null && $type !== $only) || !user_can_view_ews($user, $type)) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            try {
                $results[] = forecast_get($type, $station, mobile_station_thresholds($type, $station));
            } catch (Throwable $error) {
                error_log('[FORECAST PAGE] ' . $type . ' ' . $station['code'] . ': ' . $error->getMessage());
            }
        }
    }
    usort($results, static function (array $a, array $b): int {
        $rank = forecast_rank((string) $b['summary']['level']) <=> forecast_rank((string) $a['summary']['level']);

        if ($rank !== 0) {
            return $rank;
        }
        $time = strcmp(forecast_first_time($a) ?? 'z', forecast_first_time($b) ?? 'z');

        return $time !== 0 ? $time : strcmp($a['name'], $b['name']);
    });

    return $results;
}

function render_forecast_page(array $user): void
{
    set_time_limit(180);
    $types = array_values(array_filter(array_keys(forecast_meta()), static fn(string $t): bool => user_can_view_ews($user, $t)));
    $type = in_array($_GET['type'] ?? '', $types, true) ? (string) $_GET['type'] : null;
    $code = is_string($_GET['code'] ?? null) ? trim($_GET['code']) : '';

    if (($_GET['view'] ?? '') === 'upstream') {
        render_river_links_page($user);

        return;
    }
    if (($_GET['view'] ?? '') === 'accuracy') {
        render_forecast_accuracy($user, $types, $type, $code);

        return;
    }
    if ($type !== null && $code !== '') {
        $station = forecast_station_for($user, $type, $code);
        if ($station === null) {
            echo '<div class="panel hazard-empty"><strong>Stasiun tidak ditemukan</strong><p>Stasiun tidak ada atau tidak termasuk wilayah akses Anda. <a href="/?page=dashboard&amp;section=forecast">Kembali ke Prediksi</a></p></div>';

            return;
        }
        try {
            $result = forecast_get($type, $station, mobile_station_thresholds($type, $station));
        } catch (Throwable $error) {
            error_log('[FORECAST PAGE] ' . $type . ' ' . $code . ': ' . $error->getMessage());
            echo '<div class="panel hazard-empty"><strong>Prediksi gagal dihitung</strong><p>Coba muat ulang beberapa saat lagi. <a href="/?page=dashboard&amp;section=forecast">Kembali ke Prediksi</a></p></div>';

            return;
        }
        render_forecast_detail($result);

        return;
    }

    render_forecast_overview(forecast_results_for($user, $type), $types, $type);
}

function render_forecast_overview(array $results, array $types, ?string $active): void
{
    $levels = forecast_level_labels();
    $typeLabels = forecast_type_labels();
    $counts = array_fill_keys(array_keys($levels), 0);
    $latestRun = null;
    foreach ($results as $result) {
        $level = (string) $result['summary']['level'];
        if (isset($counts[$level])) {
            $counts[$level]++;
        }
        $latestRun = max($latestRun ?? '', (string) $result['generated_at']);
    }
    $risky = $counts['watch'] + $counts['alert'] + $counts['warning'];
    ?>
    <section class="hazard-types-section forecast-page">
        <div class="section-heading">
            <div>
                <p class="eyebrow">PREDIKSI 24 JAM</p>
                <h2>Prediksi EWS <span><?= count($results) ?></span></h2>
                <p class="section-note">Perkiraan per jam untuk 24 jam ke depan dari riwayat data stasiun, pembacaan realtime alat, dan prakiraan cuaca <?= forecast_google_enabled() ? 'Google Weather' : 'Open-Meteo' ?>. Dihitung ulang tiap jam.</p>
            </div>
            <div class="fc-head-links">
                <?php if (($viewer = signed_in_user()) !== null && user_can_view_ews($viewer, 'river')): ?><a class="export-link" href="/?page=dashboard&amp;section=forecast&amp;view=upstream">Hulu → hilir →</a><?php endif; ?>
                <a class="export-link" href="/?page=dashboard&amp;section=forecast&amp;view=accuracy<?= $active !== null ? '&amp;type=' . e($active) : '' ?>">Akurasi prediksi →</a>
                <a class="export-link" href="/?page=dashboard&amp;section=forecast<?= $active !== null ? '&amp;type=' . e($active) : '' ?>">Muat ulang ↻</a>
            </div>
        </div>

        <div class="weather-summary">
            <article><span>Stasiun dianalisis</span><strong><?= count($results) ?></strong></article>
            <article class="fc-kpi fc-kpi-warning"><span>Diprediksi Awas</span><strong><?= $counts['warning'] ?></strong></article>
            <article class="fc-kpi fc-kpi-alert"><span>Diprediksi Siaga</span><strong><?= $counts['alert'] ?></strong></article>
            <article class="fc-kpi fc-kpi-watch"><span>Diprediksi Waspada</span><strong><?= $counts['watch'] ?></strong></article>
            <article><span>Prediksi dibuat</span><strong class="weather-clock"><?= e(forecast_clock($latestRun)) ?></strong></article>
        </div>

        <?php if (count($types) > 1): ?>
            <nav class="fc-tabs" aria-label="Jenis EWS">
                <a class="<?= $active === null ? 'is-active' : '' ?>" href="/?page=dashboard&amp;section=forecast">Semua</a>
                <?php foreach ($types as $t): ?>
                    <a class="<?= $active === $t ? 'is-active' : '' ?>" href="/?page=dashboard&amp;section=forecast&amp;type=<?= e($t) ?>"><?= e($typeLabels[$t]) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <div class="fc-callout fc-callout-<?= $risky > 0 ? 'risk' : 'calm' ?>" role="status">
            <?php if ($risky > 0): ?>
                <strong><?= $risky ?> stasiun diprediksi mencapai Waspada atau lebih dalam 24 jam.</strong>
                <span>Lihat detail untuk jam mulai dan nilai puncaknya.</span>
            <?php else: ?>
                <strong>Tidak ada stasiun yang diprediksi naik ke Waspada atau lebih dalam 24 jam ke depan.</strong>
            <?php endif; ?>
        </div>

        <div class="reading-table-wrap">
            <table class="reading-table fc-table">
                <thead><tr><th>Stasiun</th><th>Jenis</th><th>Terkini</th><th>Puncak prediksi</th><th>Level prediksi</th><th>Mulai Waspada+</th><th>Model</th><th>Akurasi (1–6 jam)</th><th></th></tr></thead>
                <tbody>
                <?php if ($results === []): ?><tr><td colspan="9">Belum ada stasiun untuk diprediksi.</td></tr><?php endif; ?>
                <?php foreach ($results as $r):
                    $level = (string) ($r['summary']['level'] ?? '');
                    $peak = $r['summary']['peak'];
                    $first = forecast_first_time($r);
                    $href = '/?page=dashboard&section=forecast&type=' . rawurlencode($r['type']) . '&code=' . rawurlencode($r['code']);
                ?>
                    <tr class="fc-row-<?= e($level ?: 'none') ?>">
                        <td><a href="<?= e($href) ?>"><strong><?= e($r['name']) ?></strong></a><small><?= e($r['code']) ?></small></td>
                        <td><?= e($typeLabels[$r['type']] ?? $r['type']) ?></td>
                        <td><?= $r['latest'] === null ? '—' : e(forecast_fmt((float) $r['latest']['v'], $r['decimals'])) . ' <small>' . e($r['unit']) . '</small>' ?></td>
                        <td><?= $peak === null ? '—' : '<strong>' . e(forecast_fmt((float) $peak['v'], $r['decimals'])) . '</strong> ' . e($r['unit']) . '<small>' . e(forecast_clock($peak['t'])) . '</small>' ?></td>
                        <td><?= $level === '' ? '<span class="weather-level">Tanpa data</span>' : '<span class="weather-level river-' . e($level) . '">' . e($levels[$level]) . '</span>' ?></td>
                        <td><?= $first === null ? '—' : e(forecast_clock($first)) . '<small>' . e(forecast_in_hours($first)) . '</small>' ?></td>
                        <td><?= e($r['model']['name']) ?></td>
                        <td><?= ($r['skill']['mae_short'] ?? null) === null ? '<small>belum ada</small>' : '± ' . e(forecast_fmt((float) $r['skill']['mae_short'], $r['decimals'])) . ' ' . e($r['unit']) ?></td>
                        <td><a class="fc-open" href="<?= e($href) ?>">Detail →</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="scope-hint">Prediksi adalah perkiraan, bukan peringatan resmi. Ikuti status terukur dan arahan petugas. Level dihitung dari ambang yang sama dengan monitoring. Akurasi = rata-rata selisih prediksi 1–6 jam ke depan dengan data aktual (7 hari terakhir); rincian di <a href="/?page=dashboard&amp;section=forecast&amp;view=accuracy">Akurasi prediksi</a>.</p>
    </section>
    <?php
}

function forecast_google_enabled(): bool
{
    return trim((string) (env_value('GOOGLE_WEATHER_API_KEY') ?? '')) !== '';
}

function render_forecast_detail(array $r): void
{
    $levels = forecast_level_labels();
    $typeLabels = forecast_type_labels();
    $d = (int) $r['decimals'];
    $level = (string) ($r['summary']['level'] ?? '');
    $peak = $r['summary']['peak'];
    $first = (array) $r['summary']['first'];
    $thresholds = (array) $r['thresholds'];
    $monitorPage = ews_types()[$r['type']]['page'] ?? null;
    $hasProb = $r['points'] !== [] && array_key_exists('prob', $r['points'][0]);
    ?>
    <section class="hazard-types-section forecast-page">
        <a class="fc-back" href="/?page=dashboard&amp;section=forecast&amp;type=<?= e($r['type']) ?>">← Semua prediksi <?= e($typeLabels[$r['type']]) ?></a>
        <div class="section-heading">
            <div>
                <p class="eyebrow">PREDIKSI 24 JAM · EWS <?= e(strtoupper($typeLabels[$r['type']])) ?> · <?= e($r['code']) ?></p>
                <h2><?= e($r['name']) ?></h2>
                <p class="section-note"><?= e($r['label']) ?> per jam untuk <?= (int) $r['horizon_hours'] ?> jam ke depan. Dibuat <?= e(forecast_clock($r['generated_at'])) ?>.</p>
            </div>
            <?php if ($monitorPage !== null): ?>
                <a class="export-link" href="/?page=<?= e($monitorPage) ?>&amp;code=<?= e(rawurlencode($r['code'])) ?>">Monitoring penuh ↗</a>
            <?php endif; ?>
        </div>

        <div class="weather-summary">
            <article><span>Terkini</span><strong><?= $r['latest'] === null ? '—' : e(forecast_fmt((float) $r['latest']['v'], $d)) ?><small> <?= e($r['unit']) ?></small></strong><small><?= $r['latest'] === null ? 'belum ada data' : e(forecast_clock($r['latest']['t'])) ?></small></article>
            <article><span>Puncak prediksi</span><strong><?= $peak === null ? '—' : e(forecast_fmt((float) $peak['v'], $d)) ?><small> <?= e($r['unit']) ?></small></strong><small><?= $peak === null ? '' : e(forecast_clock($peak['t'])) . ' · rentang ' . e(forecast_fmt((float) $peak['lo'], $d)) . '–' . e(forecast_fmt((float) $peak['hi'], $d)) ?></small></article>
            <article><span>Level tertinggi diprediksi</span><strong><?= $level === '' ? '<span class="weather-level">Tanpa data</span>' : '<span class="weather-level river-' . e($level) . '">' . e($levels[$level]) . '</span>' ?></strong></article>
            <article><span>Mulai Waspada+</span><strong class="weather-clock"><?php $t = forecast_first_time($r); echo $t === null ? '—' : e(forecast_clock($t)); ?></strong><small><?= $t === null ? 'tidak diprediksi' : e(forecast_in_hours($t)) ?></small></article>
            <article><span>Akurasi (1–6 jam)</span><strong class="weather-clock"><?= ($r['skill']['mae_short'] ?? null) === null ? '—' : '± ' . e(forecast_fmt((float) $r['skill']['mae_short'], $d)) ?><small> <?= ($r['skill']['mae_short'] ?? null) === null ? '' : e($r['unit']) ?></small></strong><small><?= $r['skill'] === null ? 'terkumpul setelah prediksi berjalan' : (int) $r['skill']['samples'] . ' pembanding' ?></small></article>
        </div>

        <?php if ($first !== []): ?>
            <ul class="fc-reach">
                <?php foreach (['watch', 'alert', 'warning'] as $sev): if (!isset($first[$sev])) { continue; } ?>
                    <li class="fc-reach-<?= e($sev) ?>"><b><?= e($levels[$sev]) ?></b> mulai ± <?= e(forecast_clock($first[$sev])) ?> (<?= e(forecast_in_hours($first[$sev])) ?>)</li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <div class="monitor-chart wide fc-chart-card">
            <header><h2><?= e($r['label']) ?>: terukur &amp; prediksi</h2><span><?= e($r['unit']) ?></span></header>
            <?php render_forecast_chart($r); ?>
            <ul class="fc-legend">
                <li class="fc-lg-obs">Terukur</li>
                <li class="fc-lg-pred">Prediksi</li>
                <li class="fc-lg-band">Rentang 90%</li>
                <?php foreach ($thresholds as $sev => $t): ?>
                    <li class="fc-lg-th fc-lg-<?= e($sev) ?>"><?= e($levels[$sev] ?? $sev) ?> <?= e(($t['op'] ?? '>=') === '>' ? '>' : '≥') ?> <?= e(forecast_fmt((float) $t['value'], $d)) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="fc-detail-grid">
            <div class="reading-table-wrap">
                <table class="reading-table fc-hours">
                    <thead><tr><th>Jam</th><th>Prediksi</th><th>Rentang 90%</th><?= $hasProb ? '<th>Peluang hujan</th>' : '' ?><th>Level</th></tr></thead>
                    <tbody>
                    <?php if ($r['points'] === []): ?><tr><td colspan="<?= $hasProb ? 5 : 4 ?>">Belum cukup data untuk prediksi.</td></tr><?php endif; ?>
                    <?php foreach ($r['points'] as $p): ?>
                        <tr class="fc-row-<?= e($p['level']) ?>">
                            <td><?= e(forecast_clock($p['t'])) ?></td>
                            <td><strong><?= e(forecast_fmt((float) $p['v'], $d)) ?></strong> <?= e($r['unit']) ?></td>
                            <td><?= e(forecast_fmt((float) $p['lo'], $d)) ?>–<?= e(forecast_fmt((float) $p['hi'], $d)) ?></td>
                            <?php if ($hasProb): ?><td><?= ($p['prob'] ?? null) === null ? '—' : (int) $p['prob'] . '%' ?></td><?php endif; ?>
                            <td><span class="weather-level river-<?= e($p['level']) ?>"><?= e($levels[$p['level']] ?? $p['level']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <aside class="panel fc-model">
                <h3>Model prediksi</h3>
                <dl>
                    <dt>Model</dt><dd><?= e($r['model']['name']) ?></dd>
                    <dt>Basis</dt><dd><?= e($r['model']['basis']) ?> (<?= e(forecast_fmt((float) $r['model']['history_days'], 1)) ?> hari riwayat)</dd>
                    <dt>Galat uji (RMSE)</dt><dd>± <?= e(forecast_fmt((float) $r['model']['rmse'], $d)) ?> <?= e($r['unit']) ?></dd>
                    <dt>Akurasi aktual</dt><dd><?php if ($r['skill'] === null): ?>Dihitung otomatis setelah prediksi dibandingkan dengan data aktual.<?php else: ?>1–6 jam: <?= ($r['skill']['mae_short'] ?? null) === null ? '—' : '± ' . e(forecast_fmt((float) $r['skill']['mae_short'], $d)) ?> · 7–24 jam: <?= ($r['skill']['mae_long'] ?? null) === null ? '—' : '± ' . e(forecast_fmt((float) $r['skill']['mae_long'], $d)) ?> <?= e($r['unit']) ?><?php endif; ?></dd>
                </dl>
                <?php foreach ($r['notes'] as $note): ?><p class="fc-note"><?= e($note) ?></p><?php endforeach; ?>
                <p class="fc-disclaimer">Prediksi adalah perkiraan, bukan peringatan resmi. Ikuti status terukur dan arahan petugas.</p>
            </aside>
        </div>
    </section>
    <?php
}

// Grafik SVG: garis terukur 24 jam terakhir, prediksi (putus-putus) dengan rentang 90%, garis ambang, dan penanda "Sekarang".
function render_forecast_chart(array $r): void
{
    $obs = array_map(static fn(array $p): array => ['t' => strtotime($p['t']), 'v' => (float) $p['v']], $r['observed']);
    $pts = array_map(static fn(array $p): array => ['t' => strtotime($p['t']), 'v' => (float) $p['v'], 'lo' => (float) $p['lo'], 'hi' => (float) $p['hi'], 'level' => $p['level'], 'iso' => $p['t']], $r['points']);
    if ($obs === [] && $pts === []) {
        echo '<p class="scope-hint">Belum ada data untuk digambar.</p>';

        return;
    }
    $d = (int) $r['decimals'];
    $levels = forecast_level_labels();
    $thresholds = (array) $r['thresholds'];
    $now = time();
    $times = array_merge(array_column($obs, 't'), array_column($pts, 't'), [$now]);
    $t0 = min($times);
    $t1 = max($times);
    $values = array_merge(array_column($obs, 'v'), array_column($pts, 'v'), array_column($pts, 'hi'), array_column($pts, 'lo'));
    $max = max($values);
    $min = min($values);
    // Ambang Waspada selalu tampak; ambang lebih tinggi hanya bila dekat dengan data.
    foreach ($thresholds as $sev => $t) {
        $v = (float) $t['value'];
        if ($sev === 'watch' || $v <= $max * 1.3) {
            $max = max($max, $v);
        }
    }
    $nonNegative = in_array($r['type'], ['weather', 'river', 'tornado'], true);
    $min = $nonNegative ? min(0.0, $min) : $min;
    $pad = ($max - $min) * 0.08 ?: 1.0;
    $max += $pad;
    $min = $nonNegative && $min >= 0 ? 0.0 : $min - $pad;

    [$w, $h, $left, $right, $top, $bottom] = [960, 300, 52, 16, 14, 30];
    $x = static fn(int $t): float => round($left + ($t - $t0) / max(1, $t1 - $t0) * ($w - $left - $right), 1);
    $y = static fn(float $v): float => round($top + ($max - $v) / ($max - $min) * ($h - $top - $bottom), 1);
    $line = static fn(array $list, string $key = 'v'): string => implode(' ', array_map(static fn(array $p): string => $x($p['t']) . ',' . $y($p[$key]), $list));
    $label = static fn(float $v): string => number_format($v, $max - $min < 3 ? 2 : ($max - $min < 30 ? 1 : 0), ',', '.');

    echo '<svg class="fc-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e('Grafik ' . $r['label'] . ' terukur dan prediksi 24 jam') . '">';
    // Grid & sumbu Y
    for ($i = 0; $i <= 4; $i++) {
        $v = $min + ($max - $min) * $i / 4;
        $yy = $y($v);
        echo '<line class="fc-grid" x1="' . $left . '" y1="' . $yy . '" x2="' . ($w - $right) . '" y2="' . $yy . '"/>';
        echo '<text class="fc-axis" x="' . ($left - 8) . '" y="' . ($yy + 4) . '" text-anchor="end">' . e($label($v)) . '</text>';
    }
    // Sumbu X tiap 3 jam
    $zone = new DateTimeZone('Asia/Jakarta');
    for ($t = (int) (ceil($t0 / 10800) * 10800); $t <= $t1; $t += 10800) {
        $local = (new DateTimeImmutable('@' . $t))->setTimezone($zone);
        echo '<text class="fc-axis" x="' . $x($t) . '" y="' . ($h - 10) . '" text-anchor="middle">' . e($local->format('H.i')) . '</text>';
    }
    // Ambang
    foreach ($thresholds as $sev => $t) {
        $v = (float) $t['value'];
        if ($v > $max || $v < $min) {
            continue;
        }
        $yy = $y($v);
        echo '<line class="fc-th fc-th-' . e($sev) . '" x1="' . $left . '" y1="' . $yy . '" x2="' . ($w - $right) . '" y2="' . $yy . '"/>';
    }
    // Rentang 90%
    if ($pts !== []) {
        $band = $line($pts, 'hi') . ' ' . $line(array_reverse($pts), 'lo');
        echo '<polygon class="fc-band" points="' . $band . '"/>';
    }
    // Sekarang
    $nx = $x($now);
    echo '<line class="fc-now" x1="' . $nx . '" y1="' . $top . '" x2="' . $nx . '" y2="' . ($h - $bottom) . '"/>';
    echo '<text class="fc-now-label" x="' . ($nx + 4) . '" y="' . ($top + 10) . '">Sekarang</text>';
    // Garis terukur & prediksi (prediksi disambung dari titik terukur terakhir)
    if (count($obs) > 1) {
        echo '<polyline class="fc-obs" points="' . $line($obs) . '"/>';
    }
    if ($pts !== []) {
        $joined = $obs === [] ? $pts : array_merge([end($obs)], $pts);
        echo '<polyline class="fc-pred" points="' . $line($joined) . '"/>';
        foreach ($pts as $p) {
            $tip = forecast_clock($p['iso']) . ': ' . number_format($p['v'], $d, ',', '.') . ' ' . $r['unit']
                . ' (' . number_format($p['lo'], $d, ',', '.') . '–' . number_format($p['hi'], $d, ',', '.') . ') · ' . ($levels[$p['level']] ?? $p['level']);
            echo '<circle class="fc-dot fc-dot-' . e($p['level']) . '" cx="' . $x($p['t']) . '" cy="' . $y($p['v']) . '" r="3.5"><title>' . e($tip) . '</title></circle>';
        }
    }
    echo '</svg>';
}

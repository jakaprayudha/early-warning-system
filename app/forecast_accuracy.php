<?php

declare(strict_types=1);

// Dashboard akurasi prediksi (Prediksi 24 jam › Akurasi): prediksi yang tersimpan di ews_forecasts
// dibandingkan dengan rata-rata per jam data terukur (forecast_hourly_observed).
//  - MAE per rentang jarak waktu (lead) 1–3, 4–6, 7–12, 13–24 jam
//  - Bias (rata-rata prediksi − aktual: positif = cenderung terlalu tinggi)
//  - Skill terhadap persistensi: 1 − MAE model / MAE "nilai saat prediksi dibuat dianggap tetap"
//  - Ketepatan level: persentase jam ketika level prediksi = level aktual (ambang yang sama)
//  - Tren MAE harian, dan grafik aktual vs prediksi 1–6 jam per stasiun

const FORECAST_ACCURACY_DAYS = 14;

function forecast_accuracy_buckets(): array
{
    return ['1–3 jam' => [1, 3], '4–6 jam' => [4, 6], '7–12 jam' => [7, 12], '13–24 jam' => [13, 24]];
}

// Statistik akurasi satu stasiun. $thresholds dalam satuan tampilan (mobile_station_thresholds).
function forecast_accuracy_station(string $type, array $station, array $thresholds, int $days = FORECAST_ACCURACY_DAYS): array
{
    $meta = forecast_meta()[$type];
    $now = time();
    $obs = forecast_hourly_observed((int) $station['id'], $type, $days + 2);
    $rows = [];
    try {
        $statement = db()->prepare(
            'SELECT issued_at, target_at, value FROM ews_forecasts
             WHERE ews_type = ? AND station_code = ? AND target_at BETWEEN ? AND ?
             ORDER BY target_at, issued_at'
        );
        $statement->execute([$type, (string) $station['code'], $now - $days * 86400, $now - 3600]);
        $rows = $statement->fetchAll();
    } catch (PDOException) {
        $rows = [];
    }

    $buckets = array_fill_keys(array_keys(forecast_accuracy_buckets()), ['abs' => 0.0, 'persist' => 0.0, 'n' => 0]);
    $sumAbs = 0.0;
    $sumErr = 0.0;
    $sumPersist = 0.0;
    $persistN = 0;
    $n = 0;
    $levelHit = 0;
    $daily = [];
    $short = []; // target → [lead, nilai] prediksi 1–6 jam dengan lead terpendek
    $zone = new DateTimeZone('Asia/Jakarta');
    foreach ($rows as $row) {
        $target = (int) $row['target_at'];
        $actual = $obs[$target] ?? null;
        if ($actual === null) {
            continue;
        }
        $issued = (int) $row['issued_at'];
        $lead = (int) round(($target - $issued) / 3600);
        if ($lead < 1 || $lead > 24) {
            continue;
        }
        $value = (float) $row['value'];
        $error = $value - $actual;
        $n++;
        $sumAbs += abs($error);
        $sumErr += $error;
        // Persistensi: nilai jam terakhir yang sudah lengkap saat prediksi dibuat.
        $base = $obs[$issued - 3600] ?? $obs[$issued] ?? null;
        foreach (forecast_accuracy_buckets() as $label => [$from, $to]) {
            if ($lead >= $from && $lead <= $to) {
                $buckets[$label]['abs'] += abs($error);
                $buckets[$label]['n']++;
                if ($base !== null) {
                    $buckets[$label]['persist'] += abs($base - $actual);
                }
                break;
            }
        }
        if ($base !== null) {
            $sumPersist += abs($base - $actual);
            $persistN++;
        }
        if ($thresholds === [] || forecast_level($value, $thresholds) === forecast_level($actual, $thresholds)) {
            $levelHit++;
        }
        $day = (new DateTimeImmutable('@' . $target))->setTimezone($zone)->format('Y-m-d');
        $daily[$day] ??= ['abs' => 0.0, 'n' => 0];
        $daily[$day]['abs'] += abs($error);
        $daily[$day]['n']++;
        if ($lead <= 6 && (!isset($short[$target]) || $lead < $short[$target][0])) {
            $short[$target] = [$lead, $value];
        }
    }
    ksort($daily);
    $mae = $n > 0 ? $sumAbs / $n : null;
    $persistMae = $persistN > 0 ? $sumPersist / $persistN : null;

    return [
        'type' => $type,
        'code' => (string) $station['code'],
        'name' => (string) $station['name'],
        'unit' => (string) $meta['unit'],
        'decimals' => (int) $meta['decimals'],
        'samples' => $n,
        'mae' => $mae,
        'bias' => $n > 0 ? $sumErr / $n : null,
        'persist_mae' => $persistMae,
        // Skill hanya bermakna bila persistensi tidak (hampir) sempurna, mis. sensor yang datar.
        'skill' => $mae !== null && $persistMae !== null && $persistMae > 1e-6 ? 1 - $mae / $persistMae : null,
        'level_hit' => $n > 0 ? $levelHit / $n : null,
        'buckets' => array_map(static fn(array $b): ?float => $b['n'] > 0 ? $b['abs'] / $b['n'] : null, $buckets),
        'bucket_n' => array_map(static fn(array $b): int => $b['n'], $buckets),
        'daily' => array_map(static fn(array $d): float => $d['abs'] / $d['n'], $daily),
        'thresholds' => $thresholds,
        'observed' => $obs,
        'short' => array_map(static fn(array $p): float => $p[1], $short),
    ];
}

function forecast_accuracy_fmt(?float $value, int $decimals, string $suffix = ''): string
{
    return $value === null ? '—' : forecast_fmt($value, $decimals + 1) . $suffix;
}

function forecast_accuracy_pct(?float $ratio): string
{
    return $ratio === null ? '—' : number_format($ratio * 100, 0, ',', '.') . '%';
}

// Kelas warna skill: hijau bila lebih baik dari persistensi, merah bila lebih buruk.
function forecast_accuracy_skill_class(?float $skill): string
{
    return $skill === null ? 'acc-none' : ($skill >= 0.1 ? 'acc-good' : ($skill > -0.1 ? 'acc-even' : 'acc-bad'));
}

// Batang kecil tren MAE harian (SVG tanpa gaya inline).
function forecast_accuracy_trend(array $daily): string
{
    if ($daily === []) {
        return '<small>belum ada</small>';
    }
    $max = max($daily) ?: 1.0;
    $count = count($daily);
    [$w, $h, $gap] = [max(40, $count * 9), 26, 2];
    $bar = ($w - $gap * ($count - 1)) / $count;
    $out = '<svg class="acc-trend" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" role="img" aria-label="Tren selisih rata-rata harian">';
    $i = 0;
    foreach ($daily as $day => $value) {
        $bh = max(1.5, round($value / $max * ($h - 2), 1));
        $out .= '<rect x="' . round($i * ($bar + $gap), 1) . '" y="' . round($h - $bh, 1) . '" width="' . round($bar, 1) . '" height="' . $bh . '" rx="1.5"><title>' . e($day . ': ± ' . number_format($value, 2, ',', '.')) . '</title></rect>';
        $i++;
    }

    return $out . '</svg>';
}

function render_forecast_accuracy(array $user, array $types, ?string $active, string $code): void
{
    $typeLabels = forecast_type_labels();
    $stats = [];
    foreach ($types as $type) {
        if ($active !== null && $type !== $active) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            try {
                $stats[] = forecast_accuracy_station($type, $station, mobile_station_thresholds($type, $station));
            } catch (Throwable $error) {
                error_log('[FORECAST ACCURACY] ' . $type . ' ' . ($station['code'] ?? '?') . ': ' . $error->getMessage());
            }
        }
    }
    usort($stats, static fn(array $a, array $b): int => [$a['type'], $a['name']] <=> [$b['type'], $b['name']]);
    $selected = null;
    foreach ($stats as $s) {
        if ($code !== '' && $s['code'] === $code) {
            $selected = $s;
        }
    }
    $withData = array_values(array_filter($stats, static fn(array $s): bool => $s['samples'] > 0));
    $samples = array_sum(array_column($stats, 'samples'));
    $skills = array_values(array_filter(array_column($withData, 'skill'), static fn($v): bool => $v !== null));
    $hits = array_values(array_filter(array_column($withData, 'level_hit'), static fn($v): bool => $v !== null));
    $better = count(array_filter($skills, static fn(float $v): bool => $v >= 0.1));
    $base = '/?page=dashboard&section=forecast&view=accuracy';
    ?>
    <section class="hazard-types-section forecast-page accuracy-page">
        <div class="section-heading">
            <div>
                <p class="eyebrow">PREDIKSI 24 JAM</p>
                <h2>Akurasi prediksi <span><?= count($withData) ?></span></h2>
                <p class="section-note">Prediksi yang pernah dibuat dibandingkan dengan data terukur per jam selama <?= FORECAST_ACCURACY_DAYS ?> hari terakhir. Semakin kecil selisihnya, semakin akurat.</p>
            </div>
            <a class="export-link" href="/?page=dashboard&amp;section=forecast<?= $active !== null ? '&amp;type=' . e($active) : '' ?>">← Prediksi</a>
        </div>

        <div class="weather-summary">
            <article><span>Stasiun dengan data</span><strong><?= count($withData) ?> / <?= count($stats) ?></strong></article>
            <article><span>Pasangan prediksi–aktual</span><strong><?= number_format($samples, 0, ',', '.') ?></strong></article>
            <article><span>Lebih baik dari persistensi</span><strong><?= $skills === [] ? '—' : $better . ' / ' . count($skills) ?></strong></article>
            <article><span>Ketepatan level (rata-rata)</span><strong><?= $hits === [] ? '—' : e(forecast_accuracy_pct(array_sum($hits) / count($hits))) ?></strong></article>
        </div>

        <?php if (count($types) > 1): ?>
            <nav class="fc-tabs" aria-label="Jenis EWS">
                <a class="<?= $active === null ? 'is-active' : '' ?>" href="<?= e($base) ?>">Semua</a>
                <?php foreach ($types as $t): ?>
                    <a class="<?= $active === $t ? 'is-active' : '' ?>" href="<?= e($base . '&type=' . $t) ?>"><?= e($typeLabels[$t]) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <?php if ($selected !== null): render_forecast_accuracy_chart($selected); endif; ?>

        <div class="reading-table-wrap">
            <table class="reading-table fc-table acc-table">
                <thead><tr>
                    <th>Stasiun</th><th>Jenis</th>
                    <?php foreach (array_keys(forecast_accuracy_buckets()) as $label): ?><th>Selisih <?= e($label) ?></th><?php endforeach; ?>
                    <th>Bias</th><th>vs persistensi</th><th>Ketepatan level</th><th>Tren harian</th><th></th>
                </tr></thead>
                <tbody>
                <?php if ($stats === []): ?><tr><td colspan="11">Belum ada stasiun.</td></tr><?php endif; ?>
                <?php foreach ($stats as $s):
                    $href = $base . ($active !== null ? '&type=' . rawurlencode($active) : '') . '&code=' . rawurlencode($s['code']);
                ?>
                    <tr class="<?= $selected !== null && $selected['code'] === $s['code'] ? 'acc-selected' : '' ?>">
                        <td><strong><?= e($s['name']) ?></strong><small><?= e($s['code']) ?> · <?= number_format($s['samples'], 0, ',', '.') ?> pasangan</small></td>
                        <td><?= e($typeLabels[$s['type']] ?? $s['type']) ?></td>
                        <?php foreach ($s['buckets'] as $label => $mae): ?>
                            <td><?= $mae === null ? '—' : '± ' . e(forecast_accuracy_fmt($mae, $s['decimals'])) . ' <small>' . e($s['unit']) . '</small>' ?></td>
                        <?php endforeach; ?>
                        <?php $even = $s['bias'] !== null && abs($s['bias']) < 0.5 * 10 ** -($s['decimals'] + 1); ?>
                        <td><?= $s['bias'] === null ? '—' : e(($s['bias'] > 0 && !$even ? '+' : '') . forecast_accuracy_fmt($even ? 0.0 : $s['bias'], $s['decimals'])) . '<small>' . ($even ? 'seimbang' : ($s['bias'] > 0 ? 'cenderung tinggi' : 'cenderung rendah')) . '</small>' ?></td>
                        <td><span class="acc-skill <?= forecast_accuracy_skill_class($s['skill']) ?>"><?= $s['skill'] === null ? '—' : e(($s['skill'] > 0 ? '+' : '') . forecast_accuracy_pct($s['skill'])) ?></span></td>
                        <td><?= e(forecast_accuracy_pct($s['level_hit'])) ?></td>
                        <td><?= forecast_accuracy_trend($s['daily']) ?></td>
                        <td><?= $s['samples'] > 0 ? '<a class="fc-open" href="' . e($href) . '#acc-chart">Grafik →</a>' : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="scope-hint">Selisih = rata-rata selisih absolut prediksi dengan data aktual, dikelompokkan menurut jarak waktu prediksi. Bias positif berarti prediksi cenderung lebih tinggi dari kenyataan. "vs persistensi" membandingkan dengan cara paling sederhana (menganggap nilai saat prediksi dibuat tidak berubah): positif berarti model lebih akurat. Ketepatan level = persentase jam ketika level prediksi (Normal/Waspada/Siaga/Awas) sama dengan level terukur. Prediksi baru tersimpan sejak tabel <code>ews_forecasts</code> dibuat dan cron prediksi berjalan.</p>
    </section>
    <?php
}

// Grafik aktual vs prediksi 1–6 jam (lead terpendek per jam) untuk 72 jam terakhir yang punya data.
function render_forecast_accuracy_chart(array $s): void
{
    $now = time();
    $from = $now - 72 * 3600;
    $obs = array_filter($s['observed'], static fn(int $t): bool => $t >= $from, ARRAY_FILTER_USE_KEY);
    $fc = array_filter($s['short'], static fn(int $t): bool => $t >= $from, ARRAY_FILTER_USE_KEY);
    echo '<article class="panel fc-chart-card acc-chart" id="acc-chart"><div class="panel-heading"><div><h2>' . e($s['name']) . '</h2><p class="section-note">Data terukur vs prediksi 1–6 jam sebelumnya, 72 jam terakhir (' . e($s['unit']) . ')</p></div></div>';
    if ($obs === [] || $fc === []) {
        echo '<p class="scope-hint">Belum cukup data untuk grafik.</p></article>';

        return;
    }
    $values = array_merge(array_values($obs), array_values($fc));
    foreach ($s['thresholds'] as $sev => $t) {
        if ($sev === 'watch' || (float) $t['value'] <= max($values) * 1.3) {
            $values[] = (float) $t['value'];
        }
    }
    $min = min(0.0, min($values));
    $max = max($values);
    $max += ($max - $min) * 0.08 ?: 1.0;
    $t0 = min(array_merge(array_keys($obs), array_keys($fc)));
    $t1 = max(array_merge(array_keys($obs), array_keys($fc)));
    [$w, $h, $left, $right, $top, $bottom] = [960, 260, 52, 16, 12, 28];
    $x = static fn(int $t): float => round($left + ($t - $t0) / max(1, $t1 - $t0) * ($w - $left - $right), 1);
    $y = static fn(float $v): float => round($top + ($max - $v) / max(1e-9, $max - $min) * ($h - $top - $bottom), 1);
    $path = static function (array $series) use ($x, $y): string {
        $out = '';
        $prev = null;
        foreach ($series as $t => $v) {
            $out .= ($prev !== null && $t - $prev <= 3600 ? ' L' : ' M') . $x($t) . ',' . $y($v);
            $prev = $t;
        }

        return trim($out);
    };
    $label = static fn(float $v): string => number_format($v, $max - $min < 3 ? 2 : ($max - $min < 30 ? 1 : 0), ',', '.');
    echo '<svg class="fc-svg" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . e('Grafik data terukur dan prediksi ' . $s['name']) . '">';
    for ($i = 0; $i <= 4; $i++) {
        $v = $min + ($max - $min) * $i / 4;
        echo '<line class="fc-grid" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/><text class="fc-axis" x="' . ($left - 6) . '" y="' . ($y($v) + 4) . '" text-anchor="end">' . e($label($v)) . '</text>';
    }
    $zone = new DateTimeZone('Asia/Jakarta');
    for ($t = intdiv($t0, 43200) * 43200 + 43200; $t < $t1; $t += 43200) {
        $local = (new DateTimeImmutable('@' . $t))->setTimezone($zone);
        echo '<text class="fc-axis" x="' . $x($t) . '" y="' . ($h - 8) . '" text-anchor="middle">' . e($local->format('d/m H.i')) . '</text>';
    }
    foreach ($s['thresholds'] as $sev => $t) {
        $v = (float) $t['value'];
        if ($v <= $max && $v >= $min) {
            echo '<line class="fc-th fc-th-' . e((string) $sev) . '" x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/>';
        }
    }
    echo '<path class="acc-obs" d="' . $path($obs) . '"/>';
    echo '<path class="acc-fc" d="' . $path($fc) . '"/>';
    echo '</svg><ul class="fc-legend acc-legend"><li class="acc-l-obs">Terukur (rata-rata per jam)</li><li class="acc-l-fc">Prediksi 1–6 jam sebelumnya</li><li class="acc-l-th">Ambang</li></ul></article>';
}

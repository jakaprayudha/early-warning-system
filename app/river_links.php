<?php

declare(strict_types=1);

// Peringatan hulu → hilir antar stasiun sungai.
// Admin mencatat pasangan stasiun hulu → stasiun hilir (atau tempat bernama tanpa alat, dengan jeda manual).
// Jeda rambat dipelajari dari riwayat: korelasi silang perubahan tinggi muka air per jam (lag 0–12 jam)
// selama RIVER_LINK_HISTORY_DAYS hari; kemiringan regresi memberi perkiraan besarnya kenaikan di hilir.
// Bila hulu sedang naik signifikan (atau sudah Waspada), sistem menampilkan perkiraan jam tiba di hilir.

const RIVER_LINK_HISTORY_DAYS = 30;
const RIVER_LINK_MAX_LAG = 12;
const RIVER_LINK_CACHE_SECONDS = 6 * 3600;

function river_links_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT 1 FROM river_links LIMIT 1');
            $ready = true;
        } catch (PDOException) {
            $ready = false;
        }
    }

    return $ready;
}

function river_links_all(bool $activeOnly = true): array
{
    if (!river_links_ready()) {
        return [];
    }

    return db()->query('SELECT * FROM river_links' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY id')->fetchAll();
}

// Stasiun sungai yang boleh dilihat pengguna, kunci = kode.
function river_link_stations(array $user): array
{
    $out = [];
    if (!user_can_view_ews($user, 'river')) {
        return $out;
    }
    foreach (ews_stations_for($user, 'river') as $station) {
        $out[(string) $station['code']] = $station;
    }

    return $out;
}

function river_link_add(array $user, string $up, string $down, string $downName, string $lag, string $note): void
{
    $stations = river_link_stations($user);
    if (!isset($stations[$up])) {
        throw new InvalidArgumentException('Pilih stasiun hulu.');
    }
    $down = $down === '' ? null : $down;
    if ($down !== null && !isset($stations[$down])) {
        throw new InvalidArgumentException('Stasiun hilir tidak ditemukan.');
    }
    if ($down === $up) {
        throw new InvalidArgumentException('Stasiun hulu dan hilir harus berbeda.');
    }
    $downName = trim($downName);
    if ($down === null && $downName === '') {
        throw new InvalidArgumentException('Pilih stasiun hilir atau tulis nama tempat di hilir.');
    }
    if (mb_strlen($downName) > 120 || mb_strlen($note) > 200) {
        throw new InvalidArgumentException('Nama tempat maksimal 120 karakter dan catatan maksimal 200 karakter.');
    }
    $lag = trim(str_replace(',', '.', $lag));
    if ($lag !== '' && (!is_numeric($lag) || (float) $lag < 0 || (float) $lag > 48)) {
        throw new InvalidArgumentException('Jeda manual harus 0–48 jam.');
    }
    if ($down === null && $lag === '') {
        throw new InvalidArgumentException('Tempat tanpa stasiun membutuhkan jeda manual (jam).');
    }
    db()->prepare('INSERT INTO river_links (upstream_code, downstream_code, downstream_name, manual_lag_hours, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$up, $down, $downName, $lag === '' ? null : round((float) $lag, 1), trim($note), (int) $user['id'], time()]);
}

function river_link_delete(int $id): void
{
    db()->prepare('DELETE FROM river_links WHERE id = ?')->execute([$id]);
}

// Perubahan per jam dari deret rata-rata per jam (hanya jam yang berurutan).
function river_link_diffs(array $series): array
{
    $out = [];
    foreach ($series as $t => $v) {
        if (isset($series[$t - 3600])) {
            $out[$t] = $v - $series[$t - 3600];
        }
    }

    return $out;
}

// Korelasi silang perubahan hulu (t) vs hilir (t + lag); hasil: lag terbaik, korelasi, kemiringan, sampel.
function river_link_learn(array $upObs, array $downObs, ?float $manualLag): array
{
    $du = river_link_diffs($upObs);
    $dd = river_link_diffs($downObs);
    $best = null;
    $lags = $manualLag === null ? range(0, RIVER_LINK_MAX_LAG) : [(int) round($manualLag)];
    foreach ($lags as $lag) {
        $x = [];
        $y = [];
        foreach ($du as $t => $v) {
            $w = $dd[$t + $lag * 3600] ?? null;
            if ($w !== null) {
                $x[] = $v;
                $y[] = $w;
            }
        }
        $n = count($x);
        if ($n < 48) {
            continue;
        }
        $mx = array_sum($x) / $n;
        $my = array_sum($y) / $n;
        $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sxy += ($x[$i] - $mx) * ($y[$i] - $my);
            $sxx += ($x[$i] - $mx) ** 2;
            $syy += ($y[$i] - $my) ** 2;
        }
        if ($sxx <= 1e-9 || $syy <= 1e-9) {
            continue;
        }
        $corr = $sxy / sqrt($sxx * $syy);
        if ($best === null || $corr > $best['corr']) {
            $best = ['lag' => $lag, 'corr' => $corr, 'gain' => max(0.0, $sxy / $sxx), 'samples' => $n];
        }
    }

    return $best ?? ['lag' => null, 'corr' => null, 'gain' => null, 'samples' => 0];
}

function river_link_strength(?float $corr): array
{
    return match (true) {
        $corr === null => ['none', 'Data belum cukup'],
        $corr >= 0.5 => ['strong', 'Kuat'],
        $corr >= 0.3 => ['medium', 'Sedang'],
        default => ['weak', 'Lemah'],
    };
}

// Analisis satu hubungan: jeda, keterkaitan, status hulu saat ini, dan perkiraan di hilir.
function river_link_status(array $link, array $stations, int $now): ?array
{
    $up = $stations[(string) $link['upstream_code']] ?? null;
    if ($up === null) {
        return null;
    }
    $down = $link['downstream_code'] !== null ? ($stations[(string) $link['downstream_code']] ?? null) : null;
    if ($link['downstream_code'] !== null && $down === null) {
        return null; // stasiun hilir di luar akses pengguna
    }
    $manual = $link['manual_lag_hours'] === null ? null : (float) $link['manual_lag_hours'];
    $upObs = forecast_hourly_observed((int) $up['id'], 'river', RIVER_LINK_HISTORY_DAYS);

    // Pelajari jeda (di-cache, karena butuh riwayat 30 hari dua stasiun).
    $learned = ['lag' => null, 'corr' => null, 'gain' => null, 'samples' => 0];
    if ($down !== null) {
        $file = forecast_cache_dir() . '/river-link-' . hash('sha256', $link['id'] . '|' . $link['upstream_code'] . '|' . $link['downstream_code'] . '|' . ($manual ?? '-')) . '.json';
        $cached = is_file($file) && filemtime($file) >= $now - RIVER_LINK_CACHE_SECONDS ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($cached)) {
            $learned = $cached;
        } else {
            $learned = river_link_learn($upObs, forecast_hourly_observed((int) $down['id'], 'river', RIVER_LINK_HISTORY_DAYS), $manual);
            @file_put_contents($file, json_encode($learned), LOCK_EX);
        }
    }
    // Jeda dari data hanya dipakai bila keterkaitannya minimal sedang; jika lemah, isi jeda manual.
    $reliable = $learned['lag'] !== null && $learned['corr'] !== null && (float) $learned['corr'] >= 0.3;
    $lag = $manual ?? ($reliable ? (float) $learned['lag'] : null);

    // Kondisi hulu sekarang: nilai terakhir, kenaikan 3 jam, dan apakah kenaikan itu luar biasa.
    $upThresholds = mobile_station_thresholds('river', $up);
    $latest = forecast_latest_observed((int) $up['id'], 'river');
    $fresh = $latest !== null && $latest['t'] >= $now - 3 * 3600;
    $hours = array_keys($upObs);
    $lastHour = $hours === [] ? null : max($hours);
    $rise3 = $lastHour !== null && isset($upObs[$lastHour - 3 * 3600]) ? $upObs[$lastHour] - $upObs[$lastHour - 3 * 3600] : null;
    $changes = [];
    foreach ($upObs as $t => $v) {
        if (isset($upObs[$t - 3 * 3600])) {
            $changes[] = $v - $upObs[$t - 3 * 3600];
        }
    }
    $sd = 0.0;
    if (count($changes) > 24) {
        $mean = array_sum($changes) / count($changes);
        $sd = sqrt(array_sum(array_map(static fn(float $c): float => ($c - $mean) ** 2, $changes)) / count($changes));
    }
    $upLevel = $fresh ? forecast_level((float) $latest['v'], $upThresholds) : 'offline';
    $rising = $fresh && $rise3 !== null && $rise3 > 0 && $rise3 >= max(2.0, 2 * $sd);
    $active = $fresh && ($rising || forecast_rank($upLevel) >= forecast_rank('watch'));

    // Perkiraan di hilir: jam tiba dan besar kenaikan (kemiringan × kenaikan hulu 3 jam).
    $eta = $active && $lag !== null ? (int) $latest['t'] + (int) round($lag * 3600) : null;
    $downLatest = $down !== null ? forecast_latest_observed((int) $down['id'], 'river') : null;
    $expectedRise = $active && $rise3 !== null && $rise3 > 0 && $learned['gain'] !== null ? $learned['gain'] * $rise3 : null;
    $downThresholds = $down !== null ? mobile_station_thresholds('river', $down) : [];
    $projected = $expectedRise !== null && $downLatest !== null ? (float) $downLatest['v'] + $expectedRise : null;

    return [
        'id' => (int) $link['id'],
        'up_code' => (string) $up['code'],
        'up_name' => (string) $up['name'],
        'down_code' => $down !== null ? (string) $down['code'] : null,
        'down_name' => $down !== null ? (string) $down['name'] : (string) $link['downstream_name'],
        'down_place' => (string) $link['downstream_name'],
        'note' => (string) $link['note'],
        'manual_lag' => $manual,
        'lag' => $lag,
        'learned_lag' => $learned['lag'] === null ? null : (float) $learned['lag'],
        'corr' => $learned['corr'] === null ? null : (float) $learned['corr'],
        'gain' => $learned['gain'] === null ? null : (float) $learned['gain'],
        'samples' => (int) $learned['samples'],
        'up_value' => $fresh ? (float) $latest['v'] : null,
        'up_level' => $upLevel,
        'rise3' => $rise3,
        'rising' => $rising,
        'active' => $active,
        'eta' => $eta,
        'down_value' => $downLatest !== null ? (float) $downLatest['v'] : null,
        'expected_rise' => $expectedRise,
        'projected' => $projected,
        'projected_level' => $projected !== null && $downThresholds !== [] ? forecast_level($projected, $downThresholds) : null,
    ];
}

// Semua hubungan yang terlihat pengguna, yang sedang aktif (hulu naik) lebih dulu.
function river_links_status_for(array $user): array
{
    $stations = river_link_stations($user);
    if ($stations === []) {
        return [];
    }
    $now = time();
    $out = [];
    foreach (river_links_all() as $link) {
        try {
            $status = river_link_status($link, $stations, $now);
        } catch (Throwable $error) {
            error_log('[RIVER LINK] #' . $link['id'] . ': ' . $error->getMessage());
            $status = null;
        }
        if ($status !== null) {
            $out[] = $status;
        }
    }
    usort($out, static fn(array $a, array $b): int => [$b['active'], $a['eta'] ?? PHP_INT_MAX] <=> [$a['active'], $b['eta'] ?? PHP_INT_MAX]);

    return $out;
}

function river_link_lag_text(?float $lag): string
{
    if ($lag === null) {
        return '—';
    }
    if ($lag < 1) {
        return '< 1 jam';
    }

    return rtrim(rtrim(number_format($lag, 1, ',', ''), '0'), ',') . ' jam';
}

// Kalimat singkat perkiraan untuk satu hubungan yang aktif.
function river_link_sentence(array $s): string
{
    $rise = $s['rise3'] !== null && $s['rise3'] > 0 ? 'naik ' . forecast_fmt($s['rise3'], 1) . ' cm dalam 3 jam' : 'berada di level ' . (forecast_level_labels()[$s['up_level']] ?? $s['up_level']);
    $text = 'Air di ' . $s['up_name'] . ' ' . $rise . '.';
    if ($s['eta'] !== null) {
        $text .= ' Perkiraan tiba di ' . $s['down_name'] . ' sekitar ' . forecast_clock(forecast_iso($s['eta'])) . ' (±' . river_link_lag_text($s['lag']) . ' setelah hulu)';
        if ($s['expected_rise'] !== null && $s['expected_rise'] >= 0.5) {
            $text .= ', kenaikan sekitar ' . forecast_fmt($s['expected_rise'], 1) . ' cm';
        }
        $text .= '.';
    }

    return $text;
}

function handle_river_links_post(array $user): never
{
    $back = '/?page=dashboard&section=forecast&view=upstream';
    if (!csrf_is_valid()) {
        flash('error', 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.');
        redirect_to($back);
    }
    try {
        if (!user_has_permission($user, 'manage_master_data') && $user['role'] !== 'system_admin') {
            throw new InvalidArgumentException('Anda tidak memiliki izin mengubah hubungan hulu–hilir.');
        }
        if (post_value('action') === 'delete') {
            river_link_delete((int) post_value('id'));
            flash('message', 'Hubungan hulu–hilir dihapus.');
        } else {
            river_link_add($user, post_value('upstream'), post_value('downstream'), post_value('downstream_name'), post_value('lag'), post_value('note'));
            flash('message', 'Hubungan hulu–hilir ditambahkan. Jeda dipelajari dari riwayat data.');
        }
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    } catch (PDOException $error) {
        error_log('[RIVER LINK] ' . $error->getMessage());
        flash('error', 'Tabel hulu–hilir belum ada. Jalankan php bin/migrate.php di server.');
    }
    redirect_to($back);
}

function render_river_links_page(array $user): void
{
    $levels = forecast_level_labels();
    $stations = river_link_stations($user);
    $canManage = user_has_permission($user, 'manage_master_data') || $user['role'] === 'system_admin';
    $statuses = river_links_status_for($user);
    $message = flash('message');
    $error = flash('error');
    $csrf = e(csrf_token());
    $active = array_values(array_filter($statuses, static fn(array $s): bool => $s['active']));
    ?>
    <section class="hazard-types-section forecast-page upstream-page">
        <div class="section-heading">
            <div>
                <p class="eyebrow">PREDIKSI 24 JAM</p>
                <h2>Hulu → hilir <span><?= count($statuses) ?></span></h2>
                <p class="section-note">Saat air naik di stasiun hulu, sistem memperkirakan kapan kenaikan itu tiba di hilir. Jeda rambat dipelajari dari riwayat <?= RIVER_LINK_HISTORY_DAYS ?> hari kedua stasiun (atau diisi manual).</p>
            </div>
            <a class="export-link" href="/?page=dashboard&amp;section=forecast">← Prediksi</a>
        </div>
        <?php render_notices($message, $error); ?>
        <?php if (!river_links_ready()): ?>
            <div class="admin-error" role="alert">Tabel hulu–hilir belum ada. Jalankan <code>php bin/migrate.php</code> di server.</div>
        <?php endif; ?>

        <div class="fc-callout fc-callout-<?= $active !== [] ? 'risk' : 'calm' ?>" role="status">
            <?php if ($active !== []): ?>
                <strong><?= count($active) ?> kenaikan di hulu sedang menuju hilir.</strong>
                <?php foreach ($active as $s): ?><span><?= e(river_link_sentence($s)) ?></span><?php endforeach; ?>
            <?php else: ?>
                <strong>Tidak ada kenaikan berarti di stasiun hulu saat ini.</strong>
            <?php endif; ?>
        </div>

        <div class="reading-table-wrap">
            <table class="reading-table fc-table upstream-table">
                <thead><tr><th>Hulu</th><th>Hilir</th><th>Jeda rambat</th><th>Keterkaitan</th><th>Hulu sekarang</th><th>Perkiraan di hilir</th><?php if ($canManage): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php if ($statuses === []): ?><tr><td colspan="<?= $canManage ? 7 : 6 ?>">Belum ada hubungan hulu–hilir<?= $canManage ? '. Tambahkan di bawah.' : '.' ?></td></tr><?php endif; ?>
                <?php foreach ($statuses as $s): [$strengthKey, $strength] = river_link_strength($s['corr']); ?>
                    <tr class="<?= $s['active'] ? 'upstream-active' : '' ?>">
                        <td><strong><?= e($s['up_name']) ?></strong><small><?= e($s['up_code']) ?></small></td>
                        <td><strong><?= e($s['down_name']) ?></strong><small><?= $s['down_code'] !== null ? e($s['down_code']) : 'tempat tanpa stasiun' ?><?= $s['note'] !== '' ? ' · ' . e($s['note']) : '' ?></small></td>
                        <td><strong><?= $s['lag'] === null ? 'Belum jelas' : e(river_link_lag_text($s['lag'])) ?></strong><small><?= $s['manual_lag'] !== null ? 'diisi manual' : ($s['lag'] !== null ? 'dipelajari dari data' : ($s['learned_lag'] !== null ? 'keterkaitan lemah; isi jeda manual' : 'data belum cukup')) ?></small></td>
                        <td><span class="acc-skill upstream-<?= e($strengthKey) ?>"><?= e($strength) ?></span><small><?= $s['corr'] !== null ? 'r = ' . e(number_format($s['corr'], 2, ',', '.')) . ' · ' . number_format($s['samples'], 0, ',', '.') . ' jam' : '' ?></small></td>
                        <td><?= $s['up_value'] === null ? '<small>tidak ada data terbaru</small>' : e(forecast_fmt($s['up_value'], 1)) . ' cm <span class="weather-level river-' . e($s['up_level']) . '">' . e($levels[$s['up_level']] ?? $s['up_level']) . '</span><small>' . ($s['rise3'] === null ? '' : e(($s['rise3'] >= 0 ? '+' : '') . forecast_fmt($s['rise3'], 1)) . ' cm / 3 jam') . ($s['rising'] ? ' · naik cepat' : '') . '</small>' ?></td>
                        <td><?php if (!$s['active']): ?><small>Tidak ada kenaikan yang menuju hilir</small>
                            <?php else: ?><strong><?= $s['eta'] === null ? 'Jeda belum diketahui' : e(forecast_clock(forecast_iso($s['eta']))) ?></strong>
                                <small><?= $s['expected_rise'] !== null ? 'naik ± ' . e(forecast_fmt($s['expected_rise'], 1)) . ' cm' : '' ?><?= $s['projected'] !== null ? ' → ' . e(forecast_fmt($s['projected'], 1)) . ' cm' . ($s['projected_level'] !== null ? ' (' . e($levels[$s['projected_level']] ?? '') . ')' : '') : '' ?></small>
                            <?php endif; ?></td>
                        <?php if ($canManage): ?>
                            <td><form method="post" action="/?page=dashboard&amp;section=forecast&amp;view=upstream" class="upstream-delete">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                <button type="submit" class="danger-button">Hapus</button></form></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($canManage && count($stations) > 0): ?>
            <details class="panel fr-create" <?= $statuses === [] ? 'open' : '' ?>>
                <summary>+ Tambah hubungan hulu → hilir</summary>
                <form method="post" action="/?page=dashboard&amp;section=forecast&amp;view=upstream" class="fr-create-form">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="add">
                    <label>Stasiun hulu
                        <select name="upstream" required><option value="">Pilih…</option>
                            <?php foreach ($stations as $code => $st): ?><option value="<?= e($code) ?>"><?= e($st['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label>Stasiun hilir <small>(kosongkan bila hilir berupa tempat tanpa alat)</small>
                        <select name="downstream"><option value="">— tempat tanpa stasiun —</option>
                            <?php foreach ($stations as $code => $st): ?><option value="<?= e($code) ?>"><?= e($st['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label>Nama tempat di hilir <small>(wajib bila tanpa stasiun, mis. Desa Bagan Serdang)</small>
                        <input type="text" name="downstream_name" maxlength="120">
                    </label>
                    <label>Jeda manual (jam) <small>(opsional; kosong = dipelajari dari data)</small>
                        <input type="text" name="lag" inputmode="decimal" maxlength="5" placeholder="Mis. 3">
                    </label>
                    <label class="fr-wide">Catatan <small>(opsional)</small>
                        <input type="text" name="note" maxlength="200" placeholder="Mis. satu aliran Sungai Belawan">
                    </label>
                    <div class="fr-wide fr-create-actions"><button type="submit" class="save-button">Simpan hubungan</button>
                        <small>Jeda dipelajari dari korelasi perubahan tinggi air per jam (0–<?= RIVER_LINK_MAX_LAG ?> jam). Hasilnya diperbarui tiap 6 jam.</small></div>
                </form>
            </details>
        <?php endif; ?>
        <p class="scope-hint">"Naik cepat" = kenaikan 3 jam di hulu lebih dari dua kali variasi normalnya (minimal 2 cm). Keterkaitan kuat (r ≥ 0,5) berarti kenaikan di hulu biasanya diikuti kenaikan di hilir setelah jeda tersebut. Perkiraan bersifat indikatif; tetap pantau data terukur di hilir.</p>
    </section>
    <?php
}

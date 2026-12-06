<?php

declare(strict_types=1);

// Halaman web: Laporan lapangan (field_reports.php) dan SOP & checklist (sop.php).

function field_ops_time(?int $ts): string
{
    if ($ts === null) {
        return '—';
    }

    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('d/m/Y H.i');
}

function field_ops_tables_ready(array $tables): bool
{
    try {
        foreach ($tables as $table) {
            db()->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
        }

        return true;
    } catch (PDOException $missing) {
        if ((int) ($missing->errorInfo[1] ?? 0) !== 1146) {
            throw $missing;
        }
        echo '<div class="hazard-admin"><div class="admin-error" role="alert">Tabel fitur ini belum ada di database. Jalankan migrasi di server: <code>php bin/migrate.php</code>, lalu muat ulang halaman.</div></div>';

        return false;
    }
}

function render_field_reports_page(array $user, ?string $message, ?string $error): void
{
    if (!field_ops_tables_ready(['field_reports'])) {
        return;
    }
    $statuses = field_report_statuses();
    $categories = field_report_categories();
    $levels = field_report_level_labels();
    $types = sop_type_labels();
    $status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : null;
    $type = is_string($_GET['type'] ?? null) && isset($types[$_GET['type']]) ? $_GET['type'] : null;
    $rows = field_report_list($user, array_filter(['status' => $status, 'type' => $type]), 60);
    $counts = field_report_counts($user);
    $canHandle = user_has_permission($user, 'handle_alerts');
    $tone = ['new' => 'approval-pending', 'in_progress' => 'approval-draft', 'resolved' => 'approval-approved'];
    $link = static fn(?string $s, ?string $t): string => '/?page=dashboard&section=field-reports' . ($s ? '&status=' . $s : '') . ($t ? '&type=' . $t : '');
    $csrf = e(csrf_token());
    ?>
    <section class="hazard-types-section field-reports-page">
        <div class="section-heading">
            <div>
                <p class="eyebrow">DARI LAPANGAN</p>
                <h2>Laporan lapangan <span><?= array_sum($counts) ?></span></h2>
                <p class="section-note">Kondisi yang dikirim petugas dan perangkat desa dari aplikasi mobile (foto, catatan, tingkat yang terlihat, lokasi GPS). Laporan baru dikirim sebagai push ke petugas penanganan.</p>
            </div>
            <a class="export-link" href="<?= e($link($status, $type)) ?>">Muat ulang ↻</a>
        </div>
        <?php render_notices($message, $error); ?>
        <div class="weather-summary fr-summary">
            <?php foreach ($statuses as $key => $label): ?>
                <a class="fr-kpi<?= $status === $key ? ' is-active' : '' ?>" href="<?= e($link($status === $key ? null : $key, $type)) ?>"><span><?= e($label) ?></span><strong><?= (int) $counts[$key] ?></strong></a>
            <?php endforeach; ?>
        </div>
        <nav class="fc-tabs" aria-label="Jenis EWS">
            <a class="<?= $type === null ? 'is-active' : '' ?>" href="<?= e($link($status, null)) ?>">Semua jenis</a>
            <?php foreach ($types as $key => $label): if (!user_can_view_ews($user, $key)) { continue; } ?>
                <a class="<?= $type === $key ? 'is-active' : '' ?>" href="<?= e($link($status, $key)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($rows === []): ?>
            <div class="panel hazard-empty"><strong>Belum ada laporan</strong><p>Laporan dikirim dari aplikasi mobile: detail stasiun → Kirim laporan lapangan.</p></div>
        <?php else: ?>
            <div class="fr-grid">
                <?php foreach ($rows as $r): ?>
                    <article class="panel fr-card fr-<?= e((string) $r['status']) ?>" id="laporan-<?= (int) $r['id'] ?>">
                        <?php if ($r['photo_path'] !== null): $photo = '/?page=mobile-api&action=report-photo&id=' . (int) $r['id']; ?>
                            <a class="fr-photo" href="<?= e($photo) ?>" target="_blank" rel="noopener"><img src="<?= e($photo) ?>" alt="Foto laporan #<?= (int) $r['id'] ?>" loading="lazy"></a>
                        <?php endif; ?>
                        <div class="fr-body">
                            <header>
                                <div><strong><?= e($categories[$r['category']] ?? $r['category']) ?></strong>
                                    <?php if ($r['observed_level'] !== null): ?><span class="weather-level river-<?= e((string) $r['observed_level']) ?>"><?= e($levels[$r['observed_level']]) ?></span><?php endif; ?></div>
                                <span class="status-pill <?= e($tone[$r['status']] ?? '') ?>"><?= e($statuses[$r['status']] ?? $r['status']) ?></span>
                            </header>
                            <p class="fr-station"><?= e((string) $r['station_name']) ?> <small><?= e($types[$r['ews_type']] ?? $r['ews_type']) ?> · <?= e((string) $r['station_code']) ?></small></p>
                            <?php if ($r['note'] !== ''): ?><p class="fr-note"><?= nl2br(e((string) $r['note'])) ?></p><?php endif; ?>
                            <dl class="fr-facts">
                                <?php if ($r['observed_value'] !== null): ?><div><dt>Nilai terlihat</dt><dd><?= e(rtrim(rtrim(number_format((float) $r['observed_value'], 3, ',', '.'), '0'), ',')) ?></dd></div><?php endif; ?>
                                <div><dt>Pelapor</dt><dd><?= e((string) ($r['reporter_name'] ?? 'Akun dihapus')) ?></dd></div>
                                <div><dt>Waktu</dt><dd><?= e(field_ops_time((int) $r['created_at'])) ?></dd></div>
                                <?php if ($r['latitude'] !== null): ?><div><dt>Lokasi pelapor</dt><dd><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e($r['latitude'] . ',' . $r['longitude']) ?>" target="_blank" rel="noopener"><?= e(number_format((float) $r['latitude'], 5, '.', '') . ', ' . number_format((float) $r['longitude'], 5, '.', '')) ?></a><?= $r['accuracy_m'] !== null ? ' <small>±' . (int) $r['accuracy_m'] . ' m</small>' : '' ?></dd></div><?php endif; ?>
                                <?php if ($r['handler_name'] !== null): ?><div><dt>Ditangani</dt><dd><?= e((string) $r['handler_name']) ?> · <?= e(field_ops_time((int) $r['handled_at'])) ?></dd></div><?php endif; ?>
                            </dl>
                            <?php if (($r['response_note'] ?? '') !== ''): ?><p class="fr-response"><b>Tindak lanjut:</b> <?= nl2br(e((string) $r['response_note'])) ?></p><?php endif; ?>
                            <?php if ($canHandle): ?>
                                <form class="fr-handle" method="post" action="<?= e($link($status, $type)) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                    <select name="status" aria-label="Status laporan">
                                        <?php foreach ($statuses as $key => $label): ?><option value="<?= e($key) ?>" <?= $r['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                                    </select>
                                    <input name="note" maxlength="2000" placeholder="Catatan tindak lanjut (opsional)">
                                    <button class="save-button" type="submit">Simpan</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p class="scope-hint">Menampilkan maks. 60 laporan terbaru sesuai wilayah dan titik EWS yang boleh Anda lihat. Foto disimpan di server tanpa metadata lokasi.</p>
    </section>
    <?php
}

function render_sop_page(array $user, ?string $message, ?string $error): void
{
    if (!field_ops_tables_ready(['sop_steps', 'sop_runs', 'sop_checks'])) {
        return;
    }
    $types = sop_type_labels();
    $levels = sop_levels();
    $type = is_string($_GET['type'] ?? null) && isset($types[$_GET['type']]) ? $_GET['type'] : 'river';
    $canEdit = user_has_permission($user, 'manage_master_data');
    $steps = sop_steps($type, null, false);
    $byLevel = array_fill_keys(array_keys($levels), []);
    foreach ($steps as $step) {
        $byLevel[$step['level']][] = $step;
    }
    $runs = sop_recent_runs(30);
    $action = '/?page=dashboard&amp;section=sop&amp;type=' . e($type);
    $csrf = e(csrf_token());
    ?>
    <section class="hazard-types-section sop-page">
        <div class="section-heading">
            <div>
                <p class="eyebrow">RESPONS PER LEVEL</p>
                <h2>SOP &amp; checklist</h2>
                <p class="section-note">Langkah yang harus dikerjakan petugas saat stasiun berstatus Waspada, Siaga, atau Awas (juga sebagai persiapan saat diprediksi). Petugas mencentangnya di aplikasi mobile pada detail stasiun; setiap centang tercatat dengan nama dan waktu.</p>
            </div>
        </div>
        <?php render_notices($message, $error); ?>
        <nav class="fc-tabs" aria-label="Jenis EWS">
            <?php foreach ($types as $key => $label): ?>
                <a class="<?= $type === $key ? 'is-active' : '' ?>" href="/?page=dashboard&amp;section=sop&amp;type=<?= e($key) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="sop-columns">
            <?php foreach ($levels as $level => $label): ?>
                <section class="panel sop-col sop-col-<?= e($level) ?>">
                    <h3><span class="weather-level river-<?= e($level) ?>"><?= e($label) ?></span> <small><?= count(array_filter($byLevel[$level], static fn(array $s): bool => (int) $s['is_active'] === 1)) ?> langkah aktif</small></h3>
                    <ol class="sop-list">
                        <?php foreach ($byLevel[$level] as $index => $step): ?>
                            <li class="<?= (int) $step['is_active'] === 1 ? '' : 'is-off' ?>">
                                <?php if ($canEdit): ?>
                                    <form method="post" action="<?= $action ?>" class="sop-edit">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= (int) $step['id'] ?>">
                                        <input name="title" value="<?= e((string) $step['title']) ?>" maxlength="255" aria-label="Isi langkah" required>
                                        <div class="sop-edit-actions">
                                            <label><input type="checkbox" name="active" value="1" <?= (int) $step['is_active'] === 1 ? 'checked' : '' ?>> Aktif</label>
                                            <button type="submit" name="action" value="update" class="sop-btn">Simpan</button>
                                            <button type="submit" name="action" value="up" class="sop-btn" <?= $index === 0 ? 'disabled' : '' ?> aria-label="Naikkan">↑</button>
                                            <button type="submit" name="action" value="down" class="sop-btn" <?= $index === count($byLevel[$level]) - 1 ? 'disabled' : '' ?> aria-label="Turunkan">↓</button>
                                            <button type="submit" name="action" value="delete" class="sop-btn sop-danger">Hapus</button>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <?= e((string) $step['title']) ?>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <?php if ($canEdit): ?>
                        <form method="post" action="<?= $action ?>" class="sop-add">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="add">
                            <input type="hidden" name="type" value="<?= e($type) ?>"><input type="hidden" name="level" value="<?= e($level) ?>">
                            <input name="title" maxlength="255" placeholder="Tambah langkah <?= e($label) ?>…" required>
                            <button class="save-button" type="submit">Tambah</button>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
        <?php if (!$canEdit): ?><p class="scope-hint">Langkah SOP diubah oleh pengelola master data.</p><?php endif; ?>

        <div class="section-heading sop-history-head"><div><p class="eyebrow">PELAKSANAAN</p><h2>Riwayat checklist <span><?= count($runs) ?></span></h2></div></div>
        <div class="reading-table-wrap">
            <table class="reading-table">
                <thead><tr><th>Stasiun</th><th>Level</th><th>Dimulai</th><th>Progres</th><th>Status</th><th>Langkah dikerjakan</th></tr></thead>
                <tbody>
                <?php if ($runs === []): ?><tr><td colspan="6">Belum ada checklist yang dijalankan.</td></tr><?php endif; ?>
                <?php foreach ($runs as $run): $total = max((int) $run['step_count'], (int) $run['done_count']); ?>
                    <tr>
                        <td><strong><?= e((string) $run['station_name']) ?></strong><small><?= e($types[$run['ews_type']] ?? $run['ews_type']) ?> · <?= e((string) $run['station_code']) ?></small></td>
                        <td><span class="weather-level river-<?= e((string) $run['level']) ?>"><?= e($levels[$run['level']] ?? $run['level']) ?></span><?= $run['mode'] === 'forecast' ? '<small>persiapan (prediksi)</small>' : '' ?></td>
                        <td><?= e(field_ops_time((int) $run['started_at'])) ?><small><?= e((string) ($run['started_by_name'] ?? '—')) ?></small></td>
                        <td><div class="sop-progress"><i class="bar-w-<?= $total === 0 ? 0 : (int) (round((int) $run['done_count'] / $total * 20) * 5) ?>"></i></div><small><?= (int) $run['done_count'] ?>/<?= $total ?> langkah</small></td>
                        <td><?= $run['closed_at'] === null ? '<span class="status-pill approval-pending">Berjalan</span>' : '<span class="status-pill approval-approved">Ditutup</span><small>' . e(field_ops_time((int) $run['closed_at'])) . ' · ' . e((string) ($run['closed_by_name'] ?? '—')) . '</small>' ?></td>
                        <td><?php if ($run['checks'] === []): ?>—<?php else: ?><details><summary><?= count($run['checks']) ?> langkah</summary><ul class="sop-done">
                            <?php foreach ($run['checks'] as $check): ?><li>✓ <?= e((string) $check['step_title']) ?> <small><?= e((string) ($check['checked_by_name'] ?? '—')) ?> · <?= e(field_ops_time((int) $check['checked_at'])) ?></small></li><?php endforeach; ?>
                        </ul></details><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php
}

// POST dari kedua halaman.
function handle_field_ops_post(array $user, string $section): never
{
    $back = '/?page=dashboard&section=' . $section;
    if (!csrf_is_valid()) {
        flash('error', 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.');
        redirect_to($back);
    }
    $action = post_value('action');
    try {
        if ($section === 'field-reports') {
            $back .= (isset($_GET['status']) && is_string($_GET['status']) ? '&status=' . rawurlencode($_GET['status']) : '')
                . (isset($_GET['type']) && is_string($_GET['type']) ? '&type=' . rawurlencode($_GET['type']) : '');
            if ($action !== 'status') {
                throw new InvalidArgumentException('Aksi tidak dikenal.');
            }
            $row = field_report_update_status($user, (int) post_value('id'), post_value('status'), post_value('note'));
            flash('message', 'Laporan #' . (int) $row['id'] . ' diperbarui: ' . field_report_statuses()[$row['status']] . '.');
            redirect_to($back . '#laporan-' . (int) $row['id']);
        }
        if (!user_has_permission($user, 'manage_master_data')) {
            throw new InvalidArgumentException('Anda tidak memiliki izin mengubah SOP.');
        }
        $type = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'river';
        $back .= '&type=' . rawurlencode($type);
        $actorId = (int) $user['id'];
        $id = (int) post_value('id');
        match ($action) {
            'add' => sop_add_step($actorId, post_value('type'), post_value('level'), post_value('title')),
            'update' => sop_update_step($actorId, $id, post_value('title'), post_value('active') === '1'),
            'up' => sop_move_step($actorId, $id, -1),
            'down' => sop_move_step($actorId, $id, 1),
            'delete' => sop_delete_step($actorId, $id),
            default => throw new InvalidArgumentException('Aksi tidak dikenal.'),
        };
        flash('message', ['add' => 'Langkah ditambahkan.', 'update' => 'Langkah disimpan.', 'up' => 'Urutan diubah.', 'down' => 'Urutan diubah.', 'delete' => 'Langkah dihapus.'][$action]);
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    }
    redirect_to($back);
}

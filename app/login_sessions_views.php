<?php
declare(strict_types=1);

function login_tables_ready(): bool
{
    try {
        db()->query('SELECT 1 FROM login_sessions LIMIT 1');

        return true;
    } catch (PDOException $missing) {
        if ((int) ($missing->errorInfo[1] ?? 0) !== 1146) {
            throw $missing;
        }
        echo '<div class="hazard-admin"><div class="admin-error" role="alert">Tabel sesi login belum ada di database ini. Jalankan migrasi di server: <code>php bin/migrate.php</code>, lalu muat ulang halaman.</div></div>';

        return false;
    }
}

function login_relative_time(int $ts): string
{
    $diff = time() - $ts;

    return match (true) {
        $diff < 90 => 'baru saja',
        $diff < 3600 => intdiv($diff, 60) . ' menit lalu',
        $diff < 86400 => intdiv($diff, 3600) . ' jam lalu',
        $diff < 604800 => intdiv($diff, 86400) . ' hari lalu',
        default => email_alert_time($ts),
    };
}

function login_map_link(?float $lat, ?float $lng): string
{
    if ($lat === null || $lng === null) {
        return '';
    }

    return 'https://www.openstreetmap.org/?mlat=' . rawurlencode((string) $lat) . '&mlon=' . rawurlencode((string) $lng) . '#map=14/' . $lat . '/' . $lng;
}

// Satu kartu sesi (dipakai di kedua halaman).
function render_login_session_card(array $s, ?int $currentId, string $action, string $csrf, bool $showUser): void
{
    $isCurrent = (int) $s['id'] === $currentId;
    $lat = $s['latitude'] === null ? null : (float) $s['latitude'];
    $lng = $s['longitude'] === null ? null : (float) $s['longitude'];
    $map = login_map_link($lat, $lng);
    ?>
    <article class="session-card<?= $isCurrent ? ' is-current' : '' ?>">
        <span class="session-icon" aria-hidden="true"><?= device_type_icon((string) $s['device_type']) ?></span>
        <div class="session-body">
            <div class="session-title">
                <strong><?= e((string) $s['device_name']) ?></strong>
                <?php if ($isCurrent): ?><span class="status-pill approval-approved">Perangkat ini</span><?php endif; ?>
                <?php if ($showUser): ?><span class="session-user"><?= e((string) $s['user_name']) ?> · <?= e((string) $s['user_email']) ?></span><?php endif; ?>
            </div>
            <p><?= e(device_text($s)) ?> · <?= e(device_type_label((string) $s['device_type'])) ?></p>
            <p><?= country_flag((string) $s['country_code']) ?> <?= e(location_text($s)) ?>
                <?php if ($s['geo_source'] === 'gps'): ?><span class="session-tag">GPS ±<?= (int) $s['accuracy_m'] ?> m</span><?php elseif ($s['geo_source'] === 'ip'): ?><span class="session-tag muted">perkiraan dari IP</span><?php endif; ?>
                <?php if ($map !== ''): ?> · <a href="<?= e($map) ?>" target="_blank" rel="noopener noreferrer">Lihat peta</a><?php endif; ?></p>
            <p class="session-meta">IP <?= e((string) $s['ip']) ?><?= $s['isp'] !== '' ? ' · ' . e((string) $s['isp']) : '' ?> · masuk <?= e(email_alert_time((int) $s['created_at'])) ?> · aktif <?= e(login_relative_time((int) $s['last_seen_at'])) ?></p>
        </div>
        <?php if (!$isCurrent): ?>
            <form method="post" action="<?= $action ?>" data-confirm="Keluarkan sesi di <?= e((string) $s['device_name']) ?>? Perangkat itu harus masuk kembali.">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="session_id" value="<?= (int) $s['id'] ?>">
                <button class="mail-secondary danger" type="submit">Keluarkan</button>
            </form>
        <?php endif; ?>
    </article>
    <?php
}

function render_login_history_table(array $rows, bool $showUser): void
{
    if ($rows === []) {
        echo '<p class="scope-hint">Belum ada riwayat login.</p>';

        return;
    }
    ?>
    <div class="table-scroll"><table class="notify-history login-history">
        <thead><tr><th>Waktu</th><?php if ($showUser): ?><th>Akun</th><?php endif; ?><th>Status</th><th>Perangkat</th><th>Lokasi</th><th>IP</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><?= e(email_alert_time((int) $r['created_at'])) ?></td>
                <?php if ($showUser): ?><td><?= e((string) ($r['user_name'] ?? '')) ?: '<em>Tidak terdaftar</em>' ?><small><?= e($r['email']) ?></small></td><?php endif; ?>
                <td><span class="status-pill <?= $r['ok'] ? 'approval-approved' : 'approval-rejected' ?>"><?= $r['ok'] ? 'Berhasil' : 'Gagal' ?></span>
                    <?php if (!$r['ok'] && $r['reason'] !== ''): ?><small><?= e((string) $r['reason']) ?></small><?php endif; ?>
                    <?php if ($r['ok'] && str_contains((string) $r['details'], '"new_device":true')): ?><small class="notify-error">Perangkat baru</small><?php endif; ?></td>
                <td><?= device_type_icon($r['device_type']) ?> <?= e($r['device_name']) ?><small><?= e($r['browser_os']) ?></small></td>
                <td><?= e($r['location'] !== '' ? $r['location'] : '—') ?><?php if (is_array($r['gps'])): ?><small><a href="<?= e(login_map_link((float) $r['gps']['latitude'], (float) $r['gps']['longitude'])) ?>" target="_blank" rel="noopener noreferrer">GPS ±<?= (int) ($r['gps']['accuracy'] ?? 0) ?> m</a></small><?php endif; ?></td>
                <td><?= e($r['ip']) ?><?php if ($r['isp'] !== ''): ?><small><?= e($r['isp']) ?></small><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
}

// Halaman untuk setiap pengguna: perangkat yang sedang masuk ke akunnya dan riwayat loginnya.
function render_security_page(array $user, ?string $message, ?string $error): void
{
    if (!login_tables_ready()) {
        return;
    }
    $userId = (int) $user['id'];
    $sessions = login_sessions_active($userId);
    $currentId = login_session_current_id();
    $history = login_history(['user_id' => $userId], 25);
    $failed = count(array_filter($history, static fn(array $r): bool => !$r['ok'] && (int) $r['created_at'] > time() - 7 * 86400));
    $action = '/?page=dashboard&amp;section=security';
    $csrf = e(csrf_token());
    usort($sessions, static fn(array $a, array $b): int => ((int) $b['id'] === $currentId) <=> ((int) $a['id'] === $currentId));
    ?>
    <div class="hazard-admin login-security">
        <p class="dashboard-message">Perangkat yang sedang masuk ke akun Anda dan riwayat login terakhir, lengkap dengan perangkat, browser, dan perkiraan lokasi. Bila ada yang tidak Anda kenali, keluarkan sesinya lalu ganti password.</p>
        <?php render_notices($message, $error); ?>

        <section class="panel mail-status">
            <div><span class="mail-status-label">Akun</span><strong><?= e((string) $user['name']) ?></strong></div>
            <dl>
                <div><dt>Email</dt><dd><?= e((string) $user['email']) ?></dd></div>
                <div><dt>Sesi aktif</dt><dd><?= count($sessions) ?></dd></div>
                <div><dt>Login gagal 7 hari</dt><dd><?= $failed ?></dd></div>
            </dl>
        </section>
        <?php if ($failed >= 3): ?>
            <div class="admin-error" role="alert">Ada <?= $failed ?> percobaan login gagal ke akun Anda dalam 7 hari terakhir. Bila bukan Anda, ganti password dan beri tahu administrator.</div>
        <?php endif; ?>

        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">PERANGKAT</p><h2>Sesi aktif <span><?= count($sessions) ?></span></h2></div>
                <?php if (count($sessions) > 1): ?>
                    <form method="post" action="<?= $action ?>" data-confirm="Keluarkan semua perangkat lain dari akun Anda?">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="revoke_others">
                        <button class="mail-secondary danger" type="submit">Keluar dari semua perangkat lain</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="session-list">
                <?php foreach ($sessions as $s) {
                    render_login_session_card($s, $currentId, $action, $csrf, false);
                } ?>
            </div>
        </section>

        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">RIWAYAT</p><h2>Login terakhir <span><?= count($history) ?></span></h2></div></div>
            <?php render_login_history_table($history, false); ?>
            <p class="scope-hint">Lokasi dari alamat IP bersifat perkiraan (biasanya kota/provinsi penyedia internet). Lokasi GPS tercatat bila Anda mencentang "Sertakan lokasi GPS perangkat" saat login. Login dari perangkat baru dikirimi email pemberitahuan.</p>
        </section>
    </div>
    <?php
}

// Halaman administrator: semua sesi aktif dan riwayat login seluruh akun.
function render_sessions_page(array $user, ?string $message, ?string $error, array $query): void
{
    if (!login_tables_ready()) {
        return;
    }
    $filters = [
        'user_id' => isset($query['user']) && (int) $query['user'] > 0 ? (int) $query['user'] : null,
        'status' => in_array($query['status'] ?? '', ['ok', 'failed'], true) ? $query['status'] : '',
        'q' => mb_substr(trim((string) ($query['q'] ?? '')), 0, 80),
    ];
    $sessions = login_sessions_active($filters['user_id']);
    $currentId = login_session_current_id();
    $history = login_history($filters, 100);
    $stats = login_stats(time() - 86400);
    $users = db()->query('SELECT id, name FROM users ORDER BY name')->fetchAll();
    $action = '/?page=dashboard&amp;section=sessions' . ($filters['user_id'] !== null ? '&amp;user=' . $filters['user_id'] : '');
    $csrf = e(csrf_token());
    $failedByIp = [];
    foreach ($history as $r) {
        if (!$r['ok'] && (int) $r['created_at'] > time() - 86400) {
            $failedByIp[$r['ip']] = ($failedByIp[$r['ip']] ?? 0) + 1;
        }
    }
    arsort($failedByIp);
    $suspicious = array_filter($failedByIp, static fn(int $n): bool => $n >= 5);
    ?>
    <div class="hazard-admin login-sessions">
        <p class="dashboard-message">Siapa saja yang sedang masuk, dari perangkat dan lokasi mana, serta semua percobaan login. Sesi bisa dikeluarkan dari sini; perangkat itu otomatis keluar pada permintaan berikutnya.</p>
        <?php render_notices($message, $error); ?>

        <section class="panel mail-status">
            <div><span class="mail-status-label">Sesi aktif sekarang</span><strong class="session-big"><?= (int) $stats['active'] ?></strong></div>
            <dl>
                <div><dt>Login berhasil 24 jam</dt><dd><?= $stats['ok'] ?></dd></div>
                <div><dt>Login gagal 24 jam</dt><dd><?= $stats['failed'] ?></dd></div>
                <div><dt>Perangkat berbeda 24 jam</dt><dd><?= $stats['devices'] ?></dd></div>
            </dl>
        </section>
        <?php if ($suspicious !== []): ?>
            <div class="admin-error" role="alert">Percobaan login gagal berulang dalam 24 jam:
                <?php foreach (array_slice($suspicious, 0, 5, true) as $ip => $n): ?><strong><?= e((string) $ip) ?></strong> (<?= $n ?>×) <?php endforeach; ?>— kemungkinan tebak-tebakan password.</div>
        <?php endif; ?>

        <form class="audit-filters session-filters" method="get" action="/">
            <input type="hidden" name="page" value="dashboard"><input type="hidden" name="section" value="sessions">
            <label>Akun<select name="user"><option value="">Semua akun</option>
                <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= $filters['user_id'] === (int) $u['id'] ? 'selected' : '' ?>><?= e((string) $u['name']) ?></option><?php endforeach; ?>
            </select></label>
            <label>Status login<select name="status">
                <option value="">Semua</option><option value="ok" <?= $filters['status'] === 'ok' ? 'selected' : '' ?>>Berhasil</option><option value="failed" <?= $filters['status'] === 'failed' ? 'selected' : '' ?>>Gagal</option>
            </select></label>
            <label>Cari<input name="q" value="<?= e($filters['q']) ?>" placeholder="email, IP, kota, browser…"></label>
            <button class="save-button" type="submit">Terapkan</button>
        </form>

        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">PERANGKAT</p><h2>Sesi aktif <span><?= count($sessions) ?></span></h2></div>
                <?php if ($filters['user_id'] !== null && $sessions !== []): ?>
                    <form method="post" action="<?= $action ?>" data-confirm="Keluarkan semua sesi akun ini (kecuali sesi Anda sendiri)?">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="revoke_user"><input type="hidden" name="user_id" value="<?= $filters['user_id'] ?>">
                        <button class="mail-secondary danger" type="submit">Keluarkan semua sesi akun ini</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if ($sessions === []): ?><p class="scope-hint">Tidak ada sesi aktif.</p><?php endif; ?>
            <div class="session-list">
                <?php foreach ($sessions as $s) {
                    render_login_session_card($s, $currentId, $action, $csrf, true);
                } ?>
            </div>
        </section>

        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">RIWAYAT</p><h2>Login &amp; percobaan login <span><?= count($history) ?></span></h2></div></div>
            <?php render_login_history_table($history, true); ?>
            <p class="scope-hint">Sesi dianggap aktif selama dipakai dalam <?= intdiv(login_session_lifetime(), 60) ?> menit terakhir (batas umur sesi PHP). Lokasi dari IP bersifat perkiraan; riwayat lengkap juga ada di Audit aktivitas (sumber "Login &amp; sesi").</p>
        </section>
    </div>
    <?php
}

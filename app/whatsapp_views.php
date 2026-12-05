<?php
declare(strict_types=1);

function render_whatsapp_page(array $user, ?string $message, ?string $error): void
{
    try {
        db()->query('SELECT 1 FROM wa_outbox LIMIT 1');
        db()->query('SELECT 1 FROM app_settings LIMIT 1');
    } catch (PDOException $missing) {
        if ((int) ($missing->errorInfo[1] ?? 0) !== 1146) {
            throw $missing;
        }
        echo '<div class="hazard-admin"><div class="admin-error" role="alert">Tabel WhatsApp belum ada di database ini. Jalankan migrasi di server: <code>php bin/migrate.php</code>, lalu muat ulang halaman.</div></div>';

        return;
    }
    $settings = wa_settings();
    $device = null;
    $deviceError = null;
    if ($settings['token'] !== '') {
        try {
            $device = fonnte_device($settings['token']);
        } catch (Throwable $failure) {
            $deviceError = $failure->getMessage();
        }
    }
    $groups = email_alert_recipient_groups();
    $notify = email_alert_config();
    $stats = wa_stats(time() - 86400);
    $history = wa_history(30);
    $webhook = wa_webhook_url($settings);
    $action = '/?page=dashboard&amp;section=whatsapp';
    $csrf = e(csrf_token());
    $ready = $settings['token'] !== '';
    $kinds = [
        'up' => 'Naik tingkat', 'down' => 'Turun tingkat', 'normal' => 'Kembali normal', 'offline' => 'Sensor tidak mengirim',
        'online' => 'Sensor kembali', 'digest' => 'Ringkasan harian', 'blast' => 'Blast', 'test' => 'Uji kirim', 'bot' => 'Balasan bot', 'signup' => 'Pendaftar baru',
    ];
    $statusLabels = ['sent' => ['Terkirim', 'approval-approved'], 'pending' => ['Antre', 'approval-pending'], 'failed' => ['Gagal', 'approval-rejected'], 'skipped' => ['Tanpa penerima', 'approval-draft']];
    ?>
    <div class="hazard-admin mail-settings wa-settings">
        <p class="dashboard-message">Kirim notifikasi peringatan EWS, pesan blast, dan bot tanya-jawab status lewat WhatsApp memakai layanan <strong>Fonnte</strong>. Token perangkat disimpan terenkripsi di database dan tidak ditampilkan lagi.</p>
        <?php render_notices($message, $error); ?>

        <section class="panel mail-status">
            <div>
                <span class="mail-status-label">Perangkat WhatsApp</span>
                <?php if (!$ready): ?>
                    <strong><span class="status-pill approval-draft">Belum dikonfigurasi</span></strong>
                <?php elseif ($device !== null): ?>
                    <strong><span class="status-pill <?= $device['connected'] ? 'approval-approved' : 'approval-rejected' ?>"><?= $device['connected'] ? 'Terhubung' : 'Terputus' ?></span></strong>
                <?php else: ?>
                    <strong><span class="status-pill approval-rejected">Tidak dapat dicek</span></strong>
                <?php endif; ?>
            </div>
            <dl>
                <div><dt>Nomor</dt><dd><?= $device !== null && $device['device'] !== '' ? e('+' . ltrim($device['device'], '+')) . ($device['name'] !== '' ? ' · ' . e($device['name']) : '') : '—' ?></dd></div>
                <div><dt>Paket / kuota</dt><dd><?= $device !== null ? e(($device['package'] ?: '—') . ' · ' . ($device['quota'] !== '' ? $device['quota'] . ' pesan' : '—')) : '—' ?></dd></div>
                <div><dt>Masa aktif</dt><dd><?= $device !== null && $device['expired'] !== '' ? e($device['expired']) : '—' ?></dd></div>
                <div><dt>WA terkirim 24 jam</dt><dd><?= (int) $stats['sent'] ?><?= (int) $stats['failed'] > 0 ? ' · gagal ' . (int) $stats['failed'] : '' ?></dd></div>
            </dl>
        </section>
        <?php if ($settings['token_unreadable']): ?>
            <div class="admin-error" role="alert">Token Fonnte tersimpan tidak dapat dibuka dengan kunci di server ini (APP_KEY / storage/app.key berbeda). Isi ulang token lalu simpan.</div>
        <?php elseif ($deviceError !== null): ?>
            <div class="admin-error" role="alert"><?= e($deviceError) ?></div>
        <?php elseif ($device !== null && !$device['connected']): ?>
            <div class="admin-error" role="alert">Perangkat WhatsApp terputus dari Fonnte, sehingga pesan tidak terkirim. Buka dashboard Fonnte → <strong>Device</strong> → <strong>Connect</strong>, lalu scan QR dengan WhatsApp di ponsel pengirim.</div>
        <?php endif; ?>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Koneksi Fonnte</h2><p>Token perangkat dari dashboard Fonnte (menu Device → token).</p></div>
            <form class="hazard-form mail-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="save">
                <label>Token perangkat<input name="token" type="password" maxlength="120" autocomplete="new-password" <?= $settings['token_set'] && !$settings['token_unreadable'] ? '' : 'required' ?>
                    placeholder="<?= $settings['token_set'] && !$settings['token_unreadable'] ? '•••••••• tersimpan — kosongkan bila tidak diubah' : 'Tempel token dari Fonnte' ?>"></label>
                <label>Kode negara<input name="country_code" inputmode="numeric" maxlength="4" required value="<?= e($settings['country_code']) ?>"></label>
                <label>Jeda antarpesan (detik)<input name="delay" maxlength="5" required value="<?= e($settings['delay']) ?>" placeholder="2-5"></label>
                <div class="hazard-form-actions mail-form-actions"><button class="save-button" type="submit">Simpan koneksi</button></div>
            </form>
            <p class="scope-hint">Nomor boleh ditulis 0812…, 62812…, atau +62 812…; otomatis diubah ke format internasional. Jeda acak (mis. 2-5 detik) antarpesan saat mengirim ke banyak nomor mengurangi risiko nomor pengirim diblokir WhatsApp.</p>
        </section>

        <details class="panel smtp-guide" <?= $ready ? '' : 'open' ?>>
            <summary>Cara mendapatkan token Fonnte</summary>
            <div class="smtp-guide-grid">
                <article>
                    <h3>1. Daftar &amp; tambah perangkat</h3>
                    <ol>
                        <li>Daftar di <strong>fonnte.com</strong> lalu masuk ke dashboard.</li>
                        <li>Buka menu <strong>Device</strong> → <strong>Add device</strong>. Isi nama (mis. "EWS") dan nomor WhatsApp pengirim.</li>
                        <li>Pakai nomor khusus EWS (bukan nomor pribadi); WhatsApp Business juga bisa.</li>
                    </ol>
                </article>
                <article>
                    <h3>2. Hubungkan WhatsApp</h3>
                    <ol>
                        <li>Di daftar Device klik <strong>Connect</strong>; QR code muncul.</li>
                        <li>Di ponsel pengirim: WhatsApp → <strong>Perangkat tertaut</strong> → <strong>Tautkan perangkat</strong> → scan QR.</li>
                        <li>Status berubah menjadi <strong>connect</strong>. Ponsel tidak harus selalu online.</li>
                    </ol>
                </article>
                <article>
                    <h3>3. Salin token</h3>
                    <ol>
                        <li>Di menu <strong>Device</strong>, klik <strong>Token</strong> pada perangkat tersebut lalu salin.</li>
                        <li>Tempel di kolom <strong>Token perangkat</strong> di atas → <strong>Simpan koneksi</strong> → <strong>Kirim pesan uji</strong>.</li>
                    </ol>
                    <p>Token = kunci akses perangkat. Jangan dibagikan; bila bocor, buat ulang di Fonnte lalu simpan di sini.</p>
                </article>
                <article>
                    <h3>Paket &amp; batasan</h3>
                    <p>Paket gratis Fonnte terbatas kuotanya dan menambahkan tulisan iklan di akhir pesan; untuk operasional, gunakan paket berbayar. Kuota dan masa aktif terlihat di kartu status di atas.</p>
                    <p>Hindari blast ke nomor yang belum pernah menyimpan/menghubungi nomor pengirim dalam jumlah besar sekaligus — risiko diblokir WhatsApp.</p>
                </article>
            </div>
        </details>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Uji kirim</h2><p>Mengirim pesan percobaan ke satu nomor atau ID grup WA.</p></div>
            <form class="hazard-form mail-test-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="test">
                <label>Nomor tujuan<input name="to" maxlength="64" required placeholder="0812xxxxxxx" autocomplete="off"></label>
                <button class="save-button" type="submit" <?= $ready ? '' : 'disabled' ?>>Kirim pesan uji</button>
            </form>
        </section>

        <section class="panel hazard-create-panel wa-blast">
            <div class="panel-heading"><h2>Blast pesan</h2><p>Kirim pesan yang sama ke kelompok penerima dan/atau daftar nomor. Tulis <code>{name}</code> untuk menyapa dengan nama penerima.</p></div>
            <form class="hazard-form wa-blast-form" method="post" action="<?= $action ?>" data-confirm="Kirim pesan blast WhatsApp ke semua penerima terpilih sekarang?">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="blast">
                <fieldset class="notify-groups"><legend>Kelompok penerima</legend>
                    <?php if ($groups === []): ?><small>Belum ada kelompok. Buat di menu Penerima notifikasi.</small><?php endif; ?>
                    <?php foreach ($groups as $g): ?>
                        <label><input type="checkbox" name="groups[]" value="<?= (int) $g['id'] ?>" <?= (int) $g['is_active'] === 1 ? '' : 'disabled' ?>>
                            <?= e((string) $g['name']) ?> <small>(<?= (int) $g['phones'] ?> nomor<?= (int) $g['is_active'] === 1 ? '' : ', nonaktif' ?>)</small></label>
                    <?php endforeach; ?>
                </fieldset>
                <label class="hazard-description">Nomor tambahan<textarea name="numbers" rows="3" maxlength="20000" placeholder="0812xxxxxxx&#10;0857xxxxxxx, 62813xxxxxxx"></textarea></label>
                <label>Template<select data-wa-template>
                    <option value="">— pilih template —</option>
                    <?php foreach (wa_blast_templates() as $key => [$label, $text]): ?>
                        <option value="<?= e($key) ?>" data-text="<?= e($text) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label class="hazard-description">Pesan<textarea name="message" rows="8" maxlength="4000" required data-wa-message placeholder="*Judul tebal*&#10;Isi pesan… _miring_ ~coret~"></textarea>
                    <small class="wa-counter" data-wa-counter>0 / 4000</small></label>
                <div class="hazard-form-actions"><button class="save-button" type="submit" <?= $ready ? '' : 'disabled' ?>>Kirim blast</button></div>
            </form>
            <p class="scope-hint">Format WhatsApp: <code>*tebal*</code>, <code>_miring_</code>, <code>~coret~</code>. Maksimal <?= WA_MAX_BLAST ?> nomor per blast; Fonnte mengirim bertahap sesuai jeda antarpesan.</p>
        </section>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Notifikasi peringatan EWS via WA</h2><p>
                <?php if ($notify['wa_enabled'] && $notify['enabled']): ?>Aktif — pesan WA dikirim bersamaan dengan email saat tingkat sensor berubah.
                <?php else: ?>Belum aktif. Aktifkan kanal WhatsApp dan pilih penerima di menu Notifikasi peringatan.<?php endif; ?>
            </p></div>
            <p><a class="mail-secondary" href="/?page=dashboard&amp;section=notifications">Atur penerima &amp; kanal notifikasi →</a></p>
        </section>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Bot WhatsApp</h2><p>Warga/petugas cukup kirim pesan ke nomor EWS untuk menanyakan kondisi terkini. Perintah: <strong>status</strong>, <strong>siaga</strong>, <strong>cuaca</strong>, <strong>sungai</strong>, <strong>pasut</strong>, <strong>tornado</strong>, <strong>menu</strong>. Di grup WA perintah diawali <strong>!</strong> (mis. !status).</p></div>
            <form class="notify-checks" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="bot">
                <label><input type="checkbox" name="bot_enabled" value="1" <?= $settings['bot_enabled'] ? 'checked' : '' ?>> Aktifkan bot (membalas pesan masuk)</label>
                <label><input type="checkbox" name="bot_public" value="1" <?= $settings['bot_public'] ? 'checked' : '' ?>> Layani semua nomor (bila tidak dicentang: hanya nomor anggota kelompok penerima)</label>
                <div><button class="save-button" type="submit" <?= $ready ? '' : 'disabled' ?>>Simpan pengaturan bot</button></div>
            </form>
            <?php if ($webhook !== null): ?>
                <div class="wa-webhook">
                    <span class="mail-status-label">URL webhook — tempel di Fonnte: Device → Edit → Webhook</span>
                    <div class="wa-webhook-row"><input readonly value="<?= e($webhook) ?>" data-copy-source aria-label="URL webhook"><button class="mail-secondary" type="button" data-copy-button>Salin</button></div>
                    <form method="post" action="<?= $action ?>" data-confirm="Buat URL webhook baru? URL lama berhenti berfungsi dan harus diganti di Fonnte.">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="regenerate">
                        <button class="mail-secondary" type="submit">Buat ulang URL</button>
                    </form>
                </div>
                <p class="scope-hint">Webhook harus bisa diakses dari internet (domain prod, HTTPS). Di Fonnte, aktifkan juga <strong>Autoread</strong> bila ingin pesan otomatis ditandai dibaca. Bot membalas maks. 6 pesan/menit per percakapan.</p>
            <?php else: ?>
                <p class="scope-hint">URL webhook dibuat setelah koneksi Fonnte disimpan.</p>
            <?php endif; ?>
        </section>

        <?php if ($settings['token_set'] || $settings['token_unreadable']): ?>
            <section class="panel hazard-create-panel">
                <div class="panel-heading"><h2>Putuskan integrasi</h2><p>Menghapus token dan pengaturan WhatsApp dari database. Notifikasi WA dan bot berhenti.</p></div>
                <form method="post" action="<?= $action ?>" data-confirm="Hapus token dan pengaturan WhatsApp?">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="clear">
                    <button class="mail-secondary danger" type="submit">Hapus integrasi WhatsApp</button>
                </form>
            </section>
        <?php endif; ?>

        <section class="hazard-types-section">
            <div class="section-heading"><div><p class="eyebrow">RIWAYAT</p><h2>Pesan WhatsApp terakhir <span><?= count($history) ?></span></h2></div></div>
            <?php if ($history === []): ?><p class="scope-hint">Belum ada pesan WhatsApp.</p><?php else: ?>
                <div class="table-scroll"><table class="notify-history">
                    <thead><tr><th>Waktu</th><th>Jenis</th><th>Pesan</th><th>Tujuan</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $row): [$label, $class] = $statusLabels[$row['status']] ?? [$row['status'], 'approval-draft']; ?>
                        <tr>
                            <td><?= e(email_alert_time((int) $row['created_at'])) ?></td>
                            <td><?= e($kinds[$row['kind']] ?? $row['kind']) ?></td>
                            <td class="wa-preview"><?= e(mb_strimwidth(str_replace("\n", ' ', (string) $row['message']), 0, 110, '…')) ?></td>
                            <td><?= $row['target'] === '-' ? '—' : e(wa_mask((string) $row['target'])) ?><?= $row['recipient_name'] !== '' ? '<small>' . e((string) $row['recipient_name']) . '</small>' : '' ?></td>
                            <td><span class="status-pill <?= e($class) ?>"><?= e($label) ?></span><?php if ($row['error'] !== ''): ?><small class="notify-error"><?= e((string) $row['error']) ?></small><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </section>
    </div>
    <?php
}

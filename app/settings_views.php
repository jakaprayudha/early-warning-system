<?php
declare(strict_types=1);

function render_mail_settings_page(array $user, ?string $message, ?string $error): void
{
    $settings = mail_settings();
    $env = mail_env_settings();
    $action = '/?page=dashboard&amp;section=email';
    $csrf = e(csrf_token());
    $sources = [
        'database' => ['Database (menu ini)', 'approval-approved'],
        'env' => ['File .env (cara lama)', 'approval-pending'],
        'none' => ['Belum dikonfigurasi', 'approval-draft'],
    ];
    [$sourceLabel, $sourceClass] = $sources[$settings['source']];
    $updatedBy = null;
    if ($settings['updated_by'] !== null) {
        $statement = db()->prepare('SELECT name FROM users WHERE id = ?');
        $statement->execute([$settings['updated_by']]);
        $updatedBy = $statement->fetchColumn() ?: null;
    }
    ?>
    <div class="hazard-admin mail-settings">
        <p class="dashboard-message">Server email (SMTP) untuk reset password dan notifikasi peringatan. Pengaturan di sini disimpan di database dan dipakai menggantikan SMTP_* di .env; password disimpan terenkripsi dan tidak pernah ditampilkan lagi.</p>
        <?php render_notices($message, $error); ?>

        <section class="panel mail-status">
            <div>
                <span class="mail-status-label">Sumber pengaturan yang dipakai</span>
                <strong><span class="status-pill <?= e($sourceClass) ?>"><?= e($sourceLabel) ?></span></strong>
            </div>
            <dl>
                <div><dt>Server</dt><dd><?= $settings['host'] !== '' ? e($settings['host'] . ':' . $settings['port']) : '—' ?></dd></div>
                <div><dt>Pengirim</dt><dd><?= $settings['from'] !== '' ? e($settings['from_name'] . ' <' . $settings['from'] . '>') : '—' ?></dd></div>
                <div><dt>Password</dt><dd><?= $settings['pass_unreadable'] ? 'Tidak dapat dibuka — isi ulang' : ($settings['pass_set'] ? 'Tersimpan' : 'Kosong') ?></dd></div>
                <?php if ($settings['updated_at'] !== null): ?>
                    <div><dt>Terakhir diubah</dt><dd><?= e(date('d M Y H:i', (int) $settings['updated_at'])) ?><?= $updatedBy !== null ? ' · ' . e((string) $updatedBy) : '' ?></dd></div>
                <?php endif; ?>
            </dl>
        </section>
        <?php if ($settings['pass_unreadable']): ?>
            <div class="admin-error" role="alert">Password SMTP tersimpan tidak dapat dibuka dengan kunci di server ini (APP_KEY / storage/app.key berbeda dengan saat disimpan). Isi ulang password lalu simpan.</div>
        <?php endif; ?>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Server SMTP</h2><p>Untuk Gmail: smtp.gmail.com, STARTTLS port 587, username alamat Gmail, password memakai App Password.</p></div>
            <form class="hazard-form mail-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="save">
                <label>Host SMTP<input name="host" maxlength="253" required value="<?= e($settings['host']) ?>" placeholder="smtp.gmail.com" autocomplete="off"></label>
                <label>Enkripsi<select name="secure" required data-mail-secure>
                    <?php foreach (mail_secure_options() as $key => $label): ?>
                        <option value="<?= e($key) ?>" <?= $settings['secure'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>Port<input name="port" type="number" min="1" max="65535" required value="<?= (int) ($settings['port'] ?: 587) ?>" data-mail-port></label>
                <label>Username<input name="user" maxlength="255" value="<?= e($settings['user']) ?>" autocomplete="off" placeholder="nama@gmail.com"></label>
                <label>Password<input name="pass" type="password" maxlength="500" autocomplete="new-password" placeholder="<?= $settings['pass_set'] && !$settings['pass_unreadable'] && $settings['source'] === 'database' ? '•••••••• tersimpan — kosongkan bila tidak diubah' : 'Password / App Password' ?>"></label>
                <label>Email pengirim<input name="from" type="email" maxlength="255" required value="<?= e($settings['from']) ?>" placeholder="ews@instansi.go.id"></label>
                <label>Nama pengirim<input name="from_name" maxlength="100" required value="<?= e($settings['from_name']) ?>"></label>
                <div class="hazard-form-actions mail-form-actions"><button class="save-button" type="submit">Simpan pengaturan</button></div>
            </form>
        </section>

        <details class="panel smtp-guide" <?= $settings['source'] === 'none' ? 'open' : '' ?>>
            <summary>Cara mendapatkan password SMTP (SMTP_PASS)</summary>
            <div class="smtp-guide-grid">
                <article>
                    <h3>Gmail / Google Workspace</h3>
                    <p class="smtp-guide-server">smtp.gmail.com · STARTTLS · 587</p>
                    <ol>
                        <li>Masuk ke akun Google pengirim, buka <strong>myaccount.google.com → Keamanan</strong>.</li>
                        <li>Aktifkan <strong>Verifikasi 2 Langkah</strong> (wajib; tanpa ini menu App Password tidak muncul).</li>
                        <li>Buka <strong>myaccount.google.com/apppasswords</strong>, isi nama aplikasi mis. "EWS", klik <strong>Buat</strong>.</li>
                        <li>Salin 16 huruf yang muncul (spasi boleh ikut) ke kolom <strong>Password</strong>. Username = alamat Gmail lengkap.</li>
                    </ol>
                    <p>Password biasa akun Google ditolak (galat 535). Google Workspace: admin harus mengizinkan Verifikasi 2 Langkah. Batas kirim Gmail ±500 email/hari.</p>
                </article>
                <article>
                    <h3>Email hosting (Hostinger)</h3>
                    <p class="smtp-guide-server">smtp.hostinger.com · SSL/TLS · 465</p>
                    <ol>
                        <li>Buka <strong>hPanel → Email → Akun email</strong>, buat akun mis. <code>ews@domain-anda.go.id</code>.</li>
                        <li>Password = password akun email itu (atur ulang lewat <strong>Ubah kata sandi</strong> bila lupa).</li>
                        <li>Username dan Email pengirim = alamat email lengkap tersebut.</li>
                    </ol>
                    <p>Pilihan terbaik untuk produksi: alamat pengirim memakai domain instansi sehingga lebih jarang masuk spam.</p>
                </article>
                <article>
                    <h3>cPanel / hosting lain</h3>
                    <p class="smtp-guide-server">mail.domain-anda · SSL 465 atau STARTTLS 587</p>
                    <ol>
                        <li>cPanel → <strong>Email Accounts</strong> → buat/ pilih akun → <strong>Connect Devices</strong>.</li>
                        <li>Pakai "Outgoing Server" dan port yang tertera; password = password akun email.</li>
                    </ol>
                </article>
                <article>
                    <h3>Microsoft 365 / Outlook</h3>
                    <p class="smtp-guide-server">smtp.office365.com · STARTTLS · 587</p>
                    <ol>
                        <li>Admin Microsoft 365 harus mengaktifkan <strong>Authenticated SMTP</strong> untuk kotak surat pengirim.</li>
                        <li>Bila akun memakai MFA, buat <strong>App password</strong> di <strong>mysignins.microsoft.com → Security info</strong>.</li>
                    </ol>
                    <p>Outlook.com pribadi umumnya tidak lagi mengizinkan login SMTP dengan password; gunakan Gmail atau email hosting.</p>
                </article>
            </div>
            <p class="scope-hint">Setelah mengisi, klik <strong>Simpan pengaturan</strong> lalu <strong>Kirim email uji</strong>. Password disimpan terenkripsi dan tidak bisa dilihat lagi — bila lupa, buat App Password baru.</p>
        </details>

        <section class="panel hazard-create-panel">
            <div class="panel-heading"><h2>Uji kirim email</h2><p>Mengirim email percobaan memakai pengaturan yang sedang berlaku (<?= e($sourceLabel) ?>).</p></div>
            <form class="hazard-form mail-test-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="test">
                <label>Kirim ke<input name="to" type="email" maxlength="255" required value="<?= e((string) $user['email']) ?>"></label>
                <button class="save-button" type="submit" <?= $settings['source'] === 'none' ? 'disabled' : '' ?>>Kirim email uji</button>
            </form>
        </section>

        <?php if ($env['host'] !== '' || $settings['source'] === 'database'): ?>
            <section class="panel hazard-create-panel">
                <div class="panel-heading"><h2>Pindah dari .env</h2><p>
                    <?php if ($env['host'] !== ''): ?>.env masih berisi SMTP (<?= e($env['host']) ?>). Salin ke database, lalu baris SMTP_*, APP_MAIL_FROM* boleh dihapus dari .env.<?php else: ?>.env tidak berisi pengaturan SMTP.<?php endif; ?>
                </p></div>
                <div class="mail-env-actions">
                    <?php if ($env['host'] !== ''): ?>
                        <form method="post" action="<?= $action ?>" data-confirm="Timpa pengaturan email di database dengan nilai dari .env (termasuk password)?">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="import_env">
                            <button class="mail-secondary" type="submit">Salin dari .env ke database</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($settings['source'] === 'database'): ?>
                        <form method="post" action="<?= $action ?>" data-confirm="Hapus pengaturan email dari database? Aplikasi akan kembali memakai .env<?= $env['host'] === '' ? ' — yang saat ini kosong, sehingga email tidak terkirim' : '' ?>.">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="action" value="clear">
                            <button class="mail-secondary danger" type="submit">Hapus dari database (kembali ke .env)</button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>
    </div>
    <?php
}

<?php

declare(strict_types=1);

// Halaman publik Kebijakan Privasi (?page=privacy) dan Hapus Akun (?page=delete-account).
// Keduanya dibutuhkan untuk Google Play (URL kebijakan privasi & penghapusan akun) dan dapat
// dibuka tanpa login. Penghapusan akun dilakukan sendiri oleh pemilik akun setelah login.

// Identitas pengelola untuk kontak privasi. Atur di .env: APP_OPERATOR_NAME, APP_CONTACT_EMAIL.
function legal_contact(): array
{
    $name = trim((string) (env_value('APP_OPERATOR_NAME') ?? ''));
    $email = trim((string) (env_value('APP_CONTACT_EMAIL') ?? env_value('APP_MAIL_FROM') ?? ''));

    return [
        'name' => $name !== '' ? $name : 'Pengelola Early Warning System',
        'email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
    ];
}

// Tanggal berlaku kebijakan; ubah bila isi kebijakan berubah.
const PRIVACY_POLICY_UPDATED = '6 Desember 2026';

// Alasan akun tidak boleh dihapus sendiri, atau null bila boleh.
function self_delete_blocker(array $user): ?string
{
    if ((int) $user['id'] === super_admin_id()) {
        return 'Akun super admin tidak dapat dihapus. Serahkan peran super admin ke administrator lain terlebih dahulu.';
    }
    if ($user['role'] === 'system_admin') {
        $others = db()->prepare("SELECT COUNT(*) FROM users WHERE role = 'system_admin' AND status = 'active' AND id <> ?");
        $others->execute([(int) $user['id']]);
        if ((int) $others->fetchColumn() === 0) {
            return 'Anda administrator aktif terakhir. Tambahkan administrator lain sebelum menghapus akun ini.';
        }
    }

    return null;
}

// Hapus akun milik sendiri. Data terkait (profil, titik EWS, cakupan wilayah, sesi perangkat,
// token reset) ikut terhapus lewat ON DELETE CASCADE, catatan login dihapus di sini, dan catatan
// audit perubahan data lainnya hanya kehilangan tautan ke akun (ON DELETE SET NULL).
function delete_own_account(array $user, string $password, string $confirmation): void
{
    if (trim($confirmation) !== 'HAPUS') {
        throw new InvalidArgumentException('Ketik HAPUS (huruf kapital) untuk mengonfirmasi.');
    }
    $blocker = self_delete_blocker($user);
    if ($blocker !== null) {
        throw new InvalidArgumentException($blocker);
    }
    $statement = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $statement->execute([(int) $user['id']]);
    $hash = $statement->fetchColumn();
    if (!is_string($hash) || !verify_stored_password($password, $hash)) {
        throw new InvalidArgumentException('Password salah.');
    }
    $connection = db();
    $connection->beginTransaction();
    try {
        // Catatan login/logout/login gagal memuat email, IP, perangkat, dan lokasi: ikut dihapus.
        $connection->prepare("DELETE FROM access_audit_log WHERE target_user_id = ? AND action LIKE 'auth.%'")->execute([(int) $user['id']]);
        $connection->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $user['id']]);
        // Catatan audit tanpa nama/email: cukup bukti bahwa akun dihapus atas permintaan pemiliknya.
        $connection->prepare(
            'INSERT INTO access_audit_log (actor_id, target_user_id, action, details, reason, created_at)
             VALUES (NULL, NULL, "user.self_deleted", ?, "Dihapus oleh pemilik akun", ?)'
        )->execute([json_encode(['id' => (int) $user['id'], 'role' => (string) $user['role']], JSON_THROW_ON_ERROR), time()]);
        $connection->commit();
    } catch (Throwable $error) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        throw $error;
    }
}

// Pengguna datang dari aplikasi mobile/APK: tombol kembali menuju aplikasi.
function legal_from_app(): bool
{
    return ($_GET['from'] ?? '') === 'app' || ($_SESSION['after_login'] ?? null) === '/?page=mobile';
}

function handle_delete_account_page(?array $user): never
{
    $errors = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_is_valid()) {
            $errors[] = 'Sesi formulir sudah kedaluwarsa. Silakan coba lagi.';
        } elseif ($user === null) {
            $errors[] = 'Silakan masuk terlebih dahulu.';
        } else {
            try {
                delete_own_account($user, $_POST['password'] ?? '', post_value('confirm'));
                if (function_exists('login_session_end')) {
                    login_session_end('account_deleted');
                }
                $_SESSION = [];
                session_regenerate_id(true);
                flash('message', 'Akun Anda telah dihapus beserta data profil, akses, sesi perangkat, dan catatan login. Terima kasih telah menggunakan EWS.');
                redirect_to('/?page=delete-account');
            } catch (InvalidArgumentException $error) {
                $errors[] = $error->getMessage();
            }
        }
    }
    if ($user === null && ($_GET['login'] ?? '') === '1') {
        $_SESSION['after_login'] = '/?page=delete-account';
        redirect_to('/?page=login');
    }
    render_legal_page('delete-account', $user, flash('message'), $errors);
}

function render_legal_page(string $page, ?array $user, ?string $message = null, array $errors = []): never
{
    $contact = legal_contact();
    $fromApp = legal_from_app();
    $back = $fromApp ? ['/?page=mobile', 'Kembali ke aplikasi'] : ['/?page=home', 'Kembali ke beranda'];
    $title = $page === 'privacy' ? 'Kebijakan Privasi' : 'Hapus Akun';
    $mail = $contact['email'] === ''
        ? 'administrator EWS'
        : '<a href="mailto:' . e($contact['email']) . '">' . e($contact['email']) . '</a>';
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#0c1b2a">
        <title><?= e($title) ?> · EWS</title>
        <link rel="stylesheet" href="<?= e(asset_url('styles.css')) ?>">
        <script src="<?= e(asset_url('app.js')) ?>" defer></script>
    </head>
    <body class="legal-body">
    <header class="legal-header">
        <div class="legal-container">
            <a class="legal-back" href="<?= e($back[0]) ?>"><span aria-hidden="true">←</span> <?= e($back[1]) ?></a>
            <p class="legal-eyebrow">EARLY WARNING SYSTEM · EWS MONITOR</p>
            <h1><?= e($title) ?></h1>
            <p class="legal-lead"><?= $page === 'privacy'
                ? 'Bagaimana data Anda dikumpulkan, dipakai, dan dilindungi saat menggunakan situs dan aplikasi EWS Monitor.'
                : 'Hapus akun EWS Anda beserta data pribadi yang terkait.' ?></p>
        </div>
    </header>
    <main class="legal-container legal-main">
    <?php if ($page === 'privacy'): ?>
        <p class="legal-updated">Berlaku sejak <?= e(PRIVACY_POLICY_UPDATED) ?></p>

        <h2>1. Tentang layanan</h2>
        <p>Early Warning System (EWS) dan aplikasi <strong>EWS Monitor</strong> dikelola oleh <?= e($contact['name']) ?> untuk memantau kondisi cuaca, sungai, pasang surut, dan angin di titik-titik EWS serta menyampaikan peringatan dini kepada petugas, perangkat desa, dan pihak berwenang. Kebijakan ini berlaku untuk situs <?= e(parse_url((string) (env_value('APP_BASE_URL') ?? ''), PHP_URL_HOST) ?: 'EWS') ?> dan aplikasi Android EWS Monitor.</p>

        <h2>2. Data yang kami kumpulkan</h2>
        <ul>
            <li><strong>Data akun</strong>: nama, alamat email, dan password (disimpan dalam bentuk hash, tidak dapat dibaca).</li>
            <li><strong>Data pendaftaran perangkat desa / petugas lapangan</strong> (jika dipilih saat mendaftar): nomor HP/WhatsApp, desa atau instansi, jabatan, dan titik EWS yang dipantau.</li>
            <li><strong>Data keamanan login</strong>: alamat IP, jenis browser dan sistem operasi, model perangkat, perkiraan lokasi dari alamat IP (kota/wilayah/negara dan penyedia internet), serta waktu login dan aktivitas terakhir.</li>
            <li><strong>Lokasi GPS</strong>: <em>hanya jika Anda mencentang</em> "Sertakan lokasi GPS perangkat" saat login. Lokasi diambil sekali saat login untuk catatan keamanan, tidak dilacak terus-menerus.</li>
            <li><strong>Catatan aktivitas</strong>: login, logout, login gagal, serta perubahan data yang Anda lakukan di sistem (log audit).</li>
            <li><strong>Langganan pemberitahuan push</strong>: <em>hanya jika Anda mengaktifkan</em> "Pemberitahuan peringatan" di aplikasi. Kami menyimpan alamat langganan push dari browser beserta kunci enkripsinya dan jenis browser, untuk mengirim peringatan ke perangkat itu. Isi pemberitahuan dienkripsi sehingga tidak dapat dibaca penyedia layanan push.</li>
            <li><strong>Laporan lapangan</strong>: <em>hanya jika Anda mengirim laporan</em> dari aplikasi. Kami menyimpan catatan, kategori, tinggi air yang terlihat, foto (jika dilampirkan), dan lokasi GPS saat melapor (jika Anda mencentang "Sertakan lokasi saya"), beserta nama pelapor. Foto diperkecil dan disimpan ulang di server sehingga metadata kamera (EXIF, termasuk lokasi di dalam foto) terhapus. Laporan hanya dapat dilihat petugas yang berwenang atas stasiun tersebut.</li>
            <li><strong>Checklist SOP</strong>: saat Anda mencentang langkah SOP, nama Anda dan waktu centang dicatat untuk pertanggungjawaban respons.</li>
            <li><strong>Kamera</strong>: dipakai hanya saat Anda membuka fitur <em>Scan QR alat</em> (gambar diproses langsung di perangkat dan tidak dikirim ke server) atau saat Anda sendiri memotret foto untuk laporan lapangan.</li>
        </ul>
        <p>Data sensor EWS (curah hujan, tinggi muka air, pasang surut, kecepatan angin) bukan data pribadi.</p>

        <h2>3. Penggunaan data</h2>
        <ul>
            <li>Membuat dan mengelola akun, serta memberi akses sesuai peran, wilayah, dan titik EWS yang disetujui administrator.</li>
            <li>Menampilkan data pemantauan dan prediksi, serta mengirim peringatan atau pemberitahuan melalui email, WhatsApp, dan pemberitahuan push aplikasi.</li>
            <li>Menjaga keamanan akun: menampilkan daftar sesi perangkat, memberi tahu login dari perangkat baru, dan mendeteksi penyalahgunaan.</li>
            <li>Memberi tahu administrator saat ada pendaftar baru yang perlu ditinjau.</li>
        </ul>
        <p>Kami <strong>tidak</strong> menjual data, <strong>tidak</strong> menampilkan iklan, dan <strong>tidak</strong> memakai data untuk profil pemasaran.</p>

        <h2>4. Pihak ketiga yang terlibat</h2>
        <ul>
            <li><strong>Penyedia email (SMTP)</strong> untuk mengirim email reset password, pemberitahuan, dan peringatan.</li>
            <li><strong>Fonnte</strong> (penyedia gateway WhatsApp) untuk mengirim pesan peringatan atau pemberitahuan ke nomor yang terdaftar.</li>
            <li><strong>Layanan push browser</strong> (mis. Google Firebase Cloud Messaging untuk Chrome/Android) untuk menyampaikan pemberitahuan terenkripsi ke perangkat Anda.</li>
            <li><strong>Open-Meteo / Google Weather</strong> untuk data prakiraan cuaca dan laut di lokasi stasiun EWS (hanya koordinat stasiun yang dikirim, tanpa data pribadi).</li>
            <li><strong>ipwho.is / ip-api.com</strong> untuk memperkirakan lokasi dari alamat IP saat login (hanya alamat IP yang dikirim).</li>
            <li><strong>OpenStreetMap</strong>: peta di aplikasi memuat gambar peta dari server OpenStreetMap, sehingga alamat IP Anda terlihat oleh server tersebut.</li>
            <li><strong>Google Maps</strong>: hanya terbuka jika Anda menekan tombol <em>Petunjuk arah</em> atau <em>Google Maps</em>, dan tunduk pada kebijakan privasi Google.</li>
        </ul>
        <p>Data juga dapat dibuka kepada instansi berwenang bila diwajibkan oleh peraturan perundang-undangan.</p>

        <h2>5. Penyimpanan dan keamanan</h2>
        <ul>
            <li>Semua komunikasi memakai koneksi terenkripsi (HTTPS).</li>
            <li>Password disimpan sebagai hash. Akses ke data dibatasi menurut peran pengguna.</li>
            <li>Aplikasi menyimpan salinan data pemantauan terakhir di perangkat Anda agar tetap bisa dibuka saat luring. Salinan ini dihapus saat Anda keluar (logout).</li>
            <li>Data akun disimpan selama akun aktif. Saat akun dihapus, data profil, akses, sesi perangkat, dan catatan login ikut dihapus. Catatan audit perubahan data yang pernah Anda lakukan tetap disimpan tanpa tautan ke akun untuk pertanggungjawaban sistem.</li>
        </ul>

        <h2>6. Hak Anda</h2>
        <p>Anda dapat melihat dan mengelola sesi perangkat di menu <em>Keamanan akun</em>, meminta koreksi data kepada administrator, dan <strong>menghapus akun Anda kapan saja</strong> melalui halaman <a href="/?page=delete-account<?= $fromApp ? '&amp;from=app' : '' ?>">Hapus Akun</a>.</p>

        <h2>7. Anak-anak</h2>
        <p>Layanan ini ditujukan untuk petugas dan perangkat desa berusia dewasa, bukan untuk anak-anak.</p>

        <h2>8. Perubahan kebijakan</h2>
        <p>Kebijakan ini dapat diperbarui sewaktu-waktu. Tanggal berlaku di atas akan disesuaikan setiap ada perubahan.</p>

        <h2>9. Kontak</h2>
        <p>Pertanyaan tentang privasi dapat dikirim ke <?= $mail ?> (<?= e($contact['name']) ?>).</p>
    <?php else: ?>
        <?php if ($message !== null): ?>
            <div class="notice legal-done" role="status"><?= e($message) ?></div>
        <?php endif; ?>
        <?php foreach ($errors as $error): ?>
            <p class="field-error legal-error"><?= e($error) ?></p>
        <?php endforeach; ?>

        <h2>Yang dihapus</h2>
        <ul>
            <li>Akun (nama, email, password) dan profil pendaftaran (nomor HP, desa/instansi, jabatan).</li>
            <li>Hak akses: peran, cakupan wilayah, jenis EWS, dan titik EWS.</li>
            <li>Seluruh sesi login, riwayat perangkat, dan catatan login (IP, perangkat, lokasi login).</li>
            <li>Langganan pemberitahuan push di semua perangkat Anda.</li>
            <li>Data pemantauan yang tersimpan di aplikasi pada perangkat ini dihapus saat Anda keluar atau menghapus aplikasi.</li>
        </ul>
        <h2>Yang tetap disimpan</h2>
        <ul>
            <li>Catatan audit perubahan data yang pernah Anda lakukan di sistem (misalnya mengubah data stasiun atau menangani peringatan), <strong>tanpa tautan ke akun Anda</strong>, untuk pertanggungjawaban sistem.</li>
            <li>Laporan lapangan (catatan, foto, lokasi) dan centang checklist SOP yang pernah Anda kirim, <strong>tanpa tautan ke akun Anda</strong>, karena menjadi bagian dari catatan penanganan kejadian.</li>
            <li>Data sensor EWS dan riwayat kejadian peringatan, karena bukan data pribadi.</li>
        </ul>
        <p>Penghapusan berlaku <strong>langsung dan permanen</strong>. Untuk memakai layanan lagi, Anda perlu mendaftar ulang dan menunggu persetujuan administrator.</p>

        <?php if ($user !== null): ?>
            <?php $blocker = self_delete_blocker($user); ?>
            <section class="legal-card legal-danger">
                <h2>Hapus akun <?= e((string) $user['name']) ?></h2>
                <p class="legal-account"><?= e((string) $user['email']) ?></p>
                <?php if ($blocker !== null): ?>
                    <p class="legal-blocked"><?= e($blocker) ?></p>
                <?php else: ?>
                    <form method="post" action="/?page=delete-account<?= $fromApp ? '&amp;from=app' : '' ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <label for="password">Password akun</label>
                        <div class="password-field">
                            <input id="password" name="password" type="password" autocomplete="current-password" required>
                        </div>
                        <label for="confirm">Ketik <strong>HAPUS</strong> untuk mengonfirmasi</label>
                        <input id="confirm" name="confirm" type="text" autocomplete="off" autocapitalize="characters" pattern="HAPUS" placeholder="HAPUS" required>
                        <button type="submit" class="legal-delete">Hapus akun saya secara permanen</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <section class="legal-card">
                <h2>Cara menghapus akun</h2>
                <ol>
                    <li>Masuk ke akun EWS Anda.</li>
                    <li>Masukkan password dan ketik <strong>HAPUS</strong> untuk konfirmasi.</li>
                    <li>Akun langsung dihapus dan Anda otomatis keluar.</li>
                </ol>
                <a class="auth-button" href="/?page=delete-account&amp;login=1">Masuk untuk menghapus akun</a>
                <p class="legal-help">Lupa password? <a href="/?page=forgot-password">Atur ulang password</a> terlebih dahulu. Jika tetap tidak bisa masuk, kirim permintaan penghapusan dari email yang terdaftar ke <?= $mail ?>. Permintaan diproses paling lambat 30 hari.</p>
            </section>
        <?php endif; ?>
        <p class="legal-help">Baca juga <a href="/?page=privacy<?= $fromApp ? '&amp;from=app' : '' ?>">Kebijakan Privasi</a>.</p>
    <?php endif; ?>
    </main>
    <footer class="legal-container legal-footer">
        © <?= date('Y') ?> Early Warning System ·
        <a href="/?page=privacy<?= $fromApp ? '&amp;from=app' : '' ?>">Kebijakan Privasi</a> ·
        <a href="/?page=delete-account<?= $fromApp ? '&amp;from=app' : '' ?>">Hapus Akun</a>
    </footer>
    </body>
    </html>
    <?php
    exit;
}

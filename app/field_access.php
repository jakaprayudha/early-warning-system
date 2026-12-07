<?php
declare(strict_types=1);

// Akses per titik EWS untuk perangkat desa / petugas lapangan.
//
// Akun yang punya baris di user_locations hanya melihat titik-titik EWS itu (boleh lebih dari
// satu, lintas jenis EWS): list_monitoring_locations() dan list_sensors() menyaring ke titik
// tersebut, sehingga halaman monitoring, feed data, peta, dan detail sensor ikut terbatas.
// Setelah login akun ini langsung masuk ke halaman EWS titik pertamanya; menu dashboard
// (kecuali Keamanan akun), kejadian, riwayat, dan administrasi tidak dapat dibuka.
// Akun tanpa baris user_locations tetap memakai cakupan wilayah (user_regions) seperti biasa.

// Jenis EWS (ews_access.php) ↔ kode bahaya lokasi (location_hazards).
function ews_hazard_codes(): array
{
    return ['weather' => 'weather', 'river' => 'river_flood', 'tide' => 'coastal_tide', 'tornado' => 'tornado'];
}

function account_types(): array
{
    return [
        'general' => 'Pengguna umum',
        'village' => 'Perangkat desa',
        'field' => 'Petugas lapangan',
    ];
}

// ID titik EWS yang boleh diakses; null = tidak dibatasi per titik.
function user_location_ids(?array $user): ?array
{
    static $cache = [];
    if ($user === null || ($user['role'] ?? '') === 'system_admin') {
        return null;
    }
    $id = (int) $user['id'];
    if (array_key_exists($id, $cache)) {
        return $cache[$id];
    }
    try {
        $statement = db()->prepare('SELECT location_id FROM user_locations WHERE user_id = ? ORDER BY location_id');
        $statement->execute([$id]);
        $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1146) {
            throw $error;
        }
        $ids = [];
    }

    return $cache[$id] = $ids === [] ? null : $ids;
}

function user_is_point_restricted(?array $user): bool
{
    return user_location_ids($user) !== null;
}

// Jenis EWS yang dimiliki titik-titik akun ini (urutan sesuai ews_types()).
function user_point_ews_types(array $locationIds): array
{
    if ($locationIds === []) {
        return [];
    }
    $statement = db()->prepare(
        'SELECT DISTINCT hazard_code FROM location_hazards WHERE location_id IN (' . implode(',', array_fill(0, count($locationIds), '?')) . ')'
    );
    $statement->execute($locationIds);
    $hazards = $statement->fetchAll(PDO::FETCH_COLUMN);

    return array_keys(array_filter(ews_hazard_codes(), static fn(string $hazard): bool => in_array($hazard, $hazards, true)));
}

// Semua titik EWS aktif dikelompokkan per jenis EWS — untuk formulir pendaftaran dan admin.
// [ews_type => [['id','code','name','region_name'], ...]]
function ews_point_catalog(bool $activeOnly = true): array
{
    $rows = db()->query(
        'SELECT l.id, l.code, l.name, l.is_active, r.name AS region_name, h.hazard_code
         FROM monitoring_locations l
         JOIN regions r ON r.id = l.region_id
         JOIN location_hazards h ON h.location_id = l.id'
        . ($activeOnly ? ' WHERE l.is_active = 1' : '') . '
         ORDER BY l.name'
    )->fetchAll();
    $byHazard = array_flip(ews_hazard_codes());
    $catalog = [];
    foreach (array_keys(ews_types()) as $type) {
        $catalog[$type] = [];
    }
    foreach ($rows as $row) {
        $type = $byHazard[$row['hazard_code']] ?? null;
        if ($type !== null) {
            $catalog[$type][(int) $row['id']] = $row;
        }
    }

    return array_map('array_values', $catalog);
}

function ews_point_names(): array
{
    $names = [];
    foreach (ews_point_catalog(false) as $type => $points) {
        foreach ($points as $point) {
            $names[(int) $point['id']] = (string) $point['name'];
        }
    }

    return $names;
}

// Validasi daftar ID titik dari formulir.
function normalize_location_ids(mixed $input): array
{
    if ($input === null || $input === '') {
        return [];
    }
    if (!is_array($input)) {
        throw new InvalidArgumentException('Pilihan titik EWS tidak valid.');
    }
    $ids = [];
    foreach ($input as $value) {
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new InvalidArgumentException('Pilihan titik EWS tidak valid.');
        }
        $ids[(int) $value] = true;
    }
    $ids = array_keys($ids);
    if (count($ids) > 200) {
        throw new InvalidArgumentException('Terlalu banyak titik EWS dipilih.');
    }
    if ($ids !== []) {
        $check = db()->prepare('SELECT COUNT(*) FROM monitoring_locations WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $check->execute($ids);
        if ((int) $check->fetchColumn() !== count($ids)) {
            throw new InvalidArgumentException('Satu atau lebih titik EWS tidak ditemukan.');
        }
    }
    sort($ids);

    return $ids;
}

function save_user_locations(int $userId, array $locationIds): void
{
    db()->prepare('DELETE FROM user_locations WHERE user_id = ?')->execute([$userId]);
    $insert = db()->prepare('INSERT INTO user_locations (user_id, location_id) VALUES (?, ?)');
    foreach ($locationIds as $locationId) {
        $insert->execute([$userId, (int) $locationId]);
    }
}

function user_locations_map(): array
{
    $map = [];
    try {
        foreach (db()->query('SELECT user_id, location_id FROM user_locations ORDER BY location_id')->fetchAll() as $row) {
            $map[(int) $row['user_id']][] = (int) $row['location_id'];
        }
    } catch (PDOException) {
        return [];
    }

    return $map;
}

function user_profiles_map(): array
{
    try {
        return db()->query('SELECT * FROM user_profiles')->fetchAll(PDO::FETCH_UNIQUE);
    } catch (PDOException) {
        return [];
    }
}

// Profil pendaftar (jenis akun, HP/WA, desa/instansi, jabatan).
function parse_profile_input(array $post, bool $requireContact): array
{
    $type = (string) ($post['account_type'] ?? 'general');
    if (!isset(account_types()[$type])) {
        throw new InvalidArgumentException('Jenis akun tidak valid.');
    }
    $phone = preg_replace('/[\s\-().]/', '', trim((string) ($post['phone'] ?? ''))) ?? '';
    $organization = trim((string) ($post['organization'] ?? ''));
    $position = trim((string) ($post['position'] ?? ''));
    if ($phone !== '' && preg_match('/^\+?[0-9]{9,15}$/', $phone) !== 1) {
        throw new InvalidArgumentException('Nomor HP/WhatsApp tidak valid (9–15 digit).');
    }
    if ($requireContact && $type !== 'general') {
        if ($phone === '') {
            throw new InvalidArgumentException('Nomor HP/WhatsApp wajib diisi untuk ' . strtolower(account_types()[$type]) . '.');
        }
        if ($organization === '') {
            throw new InvalidArgumentException('Nama desa / instansi wajib diisi.');
        }
    }
    if (mb_strlen($organization) > 160 || mb_strlen($position) > 120) {
        throw new InvalidArgumentException('Nama desa/instansi maks. 160 karakter dan jabatan maks. 120 karakter.');
    }

    return ['account_type' => $type, 'phone' => $phone, 'organization' => $organization, 'position' => $position];
}

function save_user_profile(int $userId, array $profile): void
{
    $now = time();
    db()->prepare(
        'INSERT INTO user_profiles (user_id, account_type, phone, organization, position, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE account_type = VALUES(account_type), phone = VALUES(phone),
             organization = VALUES(organization), position = VALUES(position), updated_at = VALUES(updated_at)'
    )->execute([$userId, $profile['account_type'], $profile['phone'], $profile['organization'], $profile['position'], $now, $now]);
}

// Halaman yang boleh dibuka akun titik EWS. false → arahkan ke halaman EWS-nya.
function point_user_may_open(string $page, string $section): bool
{
    if (in_array($page, ['admin', 'history'], true)) {
        return false;
    }
    if ($page === 'alerts') {
        // Hanya kejadian yang ditugaskan kepadanya (list_alert_events/alert_event_is_visible), tindakan: catatan.
        return $_SERVER['REQUEST_METHOD'] !== 'POST' || in_array($_POST['action'] ?? '', ['note'], true);
    }
    if ($page === 'dashboard') {
        // Sama dengan menu yang tampil untuk akun titik (views.php): keamanan akun, prediksi, laporan lapangan.
        return in_array($section, ['security', 'forecast', 'field-reports'], true);
    }

    return true;
}

// ---------------------------------------------------------------- pemberitahuan pendaftar baru

// Batas pemberitahuan per jam: halaman Daftar terbuka untuk umum, jadi pendaftaran massal tidak
// boleh membanjiri kotak masuk admin. Di atas batas ini admin tetap melihat angka "Menunggu
// persetujuan" di menu Pengguna & akses.
const SIGNUP_NOTIFY_PER_HOUR = 10;

// Dijadwalkan setelah respons terkirim agar halaman Daftar tidak menunggu SMTP/WhatsApp.
function signup_notify_admins_later(int $userId): void
{
    register_shutdown_function(static function () use ($userId): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        try {
            signup_notify_admins($userId);
        } catch (Throwable $error) {
            error_log('Pemberitahuan pendaftar baru gagal: ' . $error->getMessage());
        }
    });
}

// Mengembalikan jumlah email & WA yang dikirim (untuk pengujian/log).
function signup_notify_admins(int $userId): array
{
    $result = ['email' => 0, 'wa' => 0, 'skipped' => ''];
    $recent = db()->prepare("SELECT COUNT(*) FROM access_audit_log WHERE action = 'auth.signup' AND created_at >= ?");
    $recent->execute([time() - 3600]);
    if ((int) $recent->fetchColumn() > SIGNUP_NOTIFY_PER_HOUR) {
        $result['skipped'] = 'batas per jam terlampaui';

        return $result;
    }
    $statement = db()->prepare('SELECT id, name, email, role, status, created_at FROM users WHERE id = ?');
    $statement->execute([$userId]);
    $applicant = $statement->fetch();
    if ($applicant === false || $applicant['status'] !== 'pending') {
        $result['skipped'] = 'akun tidak menunggu persetujuan';

        return $result;
    }
    $profile = user_profiles_map()[$userId] ?? null;
    $type = (string) ($profile['account_type'] ?? 'general');
    $points = [];
    $names = ews_point_names();
    foreach (user_locations_map()[$userId] ?? [] as $locationId) {
        $points[] = $names[$locationId] ?? ('#' . $locationId);
    }
    $pending = (int) db()->query("SELECT COUNT(*) FROM users WHERE status = 'pending'")->fetchColumn();
    $time = function_exists('email_alert_time') ? email_alert_time((int) $applicant['created_at']) : date('d M Y H:i', (int) $applicant['created_at']);
    $details = ['Nama' => (string) $applicant['name'], 'Email' => (string) $applicant['email'], 'Jenis akun' => account_types()[$type] ?? $type];
    if ($profile !== null && $type !== 'general') {
        $details['Desa / instansi'] = $profile['organization'] !== '' ? $profile['organization'] : '—';
        $details['Jabatan'] = $profile['position'] !== '' ? $profile['position'] : '—';
        $details['No. HP / WA'] = $profile['phone'] !== '' ? $profile['phone'] : '—';
        $details['Titik EWS diminta'] = $points === [] ? '—' : implode(', ', $points);
    }
    $details['Waktu daftar'] = $time;
    $base = rtrim((string) (env_value('APP_BASE_URL') ?? ''), '/');
    $link = $base === '' ? null : $base . '/?page=admin&status=pending';
    $title = 'Pendaftar baru menunggu persetujuan';
    $lead = $applicant['name'] . ' mendaftar sebagai ' . strtolower($details['Jenis akun'])
        . ($points === [] ? '' : ' untuk ' . count($points) . ' titik EWS') . '. Saat ini ada ' . $pending . ' akun menunggu persetujuan.';
    $reason = 'Anda menerima pemberitahuan ini sebagai administrator sistem EWS. Periksa identitas pendaftar sebelum menyetujui akses.';

    $admins = db()->query(
        "SELECT u.id, u.name, u.email, p.phone FROM users u LEFT JOIN user_profiles p ON p.user_id = u.id
         WHERE u.role = 'system_admin' AND u.status = 'active'"
    )->fetchAll();

    if (function_exists('smtp_config') && smtp_config() !== null) {
        $text = $title . "\n\n" . $lead . "\n\n";
        foreach ($details as $label => $value) {
            $text .= str_pad($label, 18) . ': ' . $value . "\n";
        }
        $text .= ($link === null ? '' : "\nTinjau pendaftar: " . $link . "\n") . "\n" . $reason . "\n";
        $html = function_exists('email_alert_html')
            ? email_alert_html('watch', $title, $lead, $details, $link, $link === null ? null : 'Tinjau pendaftar', $reason)
            : null;
        foreach ($admins as $admin) {
            try {
                send_smtp_mail((string) $admin['email'], '[EWS] Pendaftar baru: ' . $applicant['name'] . ' (' . $details['Jenis akun'] . ')', $text, $html);
                $result['email']++;
            } catch (Throwable $error) {
                error_log('Email pendaftar baru ke ' . $admin['email'] . ' gagal: ' . $error->getMessage());
            }
        }
    }

    if (function_exists('wa_configured') && wa_configured()) {
        $country = wa_settings()['country_code'];
        $targets = [];
        foreach ($admins as $admin) {
            $target = ($admin['phone'] ?? '') === '' ? null : wa_normalize_target((string) $admin['phone'], $country);
            if ($target !== null) {
                $targets[$target] = (string) $admin['name'];
            }
        }
        if ($targets !== []) {
            $wa = ['🆕 *' . $title . '*', '', $lead, ''];
            foreach ($details as $label => $value) {
                $wa[] = '• ' . $label . ': ' . $value;
            }
            if ($link !== null) {
                $wa[] = '';
                $wa[] = 'Tinjau: ' . $link;
            }
            $batch = 'signup:' . $userId;
            wa_queue($batch, 'signup', null, null, null, $targets, implode("\n", $wa), time());
            wa_deliver_batch($batch, wa_settings());
            $sent = db()->prepare("SELECT COUNT(*) FROM wa_outbox WHERE batch_key = ? AND status = 'sent'");
            $sent->execute([$batch]);
            $result['wa'] = (int) $sent->fetchColumn();
        }
    }

    return $result;
}

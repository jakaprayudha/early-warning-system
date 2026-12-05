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
    if (in_array($page, ['admin', 'alerts', 'history'], true)) {
        return false;
    }
    if ($page === 'dashboard') {
        return $section === 'security';
    }

    return true;
}

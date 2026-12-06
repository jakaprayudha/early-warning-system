<?php
declare(strict_types=1);

// Laporan lapangan: petugas/perangkat desa mengirim kondisi di sekitar stasiun EWS dari aplikasi mobile
// (kategori, tingkat yang terlihat, nilai, catatan, foto, lokasi GPS opsional). Laporan tampil di aplikasi dan
// di dashboard web (menu Laporan lapangan) untuk ditindaklanjuti; laporan baru dikirim sebagai push ke petugas
// penanganan (izin handle_alerts) yang boleh melihat stasiun itu.
// Foto diperkecil di perangkat lalu diproses ulang di server (GD) sehingga metadata EXIF/GPS foto terbuang,
// disimpan di storage/uploads (di luar public/) dan hanya disajikan ke pengguna yang boleh melihat laporannya.

require_once __DIR__ . '/push.php';

const FIELD_REPORT_PHOTO_MAX_BYTES = 8 * 1024 * 1024;
const FIELD_REPORT_PHOTO_MAX_SIDE = 1600;

function field_report_categories(): array
{
    return [
        'normal' => 'Kondisi aman',
        'water_rise' => 'Air naik / genangan',
        'heavy_rain' => 'Hujan lebat',
        'wind' => 'Angin kencang / pohon tumbang',
        'device' => 'Alat rusak / terganggu',
        'other' => 'Lainnya',
    ];
}

function field_report_statuses(): array
{
    return ['new' => 'Baru', 'in_progress' => 'Ditindaklanjuti', 'resolved' => 'Selesai'];
}

function field_report_level_labels(): array
{
    return ['normal' => 'Normal', 'watch' => 'Waspada', 'alert' => 'Siaga', 'warning' => 'Awas'];
}

function field_report_upload_dir(): string
{
    return dirname(__DIR__) . '/storage/uploads/field-reports';
}

// Simpan foto unggahan sebagai JPEG baru (tanpa EXIF), sisi terpanjang maks. 1600 px. Kembalikan path relatif.
function field_report_store_photo(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        throw new InvalidArgumentException('Foto gagal diunggah. Coba lagi.');
    }
    if ((int) $file['size'] > FIELD_REPORT_PHOTO_MAX_BYTES) {
        throw new InvalidArgumentException('Ukuran foto maksimal 8 MB.');
    }
    $info = @getimagesize((string) $file['tmp_name']);
    if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        throw new InvalidArgumentException('Foto harus berformat JPG, PNG, atau WebP.');
    }
    if ($info[0] * $info[1] > 40_000_000) {
        throw new InvalidArgumentException('Resolusi foto terlalu besar.');
    }
    $image = @imagecreatefromstring((string) file_get_contents((string) $file['tmp_name']));
    if ($image === false) {
        throw new InvalidArgumentException('Foto tidak dapat dibaca.');
    }
    // Foto langsung dari kamera (bila tidak diperkecil di perangkat) bisa membawa orientasi EXIF.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data((string) $file['tmp_name']);
        $rotate = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
        if ($rotate !== 0) {
            $rotated = imagerotate($image, $rotate, 0);
            if ($rotated !== false) {
                $image = $rotated;
            }
        }
    }
    $width = imagesx($image);
    $height = imagesy($image);
    $scale = min(1, FIELD_REPORT_PHOTO_MAX_SIDE / max($width, $height));
    if ($scale < 1) {
        $image = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC) ?: $image;
    }
    $relative = date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.jpg';
    $path = field_report_upload_dir() . '/' . $relative;
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
        throw new RuntimeException('Folder foto tidak dapat dibuat.');
    }
    if (!imagejpeg($image, $path, 82)) {
        throw new RuntimeException('Foto tidak dapat disimpan.');
    }

    return $relative;
}

function field_report_photo_file(?string $relative): ?string
{
    if ($relative === null || $relative === '' || preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.jpg$#', $relative) !== 1) {
        return null;
    }
    $path = field_report_upload_dir() . '/' . $relative;

    return is_file($path) ? $path : null;
}

// Kode stasiun yang boleh dilihat pengguna, per jenis EWS.
function field_report_visible_codes(array $user): array
{
    $visible = [];
    foreach (array_keys(ews_types()) as $type) {
        if (!user_can_view_ews($user, $type)) {
            continue;
        }
        foreach (ews_stations_for($user, $type) as $station) {
            $visible[$type][] = (string) $station['code'];
        }
    }

    return $visible;
}

function field_report_scope_sql(array $user, array &$params, ?string $type = null, ?string $code = null): string
{
    $parts = [];
    foreach (field_report_visible_codes($user) as $t => $codes) {
        if (($type !== null && $t !== $type) || $codes === []) {
            continue;
        }
        if ($code !== null) {
            if (!in_array($code, $codes, true)) {
                continue;
            }
            $codes = [$code];
        }
        $parts[] = '(r.ews_type = ? AND r.station_code IN (' . implode(',', array_fill(0, count($codes), '?')) . '))';
        $params[] = $t;
        array_push($params, ...$codes);
    }

    return $parts === [] ? '0 = 1' : '(' . implode(' OR ', $parts) . ')';
}

function field_report_list(array $user, array $filters = [], int $limit = 50, int $offset = 0): array
{
    $params = [];
    $where = [field_report_scope_sql($user, $params, $filters['type'] ?? null, $filters['code'] ?? null)];
    if (isset($filters['status']) && isset(field_report_statuses()[$filters['status']])) {
        $where[] = 'r.status = ?';
        $params[] = $filters['status'];
    }
    if (isset($filters['id'])) {
        $where[] = 'r.id = ?';
        $params[] = (int) $filters['id'];
    }
    if (isset($filters['since'])) {
        $where[] = 'r.created_at >= ?';
        $params[] = (int) $filters['since'];
    }
    $statement = db()->prepare(
        'SELECT r.*, u.name AS reporter_name, u.role AS reporter_role, hb.name AS handler_name
         FROM field_reports r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN users hb ON hb.id = r.handled_by
         WHERE ' . implode(' AND ', $where) . ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset)
    );
    $statement->execute($params);

    return $statement->fetchAll();
}

function field_report_counts(array $user): array
{
    $params = [];
    $statement = db()->prepare('SELECT r.status, COUNT(*) FROM field_reports r WHERE ' . field_report_scope_sql($user, $params) . ' GROUP BY r.status');
    $statement->execute($params);

    return $statement->fetchAll(PDO::FETCH_KEY_PAIR) + ['new' => 0, 'in_progress' => 0, 'resolved' => 0];
}

function field_report_find(array $user, int $id): ?array
{
    $statement = db()->prepare('SELECT ews_type, station_code FROM field_reports WHERE id = ?');
    $statement->execute([$id]);
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }

    return field_report_list($user, ['type' => $row['ews_type'], 'code' => $row['station_code'], 'id' => $id], 1)[0] ?? null;
}

function field_report_create(array $user, string $type, array $station, array $input, ?array $photo): array
{
    $category = (string) ($input['category'] ?? '');
    if (!isset(field_report_categories()[$category])) {
        throw new InvalidArgumentException('Pilih jenis laporan.');
    }
    $level = (string) ($input['level'] ?? '');
    $level = $level === '' ? null : $level;
    if ($level !== null && !isset(field_report_level_labels()[$level])) {
        throw new InvalidArgumentException('Tingkat yang dipilih tidak valid.');
    }
    $value = trim(str_replace(',', '.', (string) ($input['value'] ?? '')));
    if ($value !== '' && (!is_numeric($value) || abs((float) $value) > 1e6)) {
        throw new InvalidArgumentException('Nilai yang terlihat harus angka.');
    }
    $note = trim((string) ($input['note'] ?? ''));
    $hasPhoto = $photo !== null && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if (mb_strlen($note) < 3 && !$hasPhoto) {
        throw new InvalidArgumentException('Tulis catatan singkat atau lampirkan foto.');
    }
    if (mb_strlen($note) > 2000) {
        throw new InvalidArgumentException('Catatan maksimal 2000 karakter.');
    }
    $lat = $input['lat'] ?? '';
    $lng = $input['lng'] ?? '';
    $hasGps = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
    $accuracy = is_numeric($input['accuracy'] ?? null) ? max(0, min(100000, (int) round((float) $input['accuracy']))) : null;
    $photoPath = $hasPhoto ? field_report_store_photo($photo) : null;
    $now = time();
    db()->prepare(
        'INSERT INTO field_reports (user_id, ews_type, station_code, station_name, category, observed_level, observed_value, note,
            latitude, longitude, accuracy_m, photo_path, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int) $user['id'], $type, (string) $station['code'], (string) $station['name'], $category, $level,
        $value === '' ? null : round((float) $value, 3), $note, $hasGps ? round((float) $lat, 7) : null, $hasGps ? round((float) $lng, 7) : null,
        $hasGps ? $accuracy : null, $photoPath, 'new', $now, $now,
    ]);
    $id = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO access_audit_log (actor_id, action, details, reason, created_at) VALUES (?, ?, ?, ?, ?)')->execute([
        (int) $user['id'], 'field_report.created',
        json_encode(['id' => $id, 'type' => $type, 'station' => $station['code'], 'category' => $category, 'level' => $level, 'photo' => $photoPath !== null], JSON_UNESCAPED_UNICODE),
        '', $now,
    ]);
    $row = field_report_find($user, $id);
    field_report_notify($row, $user);

    return $row;
}

function field_report_update_status(array $user, int $id, string $status, string $note): array
{
    if (!user_has_permission($user, 'handle_alerts')) {
        throw new InvalidArgumentException('Anda tidak memiliki izin menindaklanjuti laporan.');
    }
    if (!isset(field_report_statuses()[$status])) {
        throw new InvalidArgumentException('Status tidak valid.');
    }
    $row = field_report_find($user, $id);
    if ($row === null) {
        throw new InvalidArgumentException('Laporan tidak ditemukan.');
    }
    $note = mb_substr(trim($note), 0, 2000);
    $now = time();
    db()->prepare('UPDATE field_reports SET status = ?, response_note = ?, handled_by = ?, handled_at = ?, updated_at = ? WHERE id = ?')
        ->execute([$status, $note === '' ? $row['response_note'] : $note, (int) $user['id'], $now, $now, $id]);
    db()->prepare('INSERT INTO access_audit_log (actor_id, action, details, reason, created_at) VALUES (?, ?, ?, ?, ?)')->execute([
        (int) $user['id'], 'field_report.status_changed',
        json_encode(['id' => $id, 'from' => $row['status'], 'to' => $status], JSON_UNESCAPED_UNICODE), $note, $now,
    ]);

    return field_report_find($user, $id);
}

// Push ke petugas penanganan yang boleh melihat stasiun (pelapor sendiri tidak).
function field_report_notify(?array $row, array $reporter): void
{
    if ($row === null) {
        return;
    }
    try {
        $levels = field_report_level_labels();
        push_notify_station((string) $row['ews_type'], (string) $row['station_code'], push_message(
            'Laporan lapangan — ' . $row['station_name'],
            field_report_categories()[$row['category']] . ($row['observed_level'] !== null ? ' (' . $levels[$row['observed_level']] . ')' : '')
                . ' · ' . $reporter['name'] . ($row['note'] !== '' ? ': ' . mb_strimwidth((string) $row['note'], 0, 110, '…') : ''),
            '/?page=mobile#/report/' . (int) $row['id'],
            'ews-report-' . (int) $row['id'],
            (string) ($row['observed_level'] ?? 'normal')
        ), static fn(array $user): bool => (int) $user['id'] !== (int) $reporter['id'] && user_has_permission($user, 'handle_alerts'));
    } catch (Throwable $error) {
        error_log('[FIELD REPORT PUSH] ' . $error->getMessage());
    }
}

// Bentuk JSON untuk aplikasi mobile.
function field_report_json(array $row, array $user): array
{
    $iso = static fn(?int $ts): ?string => $ts === null ? null : forecast_iso($ts);

    return [
        'id' => (int) $row['id'],
        'type' => (string) $row['ews_type'],
        'code' => (string) $row['station_code'],
        'station' => (string) $row['station_name'],
        'category' => (string) $row['category'],
        'category_label' => field_report_categories()[$row['category']] ?? $row['category'],
        'level' => $row['observed_level'],
        'value' => $row['observed_value'] === null ? null : (float) $row['observed_value'],
        'note' => (string) $row['note'],
        'lat' => $row['latitude'] === null ? null : (float) $row['latitude'],
        'lng' => $row['longitude'] === null ? null : (float) $row['longitude'],
        'accuracy' => $row['accuracy_m'] === null ? null : (int) $row['accuracy_m'],
        'photo' => $row['photo_path'] === null ? null : '/?page=mobile-api&action=report-photo&id=' . (int) $row['id'],
        'status' => (string) $row['status'],
        'status_label' => field_report_statuses()[$row['status']] ?? $row['status'],
        'reporter' => $row['reporter_name'] ?? 'Akun dihapus',
        'mine' => (int) ($row['user_id'] ?? 0) === (int) $user['id'],
        'created_at' => $iso((int) $row['created_at']),
        'handler' => $row['handler_name'],
        'handled_at' => $iso($row['handled_at'] === null ? null : (int) $row['handled_at']),
        'response_note' => $row['response_note'],
    ];
}

// Sajikan foto laporan (cek akses lewat field_report_find).
function field_report_serve_photo(array $user, int $id): never
{
    $row = field_report_find($user, $id);
    $path = $row === null ? null : field_report_photo_file($row['photo_path']);
    if ($path === null) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

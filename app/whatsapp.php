<?php
declare(strict_types=1);

// Integrasi WhatsApp lewat Fonnte (https://fonnte.com) — menu Administrasi → Integrasi WhatsApp.
//
//   - Notifikasi EWS: pesan WA dikirim bersamaan dengan email notifikasi (mesin yang sama di
//     email_alerts.php), ke nomor anggota kelompok penerima + nomor/grup WA tambahan.
//   - Blast: pesan manual ke kelompok penerima / daftar nomor.
//   - Bot: Fonnte meneruskan pesan masuk ke webhook /?page=wa-webhook&key=…; bot membalas
//     perintah seperti "status", "sungai", "siaga".
// Token perangkat Fonnte disimpan terenkripsi di app_settings (wa.token). Semua pesan keluar
// tercatat di tabel wa_outbox. Fonnte menerima banyak tujuan dalam satu permintaan dan
// mengatur jeda antarpesan sendiri (parameter delay), sehingga satu batch = satu panggilan API.

require_once __DIR__ . '/settings.php';

const WA_MAX_ATTEMPTS = 3;
const WA_API = 'https://api.fonnte.com';
const WA_MAX_BLAST = 1000;

// ---------------------------------------------------------------- pengaturan

function wa_settings(): array
{
    $rows = settings_group('wa.');
    $token = '';
    $unreadable = false;
    if (($rows['token']['value'] ?? '') !== '') {
        $plain = settings_decrypt($rows['token']['value']);
        $unreadable = $plain === null;
        $token = $plain ?? '';
    }
    $value = static fn(string $key, string $default): string => isset($rows[$key]) ? $rows[$key]['value'] : $default;

    return [
        'token' => $token,
        'token_set' => $token !== '',
        'token_unreadable' => $unreadable,
        'country_code' => $value('country_code', '62'),
        'delay' => $value('delay', '2-5'),
        'bot_enabled' => $value('bot_enabled', '0') === '1',
        'bot_public' => $value('bot_public', '0') === '1',
        'webhook_secret' => $value('webhook_secret', ''),
        'updated_at' => isset($rows['token']) ? $rows['token']['updated_at'] : null,
        'updated_by' => $rows['token']['updated_by'] ?? null,
    ];
}

function wa_configured(): bool
{
    return wa_settings()['token'] !== '';
}

function wa_save_settings(array $input, int $actorId): void
{
    $current = wa_settings();
    $token = trim((string) ($input['token'] ?? ''));
    if ($token === '') {
        if (!$current['token_set']) {
            throw new InvalidArgumentException('Isi token perangkat Fonnte.');
        }
        $token = $current['token'];
    } elseif (preg_match('/^[A-Za-z0-9!@#$%^&*_+\-=.]{8,120}$/', $token) !== 1) {
        throw new InvalidArgumentException('Format token Fonnte tidak dikenali. Salin token dari menu Device di dashboard Fonnte.');
    }
    $country = preg_replace('/\D/', '', (string) ($input['country_code'] ?? '62')) ?? '';
    if ($country === '' || strlen($country) > 4) {
        throw new InvalidArgumentException('Kode negara tidak valid (Indonesia: 62).');
    }
    $delay = trim((string) ($input['delay'] ?? '2-5'));
    if (preg_match('/^(\d{1,2})(?:-(\d{1,2}))?$/', $delay, $m) !== 1 || (isset($m[2]) && (int) $m[2] < (int) $m[1])) {
        throw new InvalidArgumentException('Jeda antarpesan harus angka detik, mis. 3 atau 2-5.');
    }
    $db = db();
    $db->beginTransaction();
    try {
        settings_put_secret('wa.token', $token, $actorId);
        settings_put('wa.country_code', $country, $actorId);
        settings_put('wa.delay', $delay, $actorId);
        if ($current['webhook_secret'] === '') {
            settings_put('wa.webhook_secret', bin2hex(random_bytes(16)), $actorId);
        }
        record_settings_event($actorId, 'wa_updated', [
            'token_changed' => $token !== $current['token'] || $current['token_unreadable'],
            'country_code' => $country, 'delay' => $delay,
        ]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function wa_save_bot_settings(array $input, int $actorId, bool $regenerate = false): void
{
    $current = wa_settings();
    $db = db();
    $db->beginTransaction();
    try {
        if ($regenerate) {
            settings_put('wa.webhook_secret', bin2hex(random_bytes(16)), $actorId);
            record_settings_event($actorId, 'wa_bot_updated', ['webhook_secret' => 'diganti']);
        } else {
            $enabled = ($input['bot_enabled'] ?? '') === '1';
            $public = ($input['bot_public'] ?? '') === '1';
            settings_put('wa.bot_enabled', $enabled ? '1' : '0', $actorId);
            settings_put('wa.bot_public', $public ? '1' : '0', $actorId);
            if ($current['webhook_secret'] === '') {
                settings_put('wa.webhook_secret', bin2hex(random_bytes(16)), $actorId);
            }
            record_settings_event($actorId, 'wa_bot_updated', ['bot_enabled' => $enabled, 'bot_public' => $public]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function wa_clear_settings(int $actorId): void
{
    $db = db();
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM app_settings WHERE setting_key LIKE 'wa.%'");
        record_settings_event($actorId, 'wa_cleared', []);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function wa_base_url(): string
{
    $base = env_value('APP_BASE_URL');
    if ($base !== null) {
        return rtrim($base, '/');
    }
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';

    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
}

function wa_webhook_url(array $settings): ?string
{
    return $settings['webhook_secret'] === '' ? null : wa_base_url() . '/?page=wa-webhook&key=' . $settings['webhook_secret'];
}

// ---------------------------------------------------------------- nomor tujuan

// Nomor ke format internasional tanpa "+" (0812… → 62812…), atau ID grup WA (…@g.us).
function wa_normalize_target(string $raw, string $country = '62'): ?string
{
    $raw = trim($raw);
    if (preg_match('/^[0-9-]{10,40}@g\.us$/', $raw) === 1) {
        return $raw;
    }
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    if ($digits === '') {
        return null;
    }
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    } elseif (str_starts_with($digits, '0')) {
        $digits = $country . substr($digits, 1);
    } elseif (str_starts_with($digits, '8') && $country === '62' && !str_starts_with(trim($raw), '+')) {
        $digits = $country . $digits;
    }

    return strlen($digits) >= 9 && strlen($digits) <= 15 ? $digits : null;
}

// Daftar nomor/ID grup dari teks bebas (dipisah koma, titik koma, atau baris baru).
function wa_parse_targets(string $text, string $country = '62', int $max = 50): array
{
    $targets = [];
    foreach (preg_split('/[\n,;]+/', $text) ?: [] as $item) {
        $item = trim($item);
        if ($item === '') {
            continue;
        }
        $target = wa_normalize_target($item, $country);
        if ($target === null) {
            throw new InvalidArgumentException('Nomor WhatsApp tidak valid: ' . $item);
        }
        $targets[$target] = true;
    }
    if (count($targets) > $max) {
        throw new InvalidArgumentException('Maksimal ' . $max . ' nomor.');
    }

    // Kunci array berupa angka berubah menjadi int di PHP: kembalikan sebagai string.
    return array_map('strval', array_keys($targets));
}

function wa_mask(string $target): string
{
    if (str_ends_with($target, '@g.us')) {
        return 'Grup WA ' . substr($target, 0, 6) . '…';
    }

    return strlen($target) < 8 ? $target : substr($target, 0, 5) . str_repeat('•', strlen($target) - 8) . substr($target, -3);
}

// Nomor anggota aktif kelompok penerima: [nomor => nama].
function wa_group_targets(array $groupIds, ?string $country = null): array
{
    $groupIds = array_values(array_filter(array_map('intval', $groupIds)));
    if ($groupIds === []) {
        return [];
    }
    $country ??= wa_settings()['country_code'];
    $statement = db()->prepare(
        "SELECT m.name, m.phone FROM recipient_members m JOIN recipient_groups g ON g.id = m.group_id
         WHERE g.is_active = 1 AND m.is_active = 1 AND m.phone <> '' AND g.id IN (" . implode(',', array_fill(0, count($groupIds), '?')) . ')
         ORDER BY m.name'
    );
    $statement->execute($groupIds);
    $targets = [];
    foreach ($statement->fetchAll() as $row) {
        $target = wa_normalize_target((string) $row['phone'], $country);
        if ($target !== null && !isset($targets[$target])) {
            $targets[$target] = (string) $row['name'];
        }
    }

    return $targets;
}

// Penerima WA notifikasi EWS untuk satu jenis EWS: anggota kelompok terpilih + nomor tambahan.
function wa_alert_recipients(array $hazardConfig): array
{
    $targets = wa_group_targets($hazardConfig['groups']);
    foreach ($hazardConfig['phones'] ?? [] as $phone) {
        $targets[$phone] ??= '';
    }

    return $targets;
}

// ---------------------------------------------------------------- API Fonnte

function fonnte_request(string $endpoint, array $fields, ?string $token = null): array
{
    $token ??= wa_settings()['token'];
    if ($token === '') {
        throw new RuntimeException('Token Fonnte belum diatur: isi menu Integrasi WhatsApp.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi PHP cURL belum tersedia.');
    }
    $ch = curl_init(WA_API . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    unset($ch);
    if (!is_string($raw)) {
        throw new RuntimeException('Fonnte tidak dapat dihubungi: ' . $error);
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        throw new RuntimeException('Respons Fonnte tidak dikenali (HTTP ' . $status . '): ' . mb_substr(strip_tags($raw), 0, 150));
    }
    if (($payload['status'] ?? false) !== true) {
        $reason = (string) ($payload['reason'] ?? $payload['detail'] ?? 'tanpa keterangan');
        throw new RuntimeException('Fonnte menolak: ' . wa_reason_text($reason));
    }

    return $payload;
}

// Terjemahan alasan penolakan Fonnte yang umum.
function wa_reason_text(string $reason): string
{
    $hints = [
        'invalid token' => 'token salah atau perangkat sudah dihapus',
        'token invalid' => 'token salah atau perangkat sudah dihapus',
        'disconnected device' => 'perangkat WA terputus — scan ulang QR di dashboard Fonnte',
        'device disconnected' => 'perangkat WA terputus — scan ulang QR di dashboard Fonnte',
        'insufficient quota' => 'kuota pesan habis',
        'expired' => 'masa aktif paket habis',
        'invalid target' => 'nomor tujuan tidak valid / tidak terdaftar di WhatsApp',
        'target invalid' => 'nomor tujuan tidak valid / tidak terdaftar di WhatsApp',
    ];
    foreach ($hints as $needle => $hint) {
        if (stripos($reason, $needle) !== false) {
            return $reason . ' (' . $hint . ')';
        }
    }

    return $reason;
}

// Kirim satu pesan ke banyak tujuan [nomor => nama]; {name} di pesan diganti nama penerima oleh Fonnte.
// Mengembalikan ID pesan Fonnte per nomor (bila diberikan).
function fonnte_send(array $targets, string $message, ?array $settings = null): array
{
    $settings ??= wa_settings();
    if ($targets === []) {
        return [];
    }
    $list = [];
    $usesName = str_contains($message, '{name}');
    foreach ($targets as $target => $name) {
        $name = trim(str_replace([',', '|', "\n", "\r"], ' ', (string) $name));
        if ($name === '' && $usesName) {
            $name = 'Bapak/Ibu';
        }
        $list[] = $name === '' ? (string) $target : $target . '|' . $name;
    }
    $fields = ['target' => implode(',', $list), 'message' => $message, 'countryCode' => $settings['country_code']];
    if (count($targets) > 1) {
        $fields['delay'] = $settings['delay'];
    }
    $payload = fonnte_request('/send', $fields, $settings['token']);
    $ids = array_values((array) ($payload['id'] ?? []));
    $result = [];
    foreach (array_keys($targets) as $index => $target) {
        $result[$target] = isset($ids[$index]) ? (string) $ids[$index] : '';
    }

    return $result;
}

// Status perangkat: nomor, terhubung/tidak, paket, kuota, masa aktif.
function fonnte_device(?string $token = null): array
{
    $payload = fonnte_request('/device', [], $token);

    return [
        'device' => (string) ($payload['device'] ?? ''),
        'name' => (string) ($payload['name'] ?? ''),
        'connected' => strtolower((string) ($payload['device_status'] ?? '')) === 'connect',
        'status' => (string) ($payload['device_status'] ?? ''),
        'package' => (string) ($payload['package'] ?? ''),
        'quota' => (string) ($payload['quota'] ?? ''),
        'expired' => (string) ($payload['expired'] ?? ''),
        'messages' => (string) ($payload['messages'] ?? ''),
    ];
}

// ---------------------------------------------------------------- antrean & pengiriman

function wa_queue(string $batch, string $kind, ?string $hazard, ?int $sensorId, ?string $level, array $targets, string $message, int $now, ?int $createdBy = null): int
{
    $insert = db()->prepare(
        'INSERT IGNORE INTO wa_outbox (batch_key, kind, hazard_code, sensor_id, level, target, recipient_name, message, status, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $count = 0;
    foreach ($targets as $target => $name) {
        $insert->execute([$batch, $kind, $hazard, $sensorId, $level, (string) $target, mb_substr((string) $name, 0, 255), $message, 'pending', $createdBy, $now]);
        $count += $insert->rowCount();
    }
    if ($targets === []) {
        $insert->execute([$batch, $kind, $hazard, $sensorId, $level, '-', '', $message, 'skipped', $createdBy, $now]);
    }

    return $count;
}

// Kirim antrean: satu panggilan API per batch (pesan sama untuk semua tujuannya).
function wa_deliver(int $limit = 500): array
{
    $result = ['sent' => 0, 'failed' => 0];
    $settings = wa_settings();
    if ($settings['token'] === '') {
        return $result;
    }
    $rows = db()->query("SELECT * FROM wa_outbox WHERE status = 'pending' ORDER BY id LIMIT " . $limit)->fetchAll();
    $batches = [];
    foreach ($rows as $row) {
        $batches[$row['batch_key']][] = $row;
    }
    $update = db()->prepare('UPDATE wa_outbox SET status = ?, error = ?, provider_id = ?, attempts = attempts + 1, sent_at = ? WHERE id = ?');
    foreach ($batches as $batch) {
        $targets = [];
        foreach ($batch as $row) {
            $targets[$row['target']] = $row['recipient_name'];
        }
        try {
            $ids = fonnte_send($targets, (string) $batch[0]['message'], $settings);
            foreach ($batch as $row) {
                $update->execute(['sent', '', $ids[$row['target']] ?? '', time(), $row['id']]);
                $result['sent']++;
            }
        } catch (Throwable $error) {
            foreach ($batch as $row) {
                $final = (int) $row['attempts'] + 1 >= WA_MAX_ATTEMPTS;
                $update->execute([$final ? 'failed' : 'pending', mb_substr($error->getMessage(), 0, 250), '', null, $row['id']]);
                $result['failed'] += $final ? 1 : 0;
            }
        }
    }

    return $result;
}

function wa_history(int $limit = 30, ?array $kinds = null): array
{
    $where = $kinds === null ? '' : " WHERE kind IN ('" . implode("','", array_map(static fn($k) => preg_replace('/\W/', '', $k), $kinds)) . "')";

    return db()->query(
        'SELECT id, batch_key, kind, hazard_code, level, target, recipient_name, message, status, attempts, error, created_at, sent_at
         FROM wa_outbox' . $where . ' ORDER BY id DESC LIMIT ' . $limit
    )->fetchAll();
}

function wa_stats(int $since): array
{
    $statement = db()->prepare("SELECT status, COUNT(*) FROM wa_outbox WHERE created_at >= ? AND target <> '-' GROUP BY status");
    $statement->execute([$since]);

    return $statement->fetchAll(PDO::FETCH_KEY_PAIR) + ['sent' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0];
}

// Blast manual: antre lalu kirim langsung. Mengembalikan [antre, terkirim, gagal].
function wa_blast(array $targets, string $message, int $actorId): array
{
    $message = trim(str_replace("\r\n", "\n", $message));
    if ($message === '') {
        throw new InvalidArgumentException('Isi pesan blast.');
    }
    if (mb_strlen($message) > 4000) {
        throw new InvalidArgumentException('Pesan terlalu panjang (maks. 4000 karakter).');
    }
    if ($targets === []) {
        throw new InvalidArgumentException('Pilih kelompok penerima atau isi nomor tujuan.');
    }
    if (count($targets) > WA_MAX_BLAST) {
        throw new InvalidArgumentException('Maksimal ' . WA_MAX_BLAST . ' nomor per blast.');
    }
    $now = time();
    $batch = 'blast:' . $now . ':' . bin2hex(random_bytes(4));
    $queued = wa_queue($batch, 'blast', null, null, null, $targets, $message, $now, $actorId);
    $statement = db()->prepare('SELECT status, COUNT(*) FROM wa_outbox WHERE batch_key = ? GROUP BY status');
    wa_deliver();
    $statement->execute([$batch]);
    $counts = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
    record_settings_event($actorId, 'wa_blast', [
        'targets' => count($targets), 'sent' => (int) ($counts['sent'] ?? 0), 'failed' => (int) ($counts['failed'] ?? 0) + (int) ($counts['pending'] ?? 0),
        'preview' => mb_substr($message, 0, 120),
    ]);

    return [$queued, (int) ($counts['sent'] ?? 0), (int) ($counts['pending'] ?? 0) + (int) ($counts['failed'] ?? 0)];
}

function wa_blast_templates(): array
{
    return [
        'uji' => ['Uji coba sistem', "*UJI COBA SISTEM PERINGATAN DINI*\n\nHalo {name}, ini pesan uji coba dari Early Warning System. Tidak ada tindakan yang perlu dilakukan.\n\nTerima kasih."],
        'cuaca' => ['Imbauan cuaca ekstrem', "*IMBAUAN CUACA EKSTREM*\n\nYth. {name},\nBerpotensi terjadi hujan lebat disertai angin kencang di wilayah kita dalam beberapa jam ke depan.\n\n• Hindari berteduh di bawah pohon/baliho\n• Waspadai genangan dan longsor\n• Pantau informasi resmi\n\n_Early Warning System_"],
        'banjir' => ['Siaga banjir', "*SIAGA BANJIR*\n\nYth. {name},\nTinggi muka air sungai meningkat. Warga di bantaran sungai diminta bersiap evakuasi dan mengamankan dokumen penting.\n\nIkuti arahan petugas di lapangan.\n\n_Early Warning System_"],
        'aman' => ['Kondisi kembali aman', "*KONDISI KEMBALI AMAN*\n\nYth. {name},\nKondisi telah kembali normal. Terima kasih atas kewaspadaan dan kerja samanya.\n\n_Early Warning System_"],
    ];
}

// ---------------------------------------------------------------- bot (webhook)

// Dipanggil dari /?page=wa-webhook&key=… (tanpa login). Fonnte mengirim JSON atau form.
function handle_wa_webhook(): never
{
    header('Content-Type: application/json');
    $respond = static function (int $code, array $body): never {
        http_response_code($code);
        echo json_encode($body);
        exit;
    };
    try {
        $settings = wa_settings();
    } catch (Throwable) {
        $respond(503, ['status' => false]);
    }
    $key = (string) ($_GET['key'] ?? '');
    if ($settings['webhook_secret'] === '' || !hash_equals($settings['webhook_secret'], $key)) {
        $respond(403, ['status' => false]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        // Fonnte menguji URL webhook dengan GET; balas OK.
        $respond(200, ['status' => true, 'bot' => $settings['bot_enabled']]);
    }
    if (!$settings['bot_enabled'] || $settings['token'] === '') {
        $respond(200, ['status' => true, 'ignored' => 'bot nonaktif']);
    }
    $input = json_decode((string) file_get_contents('php://input'), true);
    $input = is_array($input) ? $input : $_POST;
    $sender = trim((string) ($input['sender'] ?? ''));
    $text = trim((string) ($input['message'] ?? $input['text'] ?? ''));
    $member = trim((string) ($input['member'] ?? ''));
    if ($sender === '' || $text === '' || str_contains($sender, 'status@broadcast')) {
        $respond(200, ['status' => true, 'ignored' => 'kosong']);
    }
    try {
        wa_bot_handle($sender, $member, (string) ($input['name'] ?? ''), $text, $settings);
    } catch (Throwable $error) {
        error_log('Bot WhatsApp gagal: ' . $error->getMessage());
    }
    $respond(200, ['status' => true]);
}

function wa_bot_handle(string $sender, string $member, string $name, string $text, array $settings): void
{
    $isGroup = str_ends_with($sender, '@g.us');
    $text = mb_strtolower(trim($text));
    $prefixed = preg_match('/^[!#\/.]/u', $text) === 1;
    if ($isGroup && !$prefixed) {
        return; // di grup, bot hanya menjawab perintah berawalan ! # / .
    }
    $command = trim((string) preg_replace('/^[!#\/.]+/u', '', $text));
    $target = $isGroup ? $sender : (wa_normalize_target($sender, $settings['country_code']) ?? $sender);
    $person = $isGroup ? (wa_normalize_target($member, $settings['country_code']) ?? $member) : $target;
    $now = time();

    if (!$settings['bot_public'] && !wa_bot_is_registered($person, $isGroup ? $sender : null, $settings['country_code'])) {
        // Satu balasan per hari untuk nomor tak terdaftar.
        $batch = 'bot-unreg:' . $target . ':' . date('Ymd', $now);
        $message = "Maaf, nomor Anda belum terdaftar sebagai penerima informasi Early Warning System.\nHubungi admin EWS untuk didaftarkan.";
        if (wa_queue($batch, 'bot', null, null, null, [$target => $name], $message, $now) > 0) {
            wa_deliver_batch($batch, $settings);
        }

        return;
    }
    $recent = db()->prepare("SELECT COUNT(*) FROM wa_outbox WHERE kind = 'bot' AND target = ? AND created_at > ?");
    $recent->execute([$target, $now - 60]);
    if ((int) $recent->fetchColumn() >= 6) {
        return; // batas balasan: 6 per menit per percakapan (mencegah loop antar-bot)
    }
    $reply = wa_bot_reply($command, $now);
    $batch = 'bot:' . $now . ':' . bin2hex(random_bytes(4));
    wa_queue($batch, 'bot', null, null, null, [$target => $name], $reply, $now);
    wa_deliver_batch($batch, $settings);
}

function wa_deliver_batch(string $batch, array $settings): void
{
    $rows = db()->prepare("SELECT * FROM wa_outbox WHERE batch_key = ? AND status = 'pending'");
    $rows->execute([$batch]);
    $update = db()->prepare('UPDATE wa_outbox SET status = ?, error = ?, provider_id = ?, attempts = attempts + 1, sent_at = ? WHERE id = ?');
    foreach ($rows->fetchAll() as $row) {
        try {
            $ids = fonnte_send([$row['target'] => $row['recipient_name']], (string) $row['message'], $settings);
            $update->execute(['sent', '', $ids[$row['target']] ?? '', time(), $row['id']]);
        } catch (Throwable $error) {
            $update->execute(['failed', mb_substr($error->getMessage(), 0, 250), '', null, $row['id']]);
        }
    }
}

// Terdaftar = nomor anggota aktif kelompok penerima, atau grup WA yang dipakai di notifikasi.
function wa_bot_is_registered(string $person, ?string $group, string $country): bool
{
    if ($group !== null && function_exists('email_alert_config')) {
        foreach (email_alert_config()['hazards'] as $h) {
            if (in_array($group, $h['phones'] ?? [], true)) {
                return true;
            }
        }
    }
    $phones = db()->query("SELECT m.phone FROM recipient_members m JOIN recipient_groups g ON g.id = m.group_id WHERE m.is_active = 1 AND g.is_active = 1 AND m.phone <> ''")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($phones as $phone) {
        if (wa_normalize_target((string) $phone, $country) === $person) {
            return true;
        }
    }

    return false;
}

function wa_bot_hazard_aliases(): array
{
    return [
        'cuaca' => 'weather', 'hujan' => 'weather',
        'sungai' => 'river_flood', 'banjir' => 'river_flood', 'air' => 'river_flood', 'tma' => 'river_flood',
        'pasut' => 'coastal_tide', 'pasang' => 'coastal_tide', 'pasang surut' => 'coastal_tide', 'rob' => 'coastal_tide',
        'tornado' => 'tornado', 'angin' => 'tornado',
    ];
}

function wa_bot_menu(): string
{
    return "🤖 *Bot Early Warning System*\n\nKetik salah satu perintah:\n"
        . "• *status* — kondisi semua sensor EWS\n"
        . "• *siaga* — hanya lokasi yang melewati ambang\n"
        . "• *cuaca* / *sungai* / *pasut* / *tornado* — kondisi per jenis EWS\n"
        . "• *menu* — tampilkan bantuan ini\n\n"
        . '_Di grup WA, awali perintah dengan ! (mis. !status)._';
}

function wa_bot_reply(string $command, int $now): string
{
    $command = trim((string) preg_replace('/\s+/', ' ', $command));
    $command = trim((string) preg_replace('/^(status|cek|info)\s+/', '', $command));
    if (in_array($command, ['', 'menu', 'help', 'bantuan', 'halo', 'hai', 'hi', 'start', 'p', 'ping'], true)) {
        return wa_bot_menu();
    }
    if (in_array($command, ['status', 'cek', 'semua', 'info'], true)) {
        return wa_bot_status(null, false, $now);
    }
    if (in_array($command, ['siaga', 'awas', 'waspada', 'peringatan', 'bahaya', 'alert'], true)) {
        return wa_bot_status(null, true, $now);
    }
    $aliases = wa_bot_hazard_aliases();
    if (isset($aliases[$command])) {
        return wa_bot_status($aliases[$command], false, $now);
    }

    return "Perintah *" . mb_substr($command, 0, 40) . "* tidak dikenal.\n\n" . wa_bot_menu();
}

// Kondisi sensor saat ini, dihitung dengan ambang & nilai yang sama dengan notifikasi.
function wa_bot_status(?string $onlyHazard, bool $onlyAlerts, int $now): string
{
    $config = email_alert_config();
    $levels = email_alert_levels();
    $since = $now - max(10, (int) $config['offline_minutes']) * 60;
    $sections = [];
    $flagged = 0;
    foreach (email_alert_sensors() as $sensor) {
        $hazard = email_alert_hazard_of((string) $sensor['param_code']);
        if ($hazard === null || ($onlyHazard !== null && $hazard !== $onlyHazard) || $sensor['status'] === 'inactive') {
            continue;
        }
        $unit = email_alert_hazards()[$hazard]['unit'];
        if ($sensor['status'] === 'maintenance') {
            $line = '🛠 ' . $sensor['location_name'] . ': pemeliharaan';
            $level = null;
        } else {
            $values = email_alert_recent_values($sensor, $hazard, $since, 1);
            if ($values === []) {
                $line = '⚫ ' . $sensor['location_name'] . ': tidak mengirim data';
                $level = null;
            } else {
                $level = email_alert_level_of((float) $values[0]['value'], email_alert_sensor_thresholds($sensor, $hazard));
                $line = email_alert_level_emoji($level) . ' ' . $sensor['location_name'] . ': *' . email_alert_number((float) $values[0]['value']) . ' ' . $unit . '* (' . $levels[$level]['label'] . ')';
            }
        }
        $isAlert = $level !== null && $level !== 'normal';
        $flagged += $isAlert ? 1 : 0;
        if ($onlyAlerts && !$isAlert) {
            continue;
        }
        $sections[$hazard][] = $line;
    }
    $out = ['📡 *' . ($onlyAlerts ? 'Lokasi melewati ambang' : 'Status EWS') . '*', email_alert_time($now), ''];
    if ($sections === []) {
        $out[] = $onlyAlerts ? '✅ Tidak ada lokasi yang melewati ambang saat ini.' : 'Belum ada sensor untuk jenis EWS ini.';
    }
    foreach (email_alert_hazards() as $code => $hazard) {
        if (!isset($sections[$code])) {
            continue;
        }
        $out[] = '*' . $hazard['label'] . '* — ' . mb_strtolower($hazard['what']);
        array_push($out, ...$sections[$code]);
        $out[] = '';
    }
    if (!$onlyAlerts && $onlyHazard === null) {
        $out[] = $flagged === 0 ? '✅ Semua lokasi dalam batas normal.' : '⚠️ ' . $flagged . ' lokasi melewati ambang.';
    }
    $base = email_alert_base_url();
    if ($base !== null) {
        $out[] = 'Peta & grafik: ' . $base . '/?page=ews';
    }
    $out[] = '_Ketik *menu* untuk bantuan._';

    return trim(implode("\n", $out));
}

// Dipanggil dari cron: kirim ulang antrean WA (mis. blast yang gagal) tanpa menggagalkan sinkronisasi.
function wa_deliver_safely(): array
{
    try {
        return wa_deliver();
    } catch (Throwable $error) {
        if ($error instanceof PDOException && settings_table_missing($error)) {
            return ['skipped' => 'tabel wa_outbox belum ada — jalankan php bin/migrate.php'];
        }
        error_log('Pengiriman WhatsApp gagal: ' . $error->getMessage());

        return ['error' => $error->getMessage()];
    }
}

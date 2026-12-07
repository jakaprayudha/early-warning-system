<?php
declare(strict_types=1);

// Notifikasi email per sensor EWS (menu Administrasi → Notifikasi email).
//
// Dijalankan setelah setiap sinkronisasi data (bin/sync-ews.php, tiap menit). Untuk setiap sensor
// aktif dari jenis EWS yang diaktifkan, tingkat saat ini (Normal/Waspada/Siaga/Awas) dihitung dari
// ambang yang disetujui — ambang yang sama dengan halaman monitoring — lalu dibandingkan dengan
// tingkat sebelumnya (tabel email_alert_state). Email dikirim hanya saat ada perubahan:
//   up       naik tingkat (mencapai tingkat minimal yang diatur)
//   down     turun tingkat tetapi masih di atas batas
//   normal   kembali di bawah batas notifikasi
//   offline  sensor tidak mengirim data selama N menit; online: kembali mengirim
//   digest   ringkasan harian pada jam yang diatur
// Pengaman spam: perubahan tingkat harus terkonfirmasi beberapa pembacaan berturut-turut,
// penurunan memakai batas reset (histeresis), dan pemberitahuan turun/kembali normal ditunda
// beberapa menit setelah peringatan terakhir. Kenaikan tingkat selalu dikirim segera.
// Saat sensor pertama kali dipantau, tingkatnya dicatat tanpa mengirim email.
// Kanal: email (SMTP, menu Integrasi email) dan/atau WhatsApp (Fonnte, menu Integrasi WhatsApp);
// keduanya memakai keputusan yang sama, isi pesan WA berupa teks ringkas (whatsapp.php).
// Push aplikasi mobile (push.php): kenaikan tingkat dikirim ke pengguna yang mengaktifkan pemberitahuan di
// aplikasinya dan boleh melihat stasiun itu; berjalan juga saat email/WA nonaktif (pengguna memilih sendiri).
// Peringatan dini dari prediksi memakai pengaturan forecast_* di sini (forecast_alerts.php).

require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/push.php';

const EMAIL_ALERT_MAX_ATTEMPTS = 3;

function email_alert_hazards(): array
{
    return [
        'weather' => ['param' => 'rain_1h', 'label' => 'EWS Cuaca', 'what' => 'Curah hujan 1 jam', 'unit' => 'mm', 'page' => 'weather-monitor'],
        'river_flood' => ['param' => 'water_level', 'label' => 'EWS Sungai', 'what' => 'Tinggi muka air', 'unit' => 'cm', 'page' => 'river-monitor'],
        'coastal_tide' => ['param' => 'tide_height', 'label' => 'EWS Pasang surut', 'what' => 'Tinggi pasang', 'unit' => 'cm', 'page' => 'tide-monitor'],
        'tornado' => ['param' => 'wind_speed', 'label' => 'EWS Tornado', 'what' => 'Kecepatan angin', 'unit' => 'km/jam', 'page' => 'tornado-monitor'],
    ];
}

function email_alert_levels(): array
{
    return [
        'normal' => ['label' => 'Normal', 'rank' => 0, 'color' => '#1f9d72', 'soft' => '#e8f7f1'],
        'watch' => ['label' => 'Waspada', 'rank' => 1, 'color' => '#c99a06', 'soft' => '#fdf6dc'],
        'alert' => ['label' => 'Siaga', 'rank' => 2, 'color' => '#e07b1a', 'soft' => '#fdeedd'],
        'warning' => ['label' => 'Awas', 'rank' => 3, 'color' => '#c0392b', 'soft' => '#fbe7e5'],
    ];
}

function email_alert_rank(string $level): int
{
    return email_alert_levels()[$level]['rank'] ?? 0;
}

function email_alert_level_by_rank(int $rank): string
{
    foreach (email_alert_levels() as $key => $level) {
        if ($level['rank'] === $rank) {
            return $key;
        }
    }

    return 'normal';
}

// Ambang bawaan EWS cuaca bila belum ada ambang curah hujan (rain_1h) yang disetujui:
// kategori hujan per jam BMKG — lebat ≥ 10, sangat lebat ≥ 20, ekstrem ≥ 50 mm dalam 1 jam.
function email_alert_weather_defaults(): array
{
    return [
        'watch' => ['op' => '>=', 'value' => 10.0, 'reset' => null],
        'alert' => ['op' => '>=', 'value' => 20.0, 'reset' => null],
        'warning' => ['op' => '>=', 'value' => 50.0, 'reset' => null],
    ];
}

// ---------------------------------------------------------------- pengaturan

function email_alert_default_config(): array
{
    $hazards = [];
    foreach (array_keys(email_alert_hazards()) as $code) {
        $hazards[$code] = ['enabled' => true, 'min_level' => 'watch', 'groups' => [], 'emails' => [], 'phones' => []];
    }

    return [
        'enabled' => false,
        'email_enabled' => true,
        'wa_enabled' => false,
        'hazards' => $hazards,
        'notify_down' => true,
        'notify_normal' => true,
        'notify_offline' => true,
        'notify_online' => true,
        'offline_minutes' => 30,
        'confirm_readings' => 2,
        'clear_delay_minutes' => 30,
        'digest_enabled' => false,
        'digest_time' => '07:00',
        'push_enabled' => true,
        'forecast_enabled' => false,
        'forecast_min_level' => 'watch',
        'forecast_lead_hours' => 12,
    ];
}

function email_alert_config(): array
{
    $config = email_alert_default_config();
    $stored = json_decode((string) settings_value('notify.config'), true);
    if (!is_array($stored)) {
        return $config;
    }
    foreach ($config as $key => $default) {
        if ($key === 'hazards' || !array_key_exists($key, $stored)) {
            continue;
        }
        $config[$key] = is_bool($default) ? (bool) $stored[$key] : (is_int($default) ? (int) $stored[$key] : (string) $stored[$key]);
    }
    if (!in_array($config['forecast_min_level'], ['watch', 'alert', 'warning'], true)) {
        $config['forecast_min_level'] = 'watch';
    }
    $config['forecast_lead_hours'] = max(1, min(24, $config['forecast_lead_hours']));
    foreach ($config['hazards'] as $code => $default) {
        $h = $stored['hazards'][$code] ?? [];
        $config['hazards'][$code] = [
            'enabled' => (bool) ($h['enabled'] ?? $default['enabled']),
            'min_level' => isset(email_alert_levels()[$h['min_level'] ?? '']) && ($h['min_level'] ?? '') !== 'normal' ? $h['min_level'] : 'watch',
            'groups' => array_values(array_map('intval', (array) ($h['groups'] ?? []))),
            'emails' => array_values(array_filter((array) ($h['emails'] ?? []), 'is_string')),
            'phones' => array_values(array_map('strval', array_filter((array) ($h['phones'] ?? []), 'is_scalar'))),
        ];
    }

    return $config;
}

function email_alert_parse_emails(string $text): array
{
    $emails = [];
    foreach (preg_split('/[\s,;]+/', strtolower($text)) ?: [] as $email) {
        if ($email === '') {
            continue;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Alamat email tidak valid: ' . $email);
        }
        $emails[$email] = true;
    }
    if (count($emails) > 50) {
        throw new InvalidArgumentException('Maksimal 50 alamat email tambahan per jenis EWS.');
    }

    return array_keys($emails);
}

function email_alert_config_from_post(array $post): array
{
    $config = email_alert_default_config();
    $groupIds = array_map('intval', array_column(email_alert_recipient_groups(), 'id'));
    $config['enabled'] = ($post['enabled'] ?? '') === '1';
    $config['email_enabled'] = ($post['email_enabled'] ?? '') === '1';
    $config['wa_enabled'] = ($post['wa_enabled'] ?? '') === '1';
    $country = wa_settings()['country_code'];
    foreach (array_keys($config['hazards']) as $code) {
        $h = is_array($post['hazards'][$code] ?? null) ? $post['hazards'][$code] : [];
        $min = (string) ($h['min_level'] ?? 'watch');
        if (!in_array($min, ['watch', 'alert', 'warning'], true)) {
            throw new InvalidArgumentException('Tingkat minimal tidak valid.');
        }
        $groups = array_values(array_intersect(array_map('intval', (array) ($h['groups'] ?? [])), $groupIds));
        $config['hazards'][$code] = [
            'enabled' => ($h['enabled'] ?? '') === '1',
            'min_level' => $min,
            'groups' => $groups,
            'emails' => email_alert_parse_emails((string) ($h['emails'] ?? '')),
            'phones' => wa_parse_targets((string) ($h['phones'] ?? ''), $country),
        ];
    }
    foreach (['notify_down', 'notify_normal', 'notify_offline', 'notify_online', 'digest_enabled', 'push_enabled', 'forecast_enabled'] as $flag) {
        $config[$flag] = ($post[$flag] ?? '') === '1';
    }
    $int = static function (string $key, int $min, int $max, string $label) use ($post): int {
        $value = filter_var($post[$key] ?? '', FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw new InvalidArgumentException($label . ' harus angka ' . $min . '–' . $max . '.');
        }

        return $value;
    };
    $config['offline_minutes'] = $int('offline_minutes', 10, 1440, 'Batas sensor tidak mengirim data (menit)');
    $config['confirm_readings'] = $int('confirm_readings', 1, 6, 'Jumlah pembacaan konfirmasi');
    $config['clear_delay_minutes'] = $int('clear_delay_minutes', 0, 1440, 'Tunda pemberitahuan turun/normal (menit)');
    $config['forecast_lead_hours'] = $int('forecast_lead_hours', 1, 24, 'Jangkauan peringatan dini (jam)');
    $forecastMin = (string) ($post['forecast_min_level'] ?? 'watch');
    if (!in_array($forecastMin, ['watch', 'alert', 'warning'], true)) {
        throw new InvalidArgumentException('Tingkat minimal peringatan dini tidak valid.');
    }
    $config['forecast_min_level'] = $forecastMin;
    $time = (string) ($post['digest_time'] ?? '');
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
        throw new InvalidArgumentException('Jam ringkasan harian tidak valid (format JJ:MM).');
    }
    $config['digest_time'] = $time;

    return $config;
}

function save_email_alert_config(array $config, int $actorId): void
{
    $before = email_alert_config();
    $db = db();
    $db->beginTransaction();
    try {
        settings_put('notify.config', json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $actorId);
        $changed = [];
        foreach ($config as $key => $value) {
            if ($before[$key] != $value) {
                $changed[] = $key;
            }
        }
        record_settings_event($actorId, 'notify_updated', ['changed' => $changed, 'enabled' => $config['enabled']]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

// ---------------------------------------------------------------- penerima

function email_alert_recipient_groups(): array
{
    return db()->query(
        "SELECT g.id, g.name, g.hazard_code, g.is_active,
                (SELECT COUNT(*) FROM recipient_members m WHERE m.group_id = g.id AND m.is_active = 1 AND m.email LIKE '%@%') AS emails,
                (SELECT COUNT(*) FROM recipient_members m WHERE m.group_id = g.id AND m.is_active = 1 AND m.phone <> '') AS phones
         FROM recipient_groups g ORDER BY g.name"
    )->fetchAll();
}

// Alamat email penerima untuk satu jenis EWS: anggota aktif kelompok terpilih + email tambahan.
function email_alert_recipients(array $hazardConfig): array
{
    $emails = [];
    $groups = array_values(array_filter(array_map('intval', $hazardConfig['groups'])));
    if ($groups !== []) {
        $statement = db()->prepare(
            'SELECT m.email FROM recipient_members m JOIN recipient_groups g ON g.id = m.group_id
             WHERE g.is_active = 1 AND m.is_active = 1 AND g.id IN (' . implode(',', array_fill(0, count($groups), '?')) . ')'
        );
        $statement->execute($groups);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $email = strtolower(trim((string) $email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[$email] = true;
            }
        }
    }
    foreach ($hazardConfig['emails'] as $email) {
        $emails[strtolower($email)] = true;
    }

    return array_keys($emails);
}

// ---------------------------------------------------------------- ambang & nilai

function email_alert_region_chain(int $regionId): array
{
    $chain = [];
    $statement = db()->prepare('SELECT parent_id FROM regions WHERE id = ?');
    while ($regionId > 0 && !in_array($regionId, $chain, true) && count($chain) < 10) {
        $chain[] = $regionId;
        $statement->execute([$regionId]);
        $regionId = (int) $statement->fetchColumn();
    }

    return $chain;
}

// Ambang yang disetujui dan berlaku untuk lokasi sensor: [severity => ['op','value','reset']].
// Ambang khusus lokasi didahulukan; selain itu ambang wilayah terdekat.
function email_alert_thresholds(string $parameterCode, int $locationId, int $regionId): array
{
    static $cache = [];
    $key = $parameterCode . ':' . $locationId . ':' . $regionId;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $chain = email_alert_region_chain($regionId);
    $marks = $chain === [] ? 'NULL' : implode(',', array_fill(0, count($chain), '?'));
    $statement = db()->prepare(
        "SELECT t.severity, t.operator, t.value, t.reset_value, t.location_id, t.region_id FROM thresholds t
         JOIN parameters p ON p.id = t.parameter_id
         WHERE p.code = ? AND t.approval_status = 'approved'
           AND (t.location_id = ? OR (t.location_id IS NULL AND (t.region_id IS NULL OR t.region_id IN ($marks))))
           AND t.valid_from <= UTC_DATE() AND (t.valid_until IS NULL OR t.valid_until >= UTC_DATE())"
    );
    $statement->execute(array_merge([$parameterCode, $locationId], $chain));
    $depth = array_flip($chain);
    $best = [];
    foreach ($statement->fetchAll() as $row) {
        $severity = (string) $row['severity'];
        if (!in_array($severity, ['watch', 'alert', 'warning'], true)) {
            continue;
        }
        // Prioritas: lokasi (0) lalu wilayah terdekat (1 + kedalaman), wilayah umum terakhir.
        $priority = $row['location_id'] !== null ? 0 : ($row['region_id'] === null ? 99 : 1 + ($depth[(int) $row['region_id']] ?? 50));
        if (!isset($best[$severity]) || $priority < $best[$severity]['priority']) {
            $best[$severity] = [
                'op' => (string) $row['operator'], 'value' => (float) $row['value'],
                'reset' => $row['reset_value'] === null ? null : (float) $row['reset_value'], 'priority' => $priority,
            ];
        }
    }
    $result = [];
    foreach (['watch', 'alert', 'warning'] as $severity) {
        if (isset($best[$severity])) {
            unset($best[$severity]['priority']);
            $result[$severity] = $best[$severity];
        }
    }

    return $cache[$key] = $result;
}

function email_alert_compare(float $value, string $op, float $limit): bool
{
    return match ($op) {
        '>' => $value > $limit,
        '<' => $value < $limit,
        '<=' => $value <= $limit,
        default => $value >= $limit,
    };
}

function email_alert_level_of(float $value, array $thresholds): string
{
    $level = 'normal';
    foreach (['watch', 'alert', 'warning'] as $severity) {
        if (isset($thresholds[$severity]) && email_alert_compare($value, $thresholds[$severity]['op'], $thresholds[$severity]['value'])) {
            $level = $severity;
        }
    }

    return $level;
}

// Masih bertahan di $level? Memakai batas reset (histeresis) bila diatur.
function email_alert_holds(string $level, float $value, array $thresholds): bool
{
    $t = $thresholds[$level] ?? null;
    if ($t === null) {
        return false;
    }
    if ($t['reset'] === null) {
        return email_alert_compare($value, $t['op'], $t['value']);
    }

    return in_array($t['op'], ['>', '>='], true) ? $value >= $t['reset'] : $value <= $t['reset'];
}

function email_alert_convert(float $value, string $from, string $to): float
{
    $factor = ['mm' => 0.001, 'cm' => 0.01, 'm' => 1.0];
    $from = strtolower(trim($from));
    $to = strtolower(trim($to));

    return isset($factor[$from], $factor[$to]) ? $value * $factor[$from] / $factor[$to] : $value;
}

// Nilai terbaru (paling baru dulu) dalam satuan ambang: [['value', 'at'], ...].
// EWS cuaca: rata-rata intensitas 60 menit yang berakhir di tiap pembacaan (= curah hujan 1 jam).
function email_alert_recent_values(array $sensor, string $hazard, int $since, int $count): array
{
    $window = $hazard === 'weather' ? 3600 : 0;
    $statement = db()->prepare(
        "SELECT value, source_ts FROM sensor_readings
         WHERE sensor_id = ? AND status IN ('accepted', 'late') AND value IS NOT NULL AND source_ts >= ?
         ORDER BY source_ts DESC LIMIT 2000"
    );
    $statement->execute([$sensor['id'], $since - $window]);
    $rows = $statement->fetchAll();
    $unit = (string) $sensor['unit'];
    $target = (string) $sensor['param_unit'];
    $values = [];
    foreach ($rows as $i => $row) {
        $at = (int) $row['source_ts'];
        if ($at < $since || count($values) >= $count) {
            break;
        }
        if ($window > 0) {
            $sum = 0.0;
            $n = 0;
            for ($j = $i; $j < count($rows) && (int) $rows[$j]['source_ts'] > $at - $window; $j++) {
                $sum += (float) $rows[$j]['value'];
                $n++;
            }
            $value = $n > 0 ? $sum / $n : 0.0;
        } else {
            $value = email_alert_convert((float) $row['value'], $unit, $target);
        }
        $values[] = ['value' => round($value, 2), 'at' => $at];
    }

    return $values;
}

// ---------------------------------------------------------------- keputusan (tanpa I/O)

// Menentukan state baru dan email yang perlu dikirim untuk satu sensor.
// $values: nilai terbaru dalam jendela "masih online" (paling baru dulu).
function email_alert_decide(?array $state, array $values, array $thresholds, array $config, string $minLevel, int $now): array
{
    $confirm = max(1, (int) $config['confirm_readings']);
    $fresh = $values !== [];
    $latest = $values[0] ?? null;
    $events = [];

    if ($state === null) {
        $levels = array_map(static fn(array $v): int => email_alert_rank(email_alert_level_of($v['value'], $thresholds)), array_slice($values, 0, $confirm));
        $level = $levels === [] ? 'normal' : email_alert_level_by_rank(min($levels));

        return ['state' => [
            'level' => $level, 'level_since' => $now, 'notified_level' => 'normal', 'last_alert_level' => 'normal',
            'last_alert_at' => null, 'is_offline' => !$fresh, 'latest_value' => $latest['value'] ?? null,
            'last_reading_at' => $latest['at'] ?? null,
        ], 'events' => [], 'baseline' => true];
    }

    $state['is_offline'] = (bool) $state['is_offline'];
    if (!$fresh) {
        if (!$state['is_offline']) {
            $state['is_offline'] = true;
            if ($config['notify_offline']) {
                $events[] = ['kind' => 'offline', 'level' => $state['level']];
            }
        }

        return ['state' => $state, 'events' => $events, 'baseline' => false];
    }
    if ($state['is_offline']) {
        $state['is_offline'] = false;
        if ($config['notify_online']) {
            $events[] = ['kind' => 'online', 'level' => $state['level']];
        }
    }
    $state['latest_value'] = $latest['value'];
    $state['last_reading_at'] = $latest['at'];

    if (count($values) >= $confirm) {
        $ranks = array_map(static fn(array $v): int => email_alert_rank(email_alert_level_of($v['value'], $thresholds)), array_slice($values, 0, $confirm));
        $current = email_alert_rank($state['level']);
        $new = $current;
        if (min($ranks) > $current) {
            $new = min($ranks);
        } elseif (max($ranks) < $current && !email_alert_holds($state['level'], $latest['value'], $thresholds)) {
            $new = max($ranks);
        }
        if ($new !== $current) {
            $state['level'] = email_alert_level_by_rank($new);
            $state['level_since'] = $now;
        }
    }

    // Bandingkan tingkat sekarang dengan yang terakhir diberitahukan ke penerima.
    // Naik: selalu segera dikirim. Turun/kembali normal: ditunda hingga clear_delay menit setelah
    // peringatan terakhir, agar nilai yang naik-turun di sekitar ambang tidak membanjiri email.
    $level = email_alert_rank($state['level']);
    $notified = email_alert_rank($state['notified_level']);
    $min = email_alert_rank($minLevel);
    if ($level > $notified && $level >= $min) {
        $events[] = ['kind' => 'up', 'level' => $state['level'], 'from' => $state['notified_level']];
        $state['notified_level'] = $state['level'];
        $state['last_alert_level'] = $state['level'];
        $state['last_alert_at'] = $now;
    } elseif ($level < $notified) {
        $delay = (int) $config['clear_delay_minutes'] * 60;
        $settled = $state['last_alert_at'] === null || $now - (int) $state['last_alert_at'] >= $delay;
        if ($settled) {
            $from = $state['notified_level'];
            if ($level >= $min) {
                if ($config['notify_down']) {
                    $events[] = ['kind' => 'down', 'level' => $state['level'], 'from' => $from];
                }
                $state['notified_level'] = $state['level'];
            } else {
                if ($config['notify_normal']) {
                    $events[] = ['kind' => 'normal', 'level' => $state['level'], 'from' => $from];
                }
                $state['notified_level'] = 'normal';
            }
        }
    }

    return ['state' => $state, 'events' => $events, 'baseline' => false];
}

// ---------------------------------------------------------------- proses

function email_alert_sensors(): array
{
    $params = array_column(email_alert_hazards(), 'param');

    return db()->query(
        "SELECT s.id, s.code, s.name, s.unit, s.status, s.expected_interval_minutes, s.location_id,
                p.code AS param_code, p.unit AS param_unit, l.code AS location_code, l.name AS location_name, l.region_id
         FROM sensors s
         JOIN parameters p ON p.id = s.parameter_id
         JOIN monitoring_locations l ON l.id = s.location_id
         WHERE p.code IN ('" . implode("','", $params) . "')
         ORDER BY s.id"
    )->fetchAll();
}

function email_alert_hazard_of(string $paramCode): ?string
{
    foreach (email_alert_hazards() as $code => $hazard) {
        if ($hazard['param'] === $paramCode) {
            return $code;
        }
    }

    return null;
}

// Ambang yang dipakai untuk sensor (dengan ambang bawaan EWS cuaca bila belum diatur).
function email_alert_sensor_thresholds(array $sensor, string $hazard): array
{
    $thresholds = email_alert_thresholds((string) $sensor['param_code'], (int) $sensor['location_id'], (int) $sensor['region_id']);
    if ($thresholds === [] && $hazard === 'weather') {
        return email_alert_weather_defaults();
    }

    return $thresholds;
}

function email_alert_run(?int $now = null): array
{
    $now ??= time();
    $config = email_alert_config();
    $summary = ['enabled' => $config['enabled'], 'sensors' => 0, 'changes' => 0, 'queued' => 0, 'sent' => 0, 'failed' => 0,
        'wa_queued' => 0, 'wa_sent' => 0, 'wa_failed' => 0, 'push_sent' => 0, 'push_failed' => 0];
    $usePush = $config['push_enabled'] && push_has_subscriptions();
    if (!$config['enabled'] && !$usePush) {
        return $summary;
    }
    $useMail = $config['enabled'] && $config['email_enabled'];
    $stateQuery = db()->prepare('SELECT * FROM email_alert_state WHERE sensor_id = ?');
    $save = db()->prepare(
        'INSERT INTO email_alert_state (sensor_id, level, level_since, notified_level, last_alert_level, last_alert_at, is_offline, latest_value, last_reading_at, updated_at)
         VALUES (:sensor_id, :level, :level_since, :notified_level, :last_alert_level, :last_alert_at, :is_offline, :latest_value, :last_reading_at, :updated_at)
         ON DUPLICATE KEY UPDATE level = VALUES(level), level_since = VALUES(level_since), notified_level = VALUES(notified_level),
             last_alert_level = VALUES(last_alert_level), last_alert_at = VALUES(last_alert_at), is_offline = VALUES(is_offline),
             latest_value = VALUES(latest_value), last_reading_at = VALUES(last_reading_at), updated_at = VALUES(updated_at)'
    );
    $since = $now - (int) $config['offline_minutes'] * 60;
    $useWa = $config['enabled'] && $config['wa_enabled'] && wa_configured();
    foreach (email_alert_sensors() as $sensor) {
        $hazard = email_alert_hazard_of((string) $sensor['param_code']);
        $hazardConfig = $config['hazards'][$hazard] ?? null;
        if ($hazard === null || !$hazardConfig['enabled'] || $sensor['status'] !== 'active') {
            continue;
        }
        $summary['sensors']++;
        $thresholds = email_alert_sensor_thresholds($sensor, $hazard);
        $stateQuery->execute([$sensor['id']]);
        $state = $stateQuery->fetch() ?: null;
        $values = email_alert_recent_values($sensor, $hazard, $since, max(1, (int) $config['confirm_readings']));
        $result = email_alert_decide($state, $values, $thresholds, $config, $hazardConfig['min_level'], $now);
        $s = $result['state'];
        $save->execute([
            'sensor_id' => $sensor['id'], 'level' => $s['level'], 'level_since' => $s['level_since'],
            'notified_level' => $s['notified_level'], 'last_alert_level' => $s['last_alert_level'],
            'last_alert_at' => $s['last_alert_at'], 'is_offline' => $s['is_offline'] ? 1 : 0,
            'latest_value' => $s['latest_value'], 'last_reading_at' => $s['last_reading_at'], 'updated_at' => $now,
        ]);
        if ($result['events'] === []) {
            continue;
        }
        $recipients = email_alert_recipients($hazardConfig);
        $waRecipients = $useWa ? wa_alert_recipients($hazardConfig) : [];
        foreach ($result['events'] as $event) {
            $summary['changes']++;
            $message = email_alert_message($event['kind'], [
                'sensor' => $sensor, 'hazard' => $hazard, 'level' => $event['level'], 'from' => $event['from'] ?? null,
                'value' => $s['latest_value'], 'at' => $s['last_reading_at'], 'thresholds' => $thresholds,
                'min_level' => $hazardConfig['min_level'], 'offline_minutes' => (int) $config['offline_minutes'],
            ]);
            $batch = $event['kind'] . ':' . $sensor['id'] . ':' . $now;
            if ($usePush && $event['kind'] === 'up') {
                $pushed = push_notify_station(email_alert_ews_type($hazard), (string) $sensor['location_code'], email_alert_push_message($sensor, $hazard, $event['level'], $s));
                $summary['push_sent'] += $pushed['sent'];
                $summary['push_failed'] += $pushed['failed'];
            }
            if ($useMail) {
                $summary['queued'] += email_alert_queue($batch, $event['kind'], $hazard, (int) $sensor['id'], $event['level'], $recipients, $message, $now);
            }
            if ($useWa) {
                $summary['wa_queued'] += wa_queue($batch, $event['kind'], $hazard, (int) $sensor['id'], $event['level'], $waRecipients, $message['wa'], $now);
            }
        }
    }
    [$digestMail, $digestWa] = $config['enabled'] ? email_alert_digest_if_due($config, $now, $useWa) : [0, 0];
    $summary['queued'] += $digestMail;
    $summary['wa_queued'] += $digestWa;
    if ($useMail) {
        $delivered = email_alert_deliver();
        $summary['sent'] = $delivered['sent'];
        $summary['failed'] = $delivered['failed'];
    }
    if ($useWa) {
        $delivered = wa_deliver();
        $summary['wa_sent'] = $delivered['sent'];
        $summary['wa_failed'] = $delivered['failed'];
    }
    settings_put('notify.last_run', json_encode(['at' => $now] + $summary), null);

    return $summary;
}

// Kode jenis notifikasi → jenis EWS di aplikasi (weather|river|tide|tornado).
function email_alert_ews_type(string $hazard): string
{
    return ['river_flood' => 'river', 'coastal_tide' => 'tide'][$hazard] ?? $hazard;
}

// Pesan push untuk kenaikan tingkat terukur.
function email_alert_push_message(array $sensor, string $hazard, string $level, array $state): array
{
    $info = email_alert_hazards()[$hazard];
    $label = email_alert_levels()[$level]['label'] ?? $level;
    $type = email_alert_ews_type($hazard);
    $at = $state['last_reading_at'] === null ? '' : ' (' . (new DateTimeImmutable('@' . (int) $state['last_reading_at']))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('H.i') . ')';

    return push_message(
        strtoupper($label) . ' — ' . $sensor['location_name'],
        $info['what'] . ' ' . email_alert_number($state['latest_value'] === null ? null : (float) $state['latest_value']) . ' ' . $info['unit'] . $at . '. ' . $info['label'] . ' masuk tingkat ' . $label . '.',
        '/?page=mobile#/s/' . rawurlencode($type) . '/' . rawurlencode((string) $sensor['location_code']),
        'ews-' . $type . '-' . $sensor['location_code'],
        $level
    );
}

// Dipanggil dari cron: kegagalan notifikasi tidak boleh menggagalkan sinkronisasi data.
function email_alert_run_safely(): array
{
    try {
        return email_alert_run();
    } catch (PDOException $error) {
        if (in_array((int) ($error->errorInfo[1] ?? 0), [1146], true)) {
            return ['skipped' => 'tabel notifikasi belum ada — jalankan php bin/migrate.php'];
        }
        error_log('Notifikasi email gagal: ' . $error->getMessage());

        return ['error' => $error->getMessage()];
    } catch (Throwable $error) {
        error_log('Notifikasi email gagal: ' . $error->getMessage());

        return ['error' => $error->getMessage()];
    }
}

// ---------------------------------------------------------------- ringkasan harian

// Mengembalikan [jumlah email diantre, jumlah WA diantre].
function email_alert_digest_if_due(array $config, int $now, bool $useWa = false): array
{
    if (!$config['digest_enabled']) {
        return [0, 0];
    }
    $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Jakarta'));
    if ($local->format('H:i') < $config['digest_time'] || settings_value('notify.digest_last') === $local->format('Y-m-d')) {
        return [0, 0];
    }
    settings_put('notify.digest_last', $local->format('Y-m-d'), null);
    $recipients = [];
    $waRecipients = [];
    foreach ($config['hazards'] as $hazardConfig) {
        if ($hazardConfig['enabled']) {
            $recipients = array_merge($recipients, email_alert_recipients($hazardConfig));
            if ($useWa) {
                $waRecipients += wa_alert_recipients($hazardConfig);
            }
        }
    }
    $recipients = $config['email_enabled'] ? array_values(array_unique($recipients)) : [];
    if ($recipients === [] && $waRecipients === []) {
        return [0, 0];
    }
    $message = email_alert_digest_message($config, $now);
    $batch = 'digest:' . $local->format('Y-m-d');

    return [
        $recipients === [] ? 0 : email_alert_queue($batch, 'digest', null, null, null, $recipients, $message, $now),
        $waRecipients === [] ? 0 : wa_queue($batch, 'digest', null, null, null, $waRecipients, $message['wa'], $now),
    ];
}

// Data ringkasan: per jenis EWS, tiap sensor dengan tingkat saat ini dan nilai tertinggi 24 jam.
function email_alert_digest_data(array $config, int $now): array
{
    $states = db()->query('SELECT * FROM email_alert_state')->fetchAll(PDO::FETCH_UNIQUE);
    $data = [];
    foreach (email_alert_sensors() as $sensor) {
        $hazard = email_alert_hazard_of((string) $sensor['param_code']);
        if ($hazard === null || !$config['hazards'][$hazard]['enabled'] || $sensor['status'] === 'inactive') {
            continue;
        }
        $thresholds = email_alert_sensor_thresholds($sensor, $hazard);
        $values = email_alert_recent_values($sensor, $hazard, $now - 86400, 1000);
        $max = $values === [] ? null : max(array_column($values, 'value'));
        $state = $states[$sensor['id']] ?? null;
        $data[$hazard][] = [
            'sensor' => $sensor,
            'status' => $sensor['status'] === 'maintenance' ? 'maintenance' : ($state !== null && (int) $state['is_offline'] === 1 ? 'offline' : 'online'),
            'level' => $values === [] ? null : email_alert_level_of($values[0]['value'], $thresholds),
            'value' => $values[0]['value'] ?? null,
            'max' => $max,
            'max_level' => $max === null ? null : email_alert_level_of($max, $thresholds),
        ];
    }

    return $data;
}

// ---------------------------------------------------------------- antrean & pengiriman

function email_alert_queue(string $batch, string $kind, ?string $hazard, ?int $sensorId, ?string $level, array $recipients, array $message, int $now): int
{
    $insert = db()->prepare(
        'INSERT IGNORE INTO email_outbox (batch_key, kind, hazard_code, sensor_id, level, address, subject, body_text, body_html, status, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $count = 0;
    foreach ($recipients as $address) {
        $insert->execute([$batch, $kind, $hazard, $sensorId, $level, $address, $message['subject'], $message['text'], $message['html'], 'pending', $now]);
        $count += $insert->rowCount();
    }
    if ($recipients === []) {
        // Tetap tercatat di riwayat agar terlihat bahwa ada perubahan tetapi belum ada penerima.
        $insert->execute([$batch, $kind, $hazard, $sensorId, $level, '-', $message['subject'], $message['text'], $message['html'], 'skipped', $now]);
    }

    return $count;
}

function email_alert_deliver(int $limit = 40): array
{
    $result = ['sent' => 0, 'failed' => 0];
    if (smtp_config() === null) {
        return $result;
    }
    $rows = db()->query("SELECT * FROM email_outbox WHERE status = 'pending' ORDER BY id LIMIT " . $limit)->fetchAll();
    $update = db()->prepare('UPDATE email_outbox SET status = ?, error = ?, attempts = attempts + 1, sent_at = ? WHERE id = ?');
    foreach ($rows as $row) {
        try {
            send_smtp_mail((string) $row['address'], (string) $row['subject'], (string) $row['body_text'], (string) $row['body_html']);
            $update->execute(['sent', '', time(), $row['id']]);
            $result['sent']++;
        } catch (Throwable $error) {
            $final = (int) $row['attempts'] + 1 >= EMAIL_ALERT_MAX_ATTEMPTS;
            $update->execute([$final ? 'failed' : 'pending', mb_substr($error->getMessage(), 0, 250), null, $row['id']]);
            $result['failed'] += $final ? 1 : 0;
        }
    }

    return $result;
}

function email_alert_history(int $limit = 30): array
{
    return db()->query(
        'SELECT o.id, o.kind, o.hazard_code, o.level, o.address, o.subject, o.status, o.attempts, o.error, o.created_at, o.sent_at
         FROM email_outbox o ORDER BY o.id DESC LIMIT ' . $limit
    )->fetchAll();
}

function email_alert_stats(int $since): array
{
    $statement = db()->prepare('SELECT status, COUNT(*) FROM email_outbox WHERE created_at >= ? GROUP BY status');
    $statement->execute([$since]);

    return $statement->fetchAll(PDO::FETCH_KEY_PAIR) + ['sent' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0];
}

// Status sensor saat ini (untuk halaman pengaturan).
function email_alert_current_states(): array
{
    return db()->query('SELECT * FROM email_alert_state')->fetchAll(PDO::FETCH_UNIQUE);
}

// ---------------------------------------------------------------- isi email

// Escape HTML tanpa bergantung pada auth.php (berkas ini juga dipakai dari cron).
function email_alert_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function email_alert_number(?float $value): string
{
    if ($value === null) {
        return '—';
    }

    return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
}

function email_alert_time(?int $ts): string
{
    if ($ts === null) {
        return '—';
    }
    $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $local = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Jakarta'));

    return $local->format('j') . ' ' . $months[(int) $local->format('n') - 1] . ' ' . $local->format('Y, H:i') . ' WIB';
}

// Penanda warna untuk pesan WhatsApp.
function email_alert_level_emoji(string $tone): string
{
    return ['normal' => '🟢', 'watch' => '🟡', 'alert' => '🟠', 'warning' => '🔴', 'offline' => '⚫', 'online' => '🔌'][$tone] ?? 'ℹ️';
}

function email_alert_op(string $op): string
{
    return ['>=' => '≥', '<=' => '≤'][$op] ?? $op;
}

function email_alert_threshold_text(array $thresholds, string $unit): string
{
    $parts = [];
    foreach (['watch', 'alert', 'warning'] as $severity) {
        if (isset($thresholds[$severity])) {
            $parts[] = email_alert_levels()[$severity]['label'] . ' ' . email_alert_op($thresholds[$severity]['op']) . ' ' . email_alert_number($thresholds[$severity]['value']) . ' ' . $unit;
        }
    }

    return $parts === [] ? 'Ambang belum diatur' : implode(' · ', $parts);
}

function email_alert_base_url(): ?string
{
    $base = env_value('APP_BASE_URL');

    return $base === null ? null : rtrim($base, '/');
}

// Subjek, teks biasa, dan HTML untuk satu perubahan pada satu sensor.
function email_alert_message(string $kind, array $c): array
{
    $hazard = email_alert_hazards()[$c['hazard']];
    $levels = email_alert_levels();
    $level = $levels[$c['level']] ?? $levels['normal'];
    $sensor = $c['sensor'];
    $place = (string) $sensor['location_name'];
    $valueText = email_alert_number($c['value']) . ' ' . $hazard['unit'];
    $threshold = $c['thresholds'][$c['level']] ?? null;
    [$subject, $title, $lead, $tone] = match ($kind) {
        'up' => [
            '[EWS] ' . strtoupper($level['label']) . ' — ' . $hazard['label'] . ' ' . $place,
            strtoupper($level['label']) . ': ' . $hazard['what'] . ' melewati ambang',
            $hazard['what'] . ' di ' . $place . ' mencapai ' . $valueText . ' dan masuk tingkat ' . $level['label']
                . ($c['from'] !== null && $c['from'] !== 'normal' ? ' (naik dari ' . $levels[$c['from']]['label'] . ')' : '') . '.',
            $c['level'],
        ],
        'down' => [
            '[EWS] Turun ke ' . $level['label'] . ' — ' . $hazard['label'] . ' ' . $place,
            'Tingkat turun ke ' . $level['label'],
            $hazard['what'] . ' di ' . $place . ' turun ke ' . $valueText . '; tingkat turun dari ' . $levels[$c['from']]['label'] . ' ke ' . $level['label'] . '. Tetap pantau.',
            $c['level'],
        ],
        'normal' => [
            '[EWS] Kembali ' . ($c['level'] === 'normal' ? 'normal' : 'di bawah batas') . ' — ' . $hazard['label'] . ' ' . $place,
            $c['level'] === 'normal' ? 'Kondisi kembali normal' : 'Di bawah batas notifikasi',
            $hazard['what'] . ' di ' . $place . ' turun ke ' . $valueText . ' (sekarang ' . $level['label'] . '). Peringatan sebelumnya ('
                . $levels[$c['from']]['label'] . ') sudah berakhir.',
            'normal',
        ],
        'offline' => [
            '[EWS] Sensor tidak mengirim data — ' . $hazard['label'] . ' ' . $place,
            'Sensor tidak mengirim data',
            'Sensor ' . $sensor['code'] . ' di ' . $place . ' tidak mengirim data selama lebih dari ' . $c['offline_minutes']
                . ' menit. Data terakhir: ' . email_alert_time($c['at']) . '. Periksa daya, jaringan, atau perangkat di lapangan.',
            'offline',
        ],
        'online' => [
            '[EWS] Sensor kembali mengirim data — ' . $hazard['label'] . ' ' . $place,
            'Sensor kembali mengirim data',
            'Sensor ' . $sensor['code'] . ' di ' . $place . ' kembali mengirim data. Nilai terbaru ' . $valueText . ' (' . $level['label'] . ').',
            'online',
        ],
        default => ['[EWS] Pemberitahuan', 'Pemberitahuan', '', 'normal'],
    };
    $details = [
        'Lokasi' => $place,
        'Jenis EWS' => $hazard['label'],
        'Tingkat saat ini' => $level['label'],
        $hazard['what'] => $valueText,
        'Ambang ' . $level['label'] => $threshold === null ? '—' : email_alert_op($threshold['op']) . ' ' . email_alert_number($threshold['value']) . ' ' . $hazard['unit'],
        'Semua ambang' => email_alert_threshold_text($c['thresholds'], $hazard['unit']),
        'Waktu pembacaan' => email_alert_time($c['at']),
        'Sensor' => $sensor['code'],
    ];
    if (in_array($kind, ['offline', 'online'], true)) {
        unset($details['Ambang ' . $level['label']]);
    }
    $base = email_alert_base_url();
    $link = $base === null ? null : $base . '/?page=' . $hazard['page'] . '&code=' . rawurlencode((string) $sensor['location_code']);
    $reason = 'Anda menerima email ini sebagai penerima notifikasi ' . $hazard['label'] . ' (batas notifikasi: ' . $levels[$c['min_level']]['label'] . ' ke atas).';

    $text = [$title, str_repeat('=', mb_strlen($title)), '', $lead, ''];
    foreach ($details as $label => $value) {
        $text[] = str_pad($label, 18) . ': ' . $value;
    }
    if ($link !== null) {
        $text[] = '';
        $text[] = 'Buka monitoring: ' . $link;
    }
    $text[] = '';
    $text[] = $reason;
    $text[] = 'Pesan otomatis Early Warning System — jangan dibalas.';

    $wa = [email_alert_level_emoji($tone) . ' *' . $title . '*', '*' . $hazard['label'] . ' — ' . $place . '*', '', $lead, ''];
    foreach ($details as $label => $value) {
        if (!in_array($label, ['Lokasi', 'Jenis EWS'], true) && $value !== '—') {
            $wa[] = '• ' . $label . ': ' . $value;
        }
    }
    if ($link !== null) {
        $wa[] = '';
        $wa[] = 'Monitoring: ' . $link;
    }
    $wa[] = '';
    $wa[] = '_Pesan otomatis Early Warning System_';

    return [
        'subject' => $subject,
        'text' => implode("\n", $text) . "\n",
        'html' => email_alert_html($tone, $title, $lead, $details, $link, $link === null ? null : 'Buka monitoring ' . $place, $reason),
        'wa' => implode("\n", $wa),
    ];
}

// Stasiun yang diprediksi mencapai Waspada atau lebih dalam 24 jam ke depan, untuk ringkasan harian.
// Hanya membaca cache prediksi (diperbarui cron bin/forecast-ews.php tiap jam) agar pengiriman ringkasan
// tidak menunggu perhitungan model; jenis EWS yang tidak ada di ringkasan dilewati.
const EMAIL_DIGEST_FORECAST_MAX_AGE = 3 * 3600;

function email_alert_digest_forecast(array $hazards, int $now): array
{
    $rows = [];
    try {
        push_require_access_modules();
        require_once __DIR__ . '/forecast_alerts.php';
        $admin = db()->query("SELECT id, name, email, role, status FROM users WHERE role = 'system_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetch();
        if ($admin === false) {
            return [];
        }
        foreach (forecast_meta() as $type => $meta) {
            $hazard = forecast_alert_hazard_key($type);
            if (!in_array($hazard, $hazards, true)) {
                continue;
            }
            foreach (ews_stations_for($admin, $type) as $station) {
                $cached = forecast_cached($type, (string) $station['code'], EMAIL_DIGEST_FORECAST_MAX_AGE);
                $level = (string) ($cached['summary']['level'] ?? 'normal');
                if ($cached === null || forecast_rank($level) < forecast_rank('watch')) {
                    continue;
                }
                $peak = (array) ($cached['summary']['peak'] ?? []);
                $first = (array) ($cached['summary']['first'] ?? []);
                // Satuan mengikuti bagian ringkasan lainnya (pasang surut: prediksi dalam m, ringkasan dalam cm).
                $scale = $meta['unit'] === 'm' && (email_alert_hazards()[$hazard]['unit'] ?? '') === 'cm' ? 100 : 1;
                $rows[] = [
                    'hazard' => $hazard,
                    'name' => (string) $station['name'],
                    'level' => $level,
                    'unit' => $scale === 100 ? 'cm' : (string) $meta['unit'],
                    'decimals' => $scale === 100 ? 1 : (int) $meta['decimals'],
                    'peak_v' => isset($peak['v']) ? (float) $peak['v'] * $scale : null,
                    'peak_t' => isset($peak['t']) ? (int) strtotime((string) $peak['t']) : null,
                    'first_t' => isset($first['watch']) ? (int) strtotime((string) $first['watch']) : null,
                ];
            }
        }
    } catch (Throwable $error) {
        error_log('[DIGEST FORECAST] ' . $error->getMessage());
        return [];
    }
    usort($rows, static fn(array $a, array $b): int => forecast_rank($b['level']) <=> forecast_rank($a['level']) ?: ($a['first_t'] ?? PHP_INT_MAX) <=> ($b['first_t'] ?? PHP_INT_MAX));

    return $rows;
}

function email_alert_digest_message(array $config, int $now): array
{
    $levels = email_alert_levels();
    $data = email_alert_digest_data($config, $now);
    $date = email_alert_time($now);
    $text = ['Ringkasan harian EWS — ' . $date, ''];
    $wa = [];
    $sections = '';
    $alerts = 0;
    $offline = 0;
    foreach (email_alert_hazards() as $code => $hazard) {
        if (!isset($data[$code])) {
            continue;
        }
        $text[] = strtoupper($hazard['label']);
        $wa[] = '';
        $wa[] = '*' . $hazard['label'] . '*';
        $rows = '';
        foreach ($data[$code] as $row) {
            $level = $row['level'] === null ? null : $levels[$row['level']];
            $maxLevel = $row['max_level'] === null ? null : $levels[$row['max_level']];
            $alerts += $row['max_level'] !== null && $row['max_level'] !== 'normal' ? 1 : 0;
            $offline += $row['status'] === 'offline' ? 1 : 0;
            $status = ['online' => 'Online', 'offline' => 'Tidak mengirim data', 'maintenance' => 'Pemeliharaan'][$row['status']];
            $amount = static fn(?float $v): string => $v === null ? '—' : email_alert_number($v) . ' ' . $hazard['unit'];
            $text[] = sprintf(
                '  - %s: sekarang %s (%s), tertinggi 24 jam %s (%s), %s',
                $row['sensor']['location_name'], $amount($row['value']), $level['label'] ?? '—',
                $amount($row['max']), $maxLevel['label'] ?? '—', $status
            );
            $wa[] = ($row['status'] === 'online' ? email_alert_level_emoji($row['level'] ?? 'normal') : ($row['status'] === 'maintenance' ? '🛠' : '⚫'))
                . ' ' . $row['sensor']['location_name'] . ': ' . $amount($row['value'])
                . ' · maks ' . $amount($row['max']) . ($maxLevel !== null && $row['max_level'] !== 'normal' ? ' (' . $maxLevel['label'] . ')' : '')
                . ($row['status'] === 'online' ? '' : ' · ' . $status);
            $badge = static fn(?array $l): string => $l === null ? '<span style="color:#8a979d">—</span>'
                : '<span style="display:inline-block;padding:2px 8px;border-radius:999px;background:' . $l['soft'] . ';color:' . $l['color'] . ';font-weight:700;font-size:12px">' . email_alert_e($l['label']) . '</span>';
            $rows .= '<tr>'
                . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:13px;color:#17352d">' . email_alert_e((string) $row['sensor']['location_name']) . '</td>'
                . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:13px;white-space:nowrap">' . email_alert_e($amount($row['value'])) . '<br>' . $badge($level) . '</td>'
                . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:13px;white-space:nowrap">' . email_alert_e($amount($row['max'])) . '<br>' . $badge($maxLevel) . '</td>'
                . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:12px;color:' . ($row['status'] === 'online' ? '#1f9d72' : '#c0392b') . '">' . email_alert_e($status) . '</td>'
                . '</tr>';
        }
        $text[] = '';
        $sections .= '<h3 style="margin:22px 0 8px;font-size:14px;color:#17352d">' . email_alert_e($hazard['label']) . '</h3>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;border:1px solid #e3ebe8;border-radius:8px">'
            . '<tr style="background:#f5f8f7"><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Lokasi</th><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Sekarang</th><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Tertinggi 24 jam</th><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Sensor</th></tr>'
            . $rows . '</table>';
    }
    // Prediksi hari ini: stasiun yang diperkirakan mencapai Waspada atau lebih dalam 24 jam ke depan.
    $forecast = email_alert_digest_forecast(array_keys($data), $now);
    $hazardLabels = array_map(static fn(array $h): string => $h['label'], email_alert_hazards());
    $fcText = [];
    $fcWa = [];
    $fcRows = '';
    foreach ($forecast as $row) {
        $level = $levels[$row['level']] ?? $levels['watch'];
        $peak = $row['peak_v'] === null ? '—' : email_alert_number(round($row['peak_v'], $row['decimals'])) . ' ' . $row['unit'];
        $peakAt = $row['peak_t'] === null ? '' : forecast_alert_clock($row['peak_t'], $now);
        $firstAt = $row['first_t'] === null ? '' : forecast_alert_clock($row['first_t'], $now);
        $fcText[] = sprintf('  - %s (%s): %s, puncak %s%s%s', $row['name'], $hazardLabels[$row['hazard']] ?? $row['hazard'], $level['label'], $peak, $peakAt === '' ? '' : ' ' . $peakAt, $firstAt === '' ? '' : ', Waspada mulai ' . $firstAt);
        $fcWa[] = email_alert_level_emoji($row['level']) . ' ' . $row['name'] . ': ' . $level['label'] . ' · puncak ' . $peak . ($peakAt === '' ? '' : ' ' . $peakAt) . ($firstAt === '' ? '' : ' · mulai ' . $firstAt);
        $fcRows .= '<tr>'
            . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:13px;color:#17352d">' . email_alert_e($row['name']) . '<br><span style="font-size:11px;color:#6b7b80">' . email_alert_e($hazardLabels[$row['hazard']] ?? '') . '</span></td>'
            . '<td style="padding:9px 10px;border-top:1px solid #edf1ef"><span style="display:inline-block;padding:2px 8px;border-radius:999px;background:' . $level['soft'] . ';color:' . $level['color'] . ';font-weight:700;font-size:12px">' . email_alert_e($level['label']) . '</span></td>'
            . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:13px;white-space:nowrap">' . email_alert_e($peak) . '<br><span style="font-size:11px;color:#6b7b80">' . email_alert_e($peakAt) . '</span></td>'
            . '<td style="padding:9px 10px;border-top:1px solid #edf1ef;font-size:12px;color:#17352d">' . email_alert_e($firstAt === '' ? '—' : $firstAt) . '</td>'
            . '</tr>';
    }
    $fcLead = $forecast === [] ? 'Tidak ada stasiun yang diprediksi mencapai Waspada dalam 24 jam ke depan.' : count($forecast) . ' stasiun diprediksi mencapai Waspada atau lebih dalam 24 jam ke depan.';
    array_push($text, 'PREDIKSI 24 JAM KE DEPAN', '  ' . $fcLead, ...array_merge($fcText, ['']));
    $sections = '<h3 style="margin:22px 0 8px;font-size:14px;color:#17352d">Prediksi 24 jam ke depan</h3>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#4c5f63">' . email_alert_e($fcLead) . '</p>'
        . ($fcRows === '' ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;border:1px solid #e3ebe8;border-radius:8px">'
            . '<tr style="background:#f5f8f7"><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Stasiun</th><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Prediksi</th><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Puncak</th><th align="left" style="padding:8px 10px;font-size:11px;color:#6b7b80">Waspada mulai</th></tr>'
            . $fcRows . '</table><p style="margin:6px 0 0;font-size:11px;color:#8a979d">Prediksi bersifat perkiraan model; tetap pantau data terukur.</p>')
        . $sections;
    $fcWaBlock = "\n\n🔮 *Prediksi 24 jam ke depan*\n" . ($fcWa === [] ? $fcLead : implode("\n", $fcWa));

    $lead = $alerts === 0 ? 'Tidak ada lokasi yang melewati ambang dalam 24 jam terakhir.' : $alerts . ' lokasi sempat melewati ambang dalam 24 jam terakhir.';
    if ($offline > 0) {
        $lead .= ' ' . $offline . ' sensor sedang tidak mengirim data.';
    }
    array_splice($text, 1, 0, [$lead]);
    $base = email_alert_base_url();
    $html = email_alert_html($alerts > 0 ? 'watch' : 'normal', 'Ringkasan harian EWS', $lead, [], $base === null ? null : $base . '/?page=dashboard', 'Buka dashboard', 'Ringkasan dikirim setiap hari pukul ' . $config['digest_time'] . ' WIB kepada penerima notifikasi EWS.', $sections);

    $waText = '📋 *Ringkasan harian EWS*' . "\n" . $date . "\n\n" . $lead . "\n" . implode("\n", $wa) . $fcWaBlock
        . ($base === null ? '' : "\n\nDashboard: " . $base . '/?page=dashboard') . "\n\n_Pesan otomatis Early Warning System_";

    return ['subject' => '[EWS] Ringkasan harian — ' . $date, 'text' => implode("\n", $text) . "\nPesan otomatis Early Warning System.\n", 'html' => $html, 'wa' => $waText];
}

// Kerangka HTML email (gaya inline agar tampil rapi di Gmail/Outlook).
function email_alert_html(string $tone, string $title, string $lead, array $details, ?string $link, ?string $linkText, string $reason, string $extra = ''): string
{
    $levels = email_alert_levels();
    $palette = $levels[$tone] ?? match ($tone) {
        'offline' => ['color' => '#5b6770', 'soft' => '#eef1f3', 'label' => 'Sensor'],
        'online' => ['color' => '#1f9d72', 'soft' => '#e8f7f1', 'label' => 'Sensor'],
        default => $levels['normal'],
    };
    $rows = '';
    foreach ($details as $label => $value) {
        $rows .= '<tr><td style="padding:9px 0;border-top:1px solid #edf1ef;width:42%;font-size:13px;color:#6b7b80;vertical-align:top">' . email_alert_e((string) $label) . '</td>'
            . '<td style="padding:9px 0;border-top:1px solid #edf1ef;font-size:13px;color:#17352d;font-weight:600">' . email_alert_e((string) $value) . '</td></tr>';
    }
    $button = $link === null ? '' : '<p style="margin:24px 0 4px"><a href="' . email_alert_e($link) . '" style="display:inline-block;padding:11px 18px;border-radius:7px;background:#17806b;color:#ffffff;text-decoration:none;font-weight:700;font-size:14px">' . email_alert_e((string) $linkText) . ' →</a></p>';

    return '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . email_alert_e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f1f5f3;font-family:Segoe UI,Helvetica,Arial,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f3;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e3ebe8">'
        . '<tr><td style="background:#0c1b2a;padding:16px 24px;color:#9fe3cf;font-size:12px;font-weight:700;letter-spacing:.12em">EARLY WARNING SYSTEM</td></tr>'
        . '<tr><td style="background:' . $palette['soft'] . ';border-left:6px solid ' . $palette['color'] . ';padding:20px 24px">'
        . '<div style="font-size:20px;line-height:1.3;font-weight:800;color:' . $palette['color'] . '">' . email_alert_e($title) . '</div>'
        . '<div style="margin-top:8px;font-size:14px;line-height:1.6;color:#17352d">' . email_alert_e($lead) . '</div></td></tr>'
        . '<tr><td style="padding:8px 24px 24px">'
        . ($rows === '' ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:8px">' . $rows . '</table>')
        . $extra . $button . '</td></tr>'
        . '<tr><td style="padding:16px 24px;background:#f7faf9;border-top:1px solid #e3ebe8;font-size:11px;line-height:1.6;color:#8a979d">' . email_alert_e($reason) . '<br>Pesan otomatis — jangan dibalas.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

// Contoh email untuk pratinjau/uji kirim, memakai sensor pertama dari jenis EWS terpilih.
function email_alert_sample(string $kind, string $hazard, array $config): array
{
    if ($kind === 'digest') {
        return email_alert_digest_message($config, time());
    }
    $sensor = null;
    foreach (email_alert_sensors() as $candidate) {
        if (email_alert_hazard_of((string) $candidate['param_code']) === $hazard) {
            $sensor = $candidate;
            break;
        }
    }
    if ($sensor === null) {
        throw new InvalidArgumentException('Belum ada sensor untuk ' . email_alert_hazards()[$hazard]['label'] . '.');
    }
    $thresholds = email_alert_sensor_thresholds($sensor, $hazard);
    $level = isset($thresholds['alert']) ? 'alert' : (array_key_first($thresholds) ?? 'watch');
    $value = $kind === 'up' ? ($thresholds[$level]['value'] ?? 0) * 1.05 : ($kind === 'normal' ? ($thresholds['watch']['value'] ?? 10) * 0.5 : ($thresholds[$level]['value'] ?? 0) * 0.9);
    $message = email_alert_message($kind, [
        'sensor' => $sensor, 'hazard' => $hazard, 'level' => $kind === 'normal' ? 'normal' : ($kind === 'down' ? 'watch' : $level),
        'from' => $kind === 'up' ? 'normal' : $level, 'value' => round($value, 2), 'at' => time(), 'thresholds' => $thresholds,
        'min_level' => $config['hazards'][$hazard]['min_level'], 'offline_minutes' => (int) $config['offline_minutes'],
    ]);
    $message['subject'] = '[CONTOH] ' . $message['subject'];

    return $message;
}

<?php

declare(strict_types=1);

// Aplikasi mobile (PWA) monitoring EWS. Sumbernya ada di folder mobile/ (di luar public/),
// jadi kerangka, aset, manifest, dan service worker disajikan lewat router ini.
// Data diambil dari feed yang sudah ada (api-*-feed) ditambah katalog stasiun di mobile-api.

function mobile_dir(): string
{
    return dirname(__DIR__) . '/mobile';
}

// Berkas yang boleh disajikan dari mobile/ beserta tipe kontennya.
function mobile_files(): array
{
    return [
        'app.js' => 'text/javascript; charset=utf-8',
        'app.css' => 'text/css; charset=utf-8',
        'manifest.webmanifest' => 'application/manifest+json; charset=utf-8',
        'icons/icon.svg' => 'image/svg+xml',
        'icons/icon-192.png' => 'image/png',
        'icons/icon-512.png' => 'image/png',
        'icons/maskable-512.png' => 'image/png',
        'icons/apple-touch-icon.png' => 'image/png',
        'vendor/jsQR.js' => 'text/javascript; charset=utf-8',
    ];
}

// Versi build: berubah bila salah satu berkas mobile berubah (dipakai untuk cache-busting & cache SW).
function mobile_build_version(): string
{
    $parts = [];
    foreach (array_merge(array_keys(mobile_files()), ['index.html', 'sw.js']) as $file) {
        if (str_starts_with($file, 'vendor/')) {
            continue; // pustaka pihak ketiga jarang berubah; versinya mengikuti nama berkas
        }
        $path = mobile_dir() . '/' . $file;
        $parts[] = $file . ':' . (is_file($path) ? filemtime($path) . ':' . filesize($path) : '0');
    }

    return substr(hash('sha256', implode('|', $parts)), 0, 12);
}

function mobile_asset_url(string $file): string
{
    return '/?page=mobile-asset&f=' . rawurlencode($file) . '&v=' . mobile_build_version();
}

// Kerangka aplikasi. Tidak memuat data pengguna sehingga aman disimpan service worker untuk mode luring.
function render_mobile_shell(): never
{
    $html = (string) file_get_contents(mobile_dir() . '/index.html');
    $html = (string) preg_replace_callback(
        '/\{\{asset:([A-Za-z0-9._\/-]+)\}\}/',
        static fn(array $m): string => isset(mobile_files()[$m[1]]) ? e(mobile_asset_url($m[1])) : '',
        $html
    );
    $html = str_replace('{{version}}', e(mobile_build_version()), $html);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}

function serve_mobile_asset(): never
{
    $file = $_GET['f'] ?? '';
    $types = mobile_files();
    if (!is_string($file) || !isset($types[$file]) || !is_file(mobile_dir() . '/' . $file)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Not found');
    }
    header('Content-Type: ' . $types[$file]);
    // URL berversi boleh disimpan lama; manifest tanpa versi tetap dicek ulang.
    header('Cache-Control: ' . (isset($_GET['v']) ? 'public, max-age=31536000, immutable' : 'no-cache'));
    readfile(mobile_dir() . '/' . $file);
    exit;
}

// Service worker disajikan dari path "/" sehingga cakupannya boleh "/?page=mobile".
function serve_mobile_service_worker(): never
{
    $script = (string) file_get_contents(mobile_dir() . '/sw.js');
    $assets = [];
    foreach (['app.js', 'app.css', 'icons/icon-192.png', 'icons/icon.svg'] as $file) {
        $assets[] = mobile_asset_url($file);
    }
    $script = str_replace(
        ['__BUILD__', '__ASSETS__'],
        [mobile_build_version(), json_encode($assets, JSON_UNESCAPED_SLASHES)],
        $script
    );
    header('Content-Type: text/javascript; charset=utf-8');
    header('Cache-Control: no-cache');
    echo $script;
    exit;
}

function mobile_json(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Hanya pengguna yang boleh melihat dashboard/monitor yang dapat memakai aplikasi mobile.
function mobile_user_allowed(array $user): bool
{
    return $user['status'] === 'active'
        && ($user['role'] === 'system_admin' || user_has_permission($user, 'dashboard'));
}

// Ambang untuk status di aplikasi, dalam satuan yang sama dengan nilai feed tiap EWS.
function mobile_station_thresholds(string $type, array $station): array
{
    if ($type === 'weather') {
        $thresholds = email_alert_thresholds('rain_1h', (int) $station['id'], (int) $station['region_id']);
        $thresholds = $thresholds === [] ? email_alert_weather_defaults() : $thresholds;
    } else {
        $thresholds = $station['thresholds'] ?? [];
    }
    $out = [];
    foreach (['watch', 'alert', 'warning'] as $severity) {
        if (isset($thresholds[$severity]['value'])) {
            $out[$severity] = ['op' => (string) ($thresholds[$severity]['op'] ?? '>='), 'value' => (float) $thresholds[$severity]['value']];
        }
    }

    return $out;
}

// Katalog EWS & stasiun yang boleh dilihat pengguna (mengikuti penugasan EWS dan titik EWS).
function mobile_catalog(array $user): array
{
    $meta = [
        'weather' => ['short' => 'Cuaca', 'metric' => 'rain_mm_h', 'metric_label' => 'Intensitas hujan', 'unit' => 'mm/jam'],
        'river' => ['short' => 'Sungai', 'metric' => 'water_level_cm', 'metric_label' => 'Tinggi muka air', 'unit' => 'cm'],
        'tide' => ['short' => 'Pasang surut', 'metric' => 'tide_level_m', 'metric_label' => 'Tinggi pasang', 'unit' => 'm'],
        'tornado' => ['short' => 'Tornado', 'metric' => 'wind_kmh', 'metric_label' => 'Kecepatan angin', 'unit' => 'km/jam'],
    ];
    // Kode sensor per lokasi: untuk mencocokkan hasil scan QR label sensor (dicetak dari web).
    $sensorCodes = [];
    foreach (list_sensors($user) as $sensor) {
        $sensorCodes[(int) $sensor['location_id']][] = (string) $sensor['code'];
    }
    $types = [];
    foreach (ews_types() as $code => $type) {
        if (!user_can_view_ews($user, $code)) {
            continue;
        }
        $stations = [];
        foreach (ews_stations_for($user, $code) as $station) {
            $stations[] = [
                'code' => (string) $station['code'],
                'name' => (string) $station['name'],
                'region' => (string) ($station['region_label'] ?? $station['region_name'] ?? ''),
                'lat' => is_numeric($station['latitude'] ?? null) ? (float) $station['latitude'] : null,
                'lng' => is_numeric($station['longitude'] ?? null) ? (float) $station['longitude'] : null,
                'thresholds' => mobile_station_thresholds($code, $station),
                'sensors' => $sensorCodes[(int) $station['id']] ?? [],
                'web_url' => '/?page=' . $type['page'] . '&code=' . rawurlencode((string) $station['code']),
            ];
        }
        $types[] = [
            'code' => $code,
            'label' => $type['label'],
            'feed' => '/?page=api-' . $code . '-feed',
        ] + $meta[$code] + ['stations' => $stations];
    }

    return $types;
}

function handle_mobile_push_api(array $user, string $action): never
{
    try {
        if ($action === 'push-key') {
            $endpoint = is_string($_GET['endpoint'] ?? null) ? $_GET['endpoint'] : '';
            mobile_json(200, [
                'public_key' => push_vapid()['public'],
                'subscribed' => $endpoint !== '' && push_is_subscribed((int) $user['id'], $endpoint),
                'enabled' => email_alert_config()['push_enabled'],
            ]);
        }
        // Perubahan hanya lewat POST JSON dengan header khusus: formulir lintas situs tidak dapat mengirimnya
        // (cookie sesi juga SameSite=Lax).
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EWS_APP'] ?? '') !== '1') {
            mobile_json(405, ['error' => 'method_not_allowed']);
        }
        $data = json_decode((string) file_get_contents('php://input'), true);
        $data = is_array($data) ? $data : [];
        if ($action === 'push-subscribe') {
            push_subscribe((int) $user['id'], $data, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            mobile_json(200, ['ok' => true]);
        }
        if ($action === 'push-unsubscribe') {
            push_unsubscribe((int) $user['id'], (string) ($data['endpoint'] ?? ''));
            mobile_json(200, ['ok' => true]);
        }
        if ($action === 'push-test') {
            $result = push_send_to_user((int) $user['id'], push_message(
                'Pemberitahuan EWS aktif',
                'Peringatan kenaikan level dan prediksi akan masuk ke perangkat ini walau aplikasi tertutup.',
                '/?page=mobile#/account',
                'ews-test'
            ));
            mobile_json($result['sent'] > 0 ? 200 : 502, $result);
        }
    } catch (InvalidArgumentException $error) {
        mobile_json(422, ['error' => $error->getMessage()]);
    } catch (PDOException $error) {
        error_log('[PUSH] ' . $error->getMessage());
        mobile_json(503, ['error' => 'push_unavailable']);
    }
    mobile_json(404, ['error' => 'not_found']);
}

// Data JSON dari POST aplikasi; perubahan hanya diterima dengan header X-EWS-App (lihat handle_mobile_push_api).
function mobile_require_app_post(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EWS_APP'] ?? '') !== '1') {
        mobile_json(405, ['error' => 'method_not_allowed']);
    }
    $data = json_decode((string) file_get_contents('php://input'), true);

    return is_array($data) ? $data : [];
}

function handle_mobile_field_api(array $user, string $action): never
{
    $str = static fn(array $source, string $key): string => is_string($source[$key] ?? null) ? trim($source[$key]) : '';
    try {
        if ($action === 'reports') {
            $type = $str($_GET, 'type');
            $code = $str($_GET, 'code');
            $status = $str($_GET, 'status');
            $rows = field_report_list($user, array_filter([
                'type' => $type === '' ? null : $type,
                'code' => $code === '' ? null : $code,
                'status' => $status === '' ? null : $status,
            ]), max(1, min(100, (int) ($_GET['limit'] ?? 30))));
            mobile_json(200, [
                'items' => array_map(static fn(array $row): array => field_report_json($row, $user), $rows),
                'counts' => field_report_counts($user),
                'can_handle' => user_has_permission($user, 'handle_alerts'),
            ]);
        }
        if ($action === 'report') {
            $row = field_report_find($user, (int) ($_GET['id'] ?? 0));
            $row === null ? mobile_json(404, ['error' => 'not_found']) : mobile_json(200, ['item' => field_report_json($row, $user), 'can_handle' => user_has_permission($user, 'handle_alerts')]);
        }
        if ($action === 'report-photo') {
            field_report_serve_photo($user, (int) ($_GET['id'] ?? 0));
        }
        if ($action === 'report-create') {
            // multipart/form-data (foto); tetap wajib header khusus aplikasi.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EWS_APP'] ?? '') !== '1') {
                mobile_json(405, ['error' => 'method_not_allowed']);
            }
            if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                mobile_json(413, ['error' => 'Ukuran kiriman terlalu besar. Perkecil foto lalu coba lagi.']);
            }
            $type = $str($_POST, 'type');
            $station = forecast_station_for($user, $type, $str($_POST, 'code'));
            if ($station === null) {
                mobile_json(404, ['error' => 'Stasiun tidak ditemukan atau bukan bagian dari akses Anda.']);
            }
            $row = field_report_create($user, $type, $station, $_POST, is_array($_FILES['photo'] ?? null) ? $_FILES['photo'] : null);
            mobile_json(201, ['item' => field_report_json($row, $user)]);
        }
        if ($action === 'report-status') {
            $data = mobile_require_app_post();
            $row = field_report_update_status($user, (int) ($data['id'] ?? 0), (string) ($data['status'] ?? ''), (string) ($data['note'] ?? ''));
            mobile_json(200, ['item' => field_report_json($row, $user)]);
        }
        if (in_array($action, ['sop', 'sop-check', 'sop-close'], true)) {
            $data = $action === 'sop' ? $_GET : mobile_require_app_post();
            $type = is_string($data['type'] ?? null) ? $data['type'] : '';
            $level = is_string($data['level'] ?? null) ? $data['level'] : '';
            $station = forecast_station_for($user, $type, is_string($data['code'] ?? null) ? $data['code'] : '');
            if ($station === null || !isset(sop_levels()[$level])) {
                mobile_json(404, ['error' => 'not_found']);
            }
            $state = match ($action) {
                'sop' => sop_state($type, $station, $level),
                'sop-check' => sop_check($user, $type, $station, $level, (string) ($data['mode'] ?? 'measured'), (int) ($data['step_id'] ?? 0), (bool) ($data['done'] ?? false), (string) ($data['note'] ?? '')),
                'sop-close' => sop_close($user, $type, $station, $level),
            };
            mobile_json(200, $state);
        }
    } catch (InvalidArgumentException $error) {
        mobile_json(422, ['error' => $error->getMessage()]);
    } catch (PDOException $error) {
        error_log('[MOBILE FIELD] ' . $error->getMessage());
        mobile_json(503, ['error' => 'Fitur belum siap di server (jalankan migrasi database).']);
    }
    mobile_json(404, ['error' => 'not_found']);
}

// Kejadian aktif (alert_events, app/auth.php) untuk aplikasi: daftar, detail + riwayat, dan tindakan
// yang sama dengan halaman Kejadian aktif di web. Akun titik (petugas lapangan) hanya melihat kejadian
// yang ditugaskan kepadanya dan hanya dapat menambah catatan (aturan di handle_alert_event).
function mobile_incident_can_manage(array $user): bool
{
    return in_array($user['role'], ['system_admin', 'operator'], true) && !user_is_point_restricted($user);
}

function mobile_incident_json(array $event, bool $withTimeline = false): array
{
    $hazards = alert_hazards();
    $at = static fn($ts): ?string => $ts === null || $ts === '' ? null : date(DATE_ATOM, (int) $ts);
    $item = [
        'id' => (int) $event['id'],
        'hazard' => (string) $event['hazard_type'],
        'hazard_label' => $hazards[$event['hazard_type']] ?? (string) $event['hazard_type'],
        'severity' => (string) $event['severity'],
        'location' => (string) $event['location_name'],
        'region' => (string) ($event['region_name'] ?? ''),
        'trigger' => trim((string) $event['trigger_indicator']),
        'value' => trim((string) $event['trigger_value']),
        'threshold' => trim((string) ($event['threshold_value'] ?? '')),
        'source' => trim((string) ($event['source_label'] ?? '')),
        'status' => (string) $event['handling_status'],
        'started_at' => $at($event['started_at']),
        'acknowledged_at' => $at($event['acknowledged_at'] ?? null),
        'acknowledged_by' => $event['acknowledger_name'] ?? null,
        'assignee_id' => $event['assigned_to'] === null ? null : (int) $event['assigned_to'],
        'assignee' => $event['assignee_name'] ?? null,
        'closed_at' => $at($event['closed_at'] ?? null),
        'close_reason' => $event['close_reason'] ?? null,
    ];
    if ($withTimeline) {
        $item['timeline'] = array_map(static fn(array $log): array => [
            'action' => (string) $log['action'],
            'label' => alert_action_label((string) $log['action']),
            'details' => (string) ($log['details'] ?? ''),
            'actor' => $log['actor_name'] ?? 'Sistem',
            'at' => $at($log['created_at']),
        ], alert_event_timeline((int) $event['id']));
    }

    return $item;
}

// Kejadian yang boleh dilihat pengguna ini di aplikasi (null bila tidak).
function mobile_incident_find(array $user, int $id): ?array
{
    $event = $id > 0 ? alert_event_by_id($id) : null;
    if ($event === null || !user_has_region_access($user, (int) $event['region_id'])) {
        return null;
    }
    if (!mobile_incident_can_manage($user) && (int) $event['assigned_to'] !== (int) $user['id']) {
        return null;
    }

    return $event;
}

function handle_mobile_incident_api(array $user, string $action): never
{
    $manage = mobile_incident_can_manage($user);
    try {
        if ($action === 'incidents') {
            $events = list_alert_events($user, [], true);
            if (!$manage) {
                $events = array_values(array_filter($events, static fn(array $e): bool => (int) $e['assigned_to'] === (int) $user['id']));
            }
            mobile_json(200, ['items' => array_map(static fn(array $e): array => mobile_incident_json($e), $events), 'can_manage' => $manage]);
        }
        if ($action === 'incident') {
            $event = mobile_incident_find($user, (int) ($_GET['id'] ?? 0));
            if ($event === null) {
                mobile_json(404, ['error' => 'not_found']);
            }
            $assignees = $manage ? array_map(static fn(array $u): array => ['id' => (int) $u['id'], 'name' => (string) $u['name'], 'role' => role_labels()[$u['role']] ?? (string) $u['role']], alert_event_assignees((int) $event['region_id'])) : [];
            mobile_json(200, ['item' => mobile_incident_json($event, true), 'can_manage' => $manage, 'assignees' => $assignees]);
        }
        if ($action === 'incident-action') {
            $data = mobile_require_app_post();
            $id = (int) ($data['id'] ?? 0);
            if (mobile_incident_find($user, $id) === null) {
                mobile_json(404, ['error' => 'Kejadian tidak ditemukan atau di luar cakupan akses.']);
            }
            $kind = (string) ($data['action'] ?? '');
            $note = trim((string) ($data['note'] ?? ''));
            $reason = trim((string) ($data['reason'] ?? ''));
            foreach (['note' => $note, 'reason' => $reason] as $label => $text) {
                if (mb_strlen($text) > 1000) {
                    throw new InvalidArgumentException(($label === 'note' ? 'Catatan' : 'Alasan') . ' maksimal 1000 karakter.');
                }
            }
            handle_alert_event($id, (int) $user['id'], $kind, [
                'assignee_id' => (int) ($data['assignee_id'] ?? 0),
                'reason' => $reason,
                'note' => $note,
            ]);
            mobile_json(200, ['item' => mobile_incident_json((array) alert_event_by_id($id), true)]);
        }
    } catch (InvalidArgumentException $error) {
        mobile_json(422, ['error' => $error->getMessage()]);
    } catch (PDOException $error) {
        error_log('[MOBILE INCIDENT] ' . $error->getMessage());
        mobile_json(503, ['error' => 'incident_unavailable']);
    }
    mobile_json(404, ['error' => 'not_found']);
}

function handle_mobile_api(?array $user): never
{
    if ($user === null) {
        mobile_json(401, ['error' => 'unauthorized', 'login_url' => '/?page=mobile-login']);
    }
    if (!mobile_user_allowed($user)) {
        mobile_json(403, ['error' => 'forbidden']);
    }
    $action = $_GET['action'] ?? 'catalog';
    // Prediksi 24 jam (app/forecast.php): satu stasiun, atau ringkasan semua stasiun pengguna.
    if ($action === 'forecast') {
        $type = is_string($_GET['type'] ?? null) ? $_GET['type'] : '';
        $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
        $station = forecast_station_for($user, $type, $code);
        if ($station === null) {
            mobile_json(404, ['error' => 'not_found']);
        }
        set_time_limit(90);
        try {
            mobile_json(200, forecast_get($type, $station, mobile_station_thresholds($type, $station)));
        } catch (Throwable $error) {
            error_log('[FORECAST] ' . $type . ' ' . $code . ': ' . $error->getMessage());
            mobile_json(502, ['error' => 'forecast_unavailable']);
        }
    }
    if ($action === 'forecast-summary') {
        set_time_limit(180);
        mobile_json(200, ['generated_at' => forecast_iso(time()), 'items' => forecast_summary_for($user)]);
    }
    // Web Push (app/push.php): kunci publik, status, berlangganan, berhenti, dan uji kirim ke perangkat sendiri.
    if (str_starts_with($action, 'push-')) {
        handle_mobile_push_api($user, $action);
    }
    // Laporan lapangan (app/field_reports.php) dan SOP & checklist (app/sop.php).
    if (str_starts_with($action, 'report') || str_starts_with($action, 'sop')) {
        handle_mobile_field_api($user, $action);
    }
    if (str_starts_with($action, 'incident')) {
        handle_mobile_incident_api($user, $action);
    }
    if ($action !== 'catalog') {
        mobile_json(404, ['error' => 'not_found']);
    }
    $restricted = user_is_point_restricted($user);
    mobile_json(200, [
        'user' => [
            'name' => (string) $user['name'],
            'email' => (string) $user['email'],
            'role' => role_labels()[$user['role']] ?? (string) $user['role'],
            'point_restricted' => $restricted,
            'can_handle' => user_has_permission($user, 'handle_alerts'),
        ],
        'levels' => [
            'normal' => 'Normal', 'watch' => 'Waspada', 'alert' => 'Siaga', 'warning' => 'Awas',
        ],
        'stale_minutes' => 15,
        // Versi kerangka aplikasi di server: bila berbeda dari yang terpasang, aplikasi menawarkan "Perbarui".
        'build' => mobile_build_version(),
        'report_categories' => field_report_categories(),
        'report_statuses' => field_report_statuses(),
        'links' => [
            'web' => $restricted ? ews_landing_url($user) : '/?page=dashboard',
            'security' => '/?page=dashboard&section=security',
            'privacy' => '/?page=privacy&from=app',
            'delete_account' => '/?page=delete-account&from=app',
            'public_status' => public_status_enabled() ? '/?page=status' : null,
        ],
        'types' => mobile_catalog($user),
        'generated_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format(DATE_ATOM),
    ]);
}

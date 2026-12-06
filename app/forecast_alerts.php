<?php
declare(strict_types=1);

// Peringatan dini dari prediksi 24 jam (app/forecast.php), dijalankan oleh cron bin/forecast-ews.php tiap jam.
// Bila sebuah stasiun diprediksi mencapai tingkat minimal (mis. Waspada) dalam N jam ke depan dan kondisi
// terukur saat ini masih di bawahnya, penerima jenis EWS itu mendapat pesan sebelum kejadian:
// email + WhatsApp (pengaturan & penerima sama dengan Notifikasi peringatan) dan push aplikasi mobile.
// Anti-spam: satu kenaikan level prediksi hanya diberitahukan sekali (tabel forecast_alert_state);
// level yang sama baru bisa diberitahukan lagi setelah prediksi mereda minimal FORECAST_ALERT_RESET_HOURS jam.

require_once __DIR__ . '/email_alerts.php';
require_once __DIR__ . '/push.php';

const FORECAST_ALERT_RESET_HOURS = 6;

// Jenis EWS prediksi → kode jenis di pengaturan notifikasi.
function forecast_alert_hazard_key(string $type): string
{
    return ['weather' => 'weather', 'river' => 'river_flood', 'tide' => 'coastal_tide', 'tornado' => 'tornado'][$type] ?? $type;
}

// Level prediksi tertinggi dalam jendela N jam dan jam pertama level itu tercapai.
function forecast_alert_window(array $result, int $leadHours, int $now): array
{
    $end = $now + $leadHours * 3600;
    $level = 'normal';
    $at = null;
    $peak = null;
    foreach ($result['points'] as $point) {
        $ts = strtotime($point['t']);
        if ($ts > $end) {
            break;
        }
        if (forecast_rank($point['level']) > forecast_rank($level)) {
            $level = $point['level'];
            $at = $ts;
        }
        if ($peak === null || $point['v'] > $peak['v']) {
            $peak = $point;
        }
    }

    return ['level' => $level, 'at' => $at, 'peak' => $peak];
}

// Level terukur saat ini (data ≤ 3 jam), untuk tidak memperingatkan hal yang sudah terjadi.
function forecast_alert_current_level(array $result, int $now): string
{
    $latest = $result['latest'] ?? null;
    if ($latest === null || strtotime($latest['t']) < $now - 3 * 3600) {
        return 'normal';
    }

    return forecast_level((float) $latest['v'], (array) $result['thresholds']);
}

// Keputusan untuk satu stasiun: ['event' => null|[...], 'state' => [...]].
function forecast_alert_decide(array $result, ?array $state, string $minLevel, int $leadHours, int $now): array
{
    $window = forecast_alert_window($result, $leadHours, $now);
    $current = forecast_alert_current_level($result, $now);
    $state ??= ['notified_level' => 'normal', 'notified_at' => 0, 'target_at' => null];
    $state['predicted_level'] = $window['level'];
    $predictedRank = forecast_rank($window['level']);
    $event = null;
    if ($predictedRank >= forecast_rank($minLevel)
        && $predictedRank > forecast_rank($current)
        && $predictedRank > forecast_rank((string) $state['notified_level'])) {
        $event = ['level' => $window['level'], 'at' => $window['at'], 'peak' => $window['peak'], 'current' => $current,
            'from' => (string) $state['notified_level']];
        $state['notified_level'] = $window['level'];
        $state['notified_at'] = $now;
        $state['target_at'] = $window['at'];
    } elseif ($predictedRank < forecast_rank((string) $state['notified_level'])
        && (int) $state['notified_at'] <= $now - FORECAST_ALERT_RESET_HOURS * 3600) {
        // Prediksi mereda cukup lama: boleh diberitahukan lagi bila nanti naik kembali.
        $state['notified_level'] = $predictedRank >= forecast_rank($minLevel) ? $window['level'] : 'normal';
    }

    return ['event' => $event, 'state' => $state];
}

function forecast_alert_hours_text(int $ts, int $now): string
{
    $hours = (int) round(($ts - $now) / 3600);

    return $hours <= 0 ? 'kurang dari 1 jam lagi' : $hours . ' jam lagi';
}

function forecast_alert_clock(int $ts, int $now): string
{
    $zone = new DateTimeZone('Asia/Jakarta');
    $time = (new DateTimeImmutable('@' . $ts))->setTimezone($zone);
    $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
    $tomorrow = (new DateTimeImmutable('@' . ($now + 86400)))->setTimezone($zone)->format('Y-m-d');
    $day = $time->format('Y-m-d') === $today ? '' : ($time->format('Y-m-d') === $tomorrow ? 'besok ' : $time->format('d/m '));

    return $day . 'pukul ' . $time->format('H.i') . ' WIB';
}

// Isi email, WA, dan push untuk satu peringatan dini.
function forecast_alert_message(array $result, array $event, string $minLevel, int $now): array
{
    $levels = email_alert_levels();
    $level = $levels[$event['level']];
    $hazard = email_alert_hazards()[forecast_alert_hazard_key($result['type'])];
    $d = (int) $result['decimals'];
    $num = static fn(?float $v): string => $v === null ? '—' : number_format($v, $d, ',', '.');
    $unit = (string) $result['unit'];
    $place = (string) $result['name'];
    $at = (int) $event['at'];
    $when = forecast_alert_clock($at, $now);
    $in = forecast_alert_hours_text($at, $now);
    $peak = $event['peak'];
    $latest = $result['latest'];
    $threshold = ((array) $result['thresholds'])[$event['level']] ?? null;

    $title = 'PREDIKSI ' . strtoupper($level['label']) . ': ' . $result['label'] . ' (' . $in . ')';
    $lead = $result['label'] . ' di ' . $place . ' diprediksi mencapai tingkat ' . $level['label'] . ' sekitar ' . $when . ' (' . $in . ').'
        . ($peak === null ? '' : ' Puncak prediksi ' . $num((float) $peak['v']) . ' ' . $unit . ' ' . forecast_alert_clock(strtotime($peak['t']), $now)
            . ' (rentang ' . $num((float) $peak['lo']) . '–' . $num((float) $peak['hi']) . ').')
        . ' Saat ini ' . ($latest === null ? 'belum ada data terbaru' : $num((float) $latest['v']) . ' ' . $unit . ' (' . $levels[$event['current']]['label'] . ')') . '.'
        . ' Siapkan langkah antisipasi sesuai SOP.';
    $details = [
        'Lokasi' => $place,
        'Jenis EWS' => $hazard['label'],
        'Tingkat diprediksi' => $level['label'],
        'Perkiraan mulai' => ucfirst($when) . ' (' . $in . ')',
        'Puncak prediksi' => $peak === null ? '—' : $num((float) $peak['v']) . ' ' . $unit . ', ' . forecast_alert_clock(strtotime($peak['t']), $now),
        'Nilai terkini' => $latest === null ? '—' : $num((float) $latest['v']) . ' ' . $unit,
        'Ambang ' . $level['label'] => $threshold === null ? '—' : email_alert_op((string) $threshold['op']) . ' ' . $num((float) $threshold['value']) . ' ' . $unit,
        'Model prediksi' => (string) $result['model']['name'],
        'Kode stasiun' => (string) $result['code'],
    ];
    $base = email_alert_base_url();
    $link = $base === null ? null : $base . '/?page=dashboard&section=forecast&type=' . rawurlencode($result['type']) . '&code=' . rawurlencode($result['code']);
    $reason = 'Anda menerima pesan ini sebagai penerima notifikasi ' . $hazard['label'] . ' (peringatan dini dari prediksi, mulai tingkat '
        . $levels[$minLevel]['label'] . '). Prediksi adalah perkiraan, bukan peringatan resmi; ikuti status terukur dan arahan petugas.';

    $text = [$title, str_repeat('=', mb_strlen($title)), '', $lead, ''];
    foreach ($details as $label => $value) {
        $text[] = str_pad($label, 20) . ': ' . $value;
    }
    if ($link !== null) {
        $text[] = '';
        $text[] = 'Lihat prediksi: ' . $link;
    }
    $text[] = '';
    $text[] = $reason;
    $text[] = 'Pesan otomatis Early Warning System — jangan dibalas.';

    $wa = ['🔮' . email_alert_level_emoji($event['level']) . ' *' . $title . '*', '*' . $hazard['label'] . ' — ' . $place . '*', '', $lead, ''];
    foreach ($details as $label => $value) {
        if (!in_array($label, ['Lokasi', 'Jenis EWS', 'Kode stasiun'], true) && $value !== '—') {
            $wa[] = '• ' . $label . ': ' . $value;
        }
    }
    if ($link !== null) {
        $wa[] = '';
        $wa[] = 'Prediksi: ' . $link;
    }
    $wa[] = '';
    $wa[] = '_Prediksi otomatis Early Warning System — bukan peringatan resmi_';

    return [
        'subject' => '[EWS] PREDIKSI ' . strtoupper($level['label']) . ' — ' . $hazard['label'] . ' ' . $place . ' (' . $in . ')',
        'text' => implode("\n", $text) . "\n",
        'html' => email_alert_html($event['level'], $title, $lead, $details, $link, $link === null ? null : 'Lihat prediksi ' . $place, $reason),
        'wa' => implode("\n", $wa),
        'push' => push_message(
            'Prediksi ' . $level['label'] . ' — ' . $place,
            $result['label'] . ' diprediksi ' . $level['label'] . ' ' . str_replace('pukul ', '± ', $when) . ' (' . $in . ')'
                . ($peak === null ? '' : ', puncak ' . $num((float) $peak['v']) . ' ' . $unit) . '.',
            '/?page=mobile#/s/' . rawurlencode($result['type']) . '/' . rawurlencode($result['code']),
            'ews-fc-' . $result['type'] . '-' . $result['code'],
            $event['level']
        ),
    ];
}

// Proses hasil prediksi semua stasiun (dari bin/forecast-ews.php).
function forecast_alert_run(array $results, ?int $now = null): array
{
    $now ??= time();
    $config = email_alert_config();
    $summary = ['enabled' => $config['forecast_enabled'], 'events' => 0, 'queued' => 0, 'wa_queued' => 0, 'push_sent' => 0, 'push_failed' => 0];
    if (!$config['forecast_enabled']) {
        return $summary;
    }
    $useMail = $config['enabled'] && $config['email_enabled'];
    $useWa = $config['enabled'] && $config['wa_enabled'] && wa_configured();
    $usePush = $config['push_enabled'];
    $load = db()->prepare('SELECT * FROM forecast_alert_state WHERE ews_type = ? AND station_code = ?');
    $save = db()->prepare(
        'INSERT INTO forecast_alert_state (ews_type, station_code, notified_level, notified_at, target_at, predicted_level, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE notified_level = VALUES(notified_level), notified_at = VALUES(notified_at), target_at = VALUES(target_at),
             predicted_level = VALUES(predicted_level), updated_at = VALUES(updated_at)'
    );
    foreach ($results as $result) {
        $hazardConfig = $config['hazards'][forecast_alert_hazard_key($result['type'])] ?? null;
        if ($hazardConfig === null || !$hazardConfig['enabled'] || $result['points'] === []) {
            continue;
        }
        $load->execute([$result['type'], $result['code']]);
        $state = $load->fetch() ?: null;
        $decision = forecast_alert_decide($result, $state, $config['forecast_min_level'], (int) $config['forecast_lead_hours'], $now);
        $s = $decision['state'];
        $save->execute([$result['type'], $result['code'], $s['notified_level'], (int) $s['notified_at'], $s['target_at'], $s['predicted_level'], $now]);
        $event = $decision['event'];
        if ($event === null) {
            continue;
        }
        $summary['events']++;
        $message = forecast_alert_message($result, $event, $config['forecast_min_level'], $now);
        $batch = 'forecast:' . $result['type'] . ':' . $result['code'] . ':' . $now;
        $hazardKey = forecast_alert_hazard_key($result['type']);
        if ($useMail) {
            $summary['queued'] += email_alert_queue($batch, 'forecast', $hazardKey, null, $event['level'], email_alert_recipients($hazardConfig), $message, $now);
        }
        if ($useWa) {
            $summary['wa_queued'] += wa_queue($batch, 'forecast', $hazardKey, null, $event['level'], wa_alert_recipients($hazardConfig), $message['wa'], $now);
        }
        if ($usePush) {
            $pushed = push_notify_station($result['type'], $result['code'], $message['push']);
            $summary['push_sent'] += $pushed['sent'];
            $summary['push_failed'] += $pushed['failed'];
        }
    }
    if ($useMail && $summary['queued'] > 0) {
        $summary['mail'] = email_alert_deliver();
    }
    if ($useWa && $summary['wa_queued'] > 0) {
        $summary['wa'] = wa_deliver();
    }
    settings_put('notify.forecast_last_run', json_encode(['at' => $now] + $summary), null);

    return $summary;
}

function forecast_alert_run_safely(array $results): array
{
    try {
        return forecast_alert_run($results);
    } catch (Throwable $error) {
        error_log('Peringatan dini prediksi gagal: ' . $error->getMessage());

        return ['error' => $error->getMessage()];
    }
}

// Contoh pesan peringatan dini untuk pratinjau/uji kirim: stasiun pertama jenis EWS terpilih.
function forecast_alert_sample(string $hazard, array $config): array
{
    $type = array_search($hazard, ['weather' => 'weather', 'river' => 'river_flood', 'tide' => 'coastal_tide', 'tornado' => 'tornado'], true);
    push_require_access_modules();
    $admin = db()->query("SELECT id, name, email, role, status FROM users WHERE role = 'system_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetch();
    $result = null;
    foreach ($type === false || $admin === false ? [] : ews_stations_for($admin, $type) as $station) {
        $candidate = forecast_get($type, $station, mobile_station_thresholds($type, $station));
        if ($candidate['points'] !== []) {
            $result = $candidate;
            break;
        }
    }
    if ($result === null) {
        throw new InvalidArgumentException('Belum ada prediksi stasiun untuk ' . email_alert_hazards()[$hazard]['label'] . '.');
    }
    $now = time();
    $level = $config['forecast_min_level'];
    $point = $result['points'][min(5, count($result['points']) - 1)];
    $message = forecast_alert_message($result, [
        'level' => $level, 'at' => strtotime($point['t']), 'peak' => $result['summary']['peak'], 'current' => 'normal', 'from' => 'normal',
    ], $level, $now);
    $message['subject'] = '[CONTOH] ' . $message['subject'];

    return $message;
}

<?php
declare(strict_types=1);

// Sinkronisasi data sensor backend EWS ke database aplikasi, lalu evaluasi aturan.
// Jalankan tiap menit lewat cron:  * * * * * php /path/ke/aplikasi/bin/sync-ews.php
// Opsi: --days=N  mengambil N hari terakhir (default EWS_SYNC_DAYS atau 1, maks. 31).

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/locations.php';
require dirname(__DIR__) . '/app/rules.php';
require dirname(__DIR__) . '/app/mailer.php';
require dirname(__DIR__) . '/app/notifier.php';
require dirname(__DIR__) . '/app/evaluator.php';
require dirname(__DIR__) . '/app/integrations.php';
require dirname(__DIR__) . '/app/ews_api.php';
require dirname(__DIR__) . '/app/ews_sync.php';
require dirname(__DIR__) . '/app/email_alerts.php';

// Satu sinkronisasi pada satu waktu: putaran cron berikutnya dilewati bila yang sebelumnya belum selesai.
$lockDir = dirname(__DIR__) . '/storage/cache';
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0775, true);
}
$lock = fopen($lockDir . '/sync-ews.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo json_encode(['skipped' => 'sinkronisasi sebelumnya masih berjalan', 'at' => date(DATE_ATOM)]), PHP_EOL;
    exit(0);
}

$days = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--days=(\d{1,2})$/', $arg, $match) === 1) {
        $days = (int) $match[1];
    }
}

$summary = ews_sync_readings($days);
// Notifikasi email per sensor (menu Notifikasi email); tidak menggagalkan sinkronisasi bila error.
$summary['email_alerts'] = email_alert_run_safely();
$summary['whatsapp'] = wa_deliver_safely();
echo json_encode(['at' => date(DATE_ATOM)] + $summary, JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($summary['errors'] === [] ? 0 : 1);

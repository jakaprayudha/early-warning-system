<?php

declare(strict_types=1);

// Unduhan APK Android EWS Monitor. File & metadata ada di downloads/ (di luar public/), diterbitkan
// oleh bin/release-apk.sh. Disajikan lewat ?page=download-apk; bagian "Aplikasi" di landing page (#unduh)
// menampilkan tombol unduh, QR code, dan langkah pemasangan.

function app_download_dir(): string
{
    return dirname(__DIR__) . '/downloads';
}

// Metadata APK terbaru, atau null bila belum ada APK yang diterbitkan.
function app_download_info(): ?array
{
    $apk = app_download_dir() . '/ews-monitor.apk';
    $meta = app_download_dir() . '/ews-monitor.json';
    if (!is_file($apk) || !is_file($meta)) {
        return null;
    }
    $info = json_decode((string) file_get_contents($meta), true);
    if (!is_array($info) || !isset($info['version_name'])) {
        return null;
    }
    $info['size'] = (int) filesize($apk);
    $info['url'] = '/?page=download-apk&v=' . rawurlencode((string) $info['version_name']);
    $info['size_label'] = number_format($info['size'] / 1048576, 1, ',', '.') . ' MB';
    $android = [21 => '5', 23 => '6', 24 => '7', 26 => '8', 28 => '9', 29 => '10', 30 => '11', 31 => '12', 33 => '13', 34 => '14', 35 => '15'];
    $released = strtotime((string) ($info['released_at'] ?? ''));
    $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $info['released_label'] = $released === false ? '' : date('j', $released) . ' ' . $months[(int) date('n', $released) - 1] . ' ' . date('Y', $released);
    $info['android_label'] = 'Android ' . ($android[(int) ($info['min_sdk'] ?? 23)] ?? '6') . ' ke atas';

    return $info;
}

function serve_app_download(): never
{
    $info = app_download_info();
    if ($info === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('APK belum tersedia.');
    }
    $file = app_download_dir() . '/ews-monitor.apk';
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="ews-monitor-' . preg_replace('/[^0-9A-Za-z.-]/', '', (string) $info['version_name']) . '.apk"');
    header('Content-Length: ' . $info['size']);
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}

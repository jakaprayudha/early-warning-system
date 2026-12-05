<?php
declare(strict_types=1);

// Jalankan migrasi database (database/migrations/*.sql) yang belum pernah diterapkan.
//   php bin/migrate.php status      daftar migrasi dan statusnya
//   php bin/migrate.php             terapkan migrasi yang belum ada (alias: run)
//   php bin/migrate.php --dry-run   tampilkan yang akan diterapkan tanpa menjalankannya
// Koneksi dari .env (DB_*). Migrasi yang sudah diterapkan dicatat di tabel schema_migrations
// pada database itu sendiri, jadi aman dijalankan berulang di lokal maupun live.
// File migrasi ditulis idempoten (CREATE TABLE IF NOT EXISTS, dsb.) dan diterapkan menurut nama file.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$command = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')))[0] ?? 'run';

try {
    $db = db();
    $db->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            migration VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at BIGINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $applied = $db->query('SELECT migration, applied_at FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
    $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);

    echo 'Database: ', $db->query("SELECT CONCAT(DATABASE(), ' @ ', @@hostname)")->fetchColumn(), "\n";
    if ($command === 'status') {
        foreach ($files as $file) {
            $name = basename($file);
            echo isset($applied[$name]) ? '  [sudah] ' . date('Y-m-d H:i', (int) $applied[$name]) : '  [belum]                 ', '  ', $name, "\n";
        }
        exit(0);
    }
    if ($command !== 'run') {
        throw new RuntimeException('Perintah: status | run [--dry-run]');
    }

    $pending = array_values(array_filter($files, static fn(string $f): bool => !isset($applied[basename($f)])));
    if ($pending === []) {
        echo "Tidak ada migrasi baru.\n";
        exit(0);
    }
    foreach ($pending as $file) {
        $name = basename($file);
        if ($dryRun) {
            echo "  akan diterapkan: $name\n";
            continue;
        }
        // Pernyataan dipisah per ";" di akhir baris. DDL MySQL tidak bisa di-rollback, karena itu
        // migrasi wajib idempoten: bila gagal di tengah, perbaiki lalu jalankan ulang.
        foreach (preg_split('/;\s*$/m', (string) file_get_contents($file)) as $statement) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $statement) ?? '');
            if ($sql !== '') {
                $db->exec($sql);
            }
        }
        $db->prepare('INSERT INTO schema_migrations (migration, applied_at) VALUES (?, ?)')->execute([$name, time()]);
        echo "  diterapkan: $name\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Gagal: ' . $error->getMessage() . "\n");
    exit(1);
}

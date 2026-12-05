<?php
declare(strict_types=1);

// Salin data aplikasi antara database lokal dan prod (MySQL/MariaDB).
//   php bin/db-sync.php pull          prod  -> lokal  (menimpa data aplikasi di lokal)
//   php bin/db-sync.php push --yes    lokal -> prod   (menimpa data aplikasi di prod)
//   php bin/db-sync.php status        jumlah baris per tabel di kedua database
// Tambahkan --skip=tabel1,tabel2 untuk tidak menyalin tabel tertentu (mis. --skip=app_settings:
// password SMTP terenkripsi dengan kunci server asal dan tidak terbaca di server lain).
// Koneksi lokal: DB_* di .env. Koneksi prod: PROD_DB_HOST, PROD_DB_PORT, PROD_DB_DATABASE,
// PROD_DB_USERNAME, PROD_DB_PASSWORD di .env.
// Hanya tabel aplikasi (database/mysql_schema.sql) yang disalin; tabel lain di database yang sama,
// mis. tabel backend EWS_* / t_ews, tidak pernah dibaca, dikosongkan, atau diubah.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

function db_sync_connect(string $prefix): PDO
{
    $host = env_value($prefix . 'DB_HOST', '127.0.0.1');
    $database = env_value($prefix . 'DB_DATABASE');
    if ($database === null) {
        throw new RuntimeException($prefix . 'DB_DATABASE belum diatur di .env');
    }
    $pdo = new PDO(
        'mysql:host=' . $host . ';port=' . env_value($prefix . 'DB_PORT', '3306') . ';dbname=' . $database . ';charset=utf8mb4',
        env_value($prefix . 'DB_USERNAME', 'root'),
        env_value($prefix . 'DB_PASSWORD', '') ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 15]
    );
    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone = '+00:00'");

    return $pdo;
}

function db_sync_label(PDO $pdo): string
{
    return (string) $pdo->query("SELECT CONCAT(DATABASE(), ' @ ', @@hostname)")->fetchColumn();
}

function db_sync_count(PDO $pdo, string $table): ?int
{
    try {
        return (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    } catch (PDOException) {
        return null;
    }
}

function db_sync_copy(PDO $from, PDO $to, array $tables): int
{
    foreach ($tables as $table) {
        if (db_sync_count($to, $table) === null) {
            throw new RuntimeException("Tabel `$table` belum ada di tujuan. Jalankan dulu migrasi pada database itu: php bin/migrate.php (atau buka aplikasi sekali bila database masih kosong).");
        }
    }

    $to->exec('SET FOREIGN_KEY_CHECKS = 0');
    $total = 0;
    try {
        $to->beginTransaction();
        foreach ($tables as $table) {
            $to->exec("DELETE FROM `$table`");
            $columns = $to->query(
                "SELECT column_name AS c FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = " . $to->quote($table) . ' ORDER BY ordinal_position'
            )->fetchAll(PDO::FETCH_COLUMN);
            $list = '`' . implode('`, `', $columns) . '`';
            $rows = $from->query("SELECT $list FROM `$table`")->fetchAll(PDO::FETCH_NUM);
            // Banyak baris per INSERT: penting untuk server jauh dengan latensi tinggi.
            foreach (array_chunk($rows, 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($columns), '?')) . ')'));
                $to->prepare("INSERT INTO `$table` ($list) VALUES $placeholders")->execute(array_merge(...$chunk));
            }
            $total += count($rows);
            echo str_pad($table, 26), ' ', count($rows), " baris\n";
        }
        $to->commit();
    } catch (Throwable $error) {
        if ($to->inTransaction()) {
            $to->rollBack();
        }
        throw $error;
    } finally {
        $to->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    return $total;
}

$args = array_slice($argv, 1);
$command = $args[0] ?? 'status';
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', (string) file_get_contents(dirname(__DIR__) . '/database/mysql_schema.sql'), $match);
$tables = $match[1];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--skip=')) {
        $skip = array_filter(array_map('trim', explode(',', substr($arg, 7))));
        $unknown = array_diff($skip, $tables);
        if ($unknown !== []) {
            fwrite(STDERR, 'Gagal: tabel tidak dikenal di --skip: ' . implode(', ', $unknown) . "\n");
            exit(1);
        }
        $tables = array_values(array_diff($tables, $skip));
        echo 'Dilewati: ', implode(', ', $skip), "\n";
    }
}

try {
    $local = db();
    $prod = db_sync_connect('PROD_');
    if (db_sync_label($local) === db_sync_label($prod)) {
        throw new RuntimeException('DB_* dan PROD_DB_* menunjuk ke database yang sama.');
    }

    if ($command === 'status') {
        printf("%-26s %10s %10s\n", 'TABEL', 'LOKAL', 'PROD');
        foreach ($tables as $table) {
            printf("%-26s %10s %10s\n", $table, db_sync_count($local, $table) ?? '-', db_sync_count($prod, $table) ?? '-');
        }
    } elseif ($command === 'pull') {
        echo 'Salin prod (', db_sync_label($prod), ') -> lokal (', db_sync_label($local), ")\n";
        echo 'Selesai: ', db_sync_copy($prod, $local, $tables), " baris\n";
    } elseif ($command === 'push') {
        if (!in_array('--yes', $args, true)) {
            throw new RuntimeException('push menimpa data aplikasi di prod. Jalankan: php bin/db-sync.php push --yes');
        }
        echo 'Salin lokal (', db_sync_label($local), ') -> prod (', db_sync_label($prod), ")\n";
        echo 'Selesai: ', db_sync_copy($local, $prod, $tables), " baris\n";
    } else {
        throw new RuntimeException('Perintah: status | pull | push --yes');
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Gagal: ' . $error->getMessage() . "\n");
    exit(1);
}

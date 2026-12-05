<?php
declare(strict_types=1);

// Pindahkan seluruh data dari database SQLite lama ke MySQL (koneksi dari .env: DB_*).
//   php bin/migrate-sqlite-to-mysql.php [path/db_ews.sqlite] [--force]
// Default sumber: storage/db_ews.sqlite. Skema MySQL dipasang otomatis bila belum ada.
// Tanpa --force, skrip berhenti bila tabel aplikasi di MySQL sudah berisi data (kecuali hazard_types bawaan).
// --force mengosongkan tabel aplikasi dulu lalu menyalin ulang. Tabel lain (mis. EWS_* backend) tidak disentuh.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$args = array_slice($argv, 1);
$force = in_array('--force', $args, true);
$paths = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
$source = $paths[0] ?? dirname(__DIR__) . '/storage/db_ews.sqlite';
if (!is_file($source)) {
    fwrite(STDERR, "File SQLite tidak ditemukan: $source\n");
    exit(1);
}

$sqlite = new PDO('sqlite:' . $source, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$mysql = db();

// Hanya tabel aplikasi (yang ada di database/mysql_schema.sql). Tabel lain di database yang sama,
// mis. tabel backend EWS_* / t_ews, tidak pernah dibaca, dikosongkan, atau diubah.
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', (string) file_get_contents(dirname(__DIR__) . '/database/mysql_schema.sql'), $match);
$appTables = $match[1];
$existing = $mysql->query(
    "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
)->fetchAll(PDO::FETCH_COLUMN);
$tables = array_values(array_intersect($appTables, $existing));
if (count($tables) !== count($appTables)) {
    fwrite(STDERR, 'Tabel aplikasi belum lengkap di MySQL: ' . implode(', ', array_diff($appTables, $existing)) . "\n");
    exit(1);
}
$sourceTables = $sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

if (!$force) {
    foreach ($tables as $table) {
        $count = (int) $mysql->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        if ($count > 0 && $table !== 'hazard_types') {
            fwrite(STDERR, "Tabel MySQL `$table` sudah berisi $count baris. Jalankan ulang dengan --force untuk menimpa.\n");
            exit(1);
        }
    }
}

$mysql->exec('SET FOREIGN_KEY_CHECKS = 0');
$total = 0;
try {
    foreach ($tables as $table) {
        $mysql->exec("DELETE FROM `$table`");
        if (!in_array($table, $sourceTables, true)) {
            echo str_pad($table, 26), " (tidak ada di SQLite)\n";
            continue;
        }

        $target = $mysql->query(
            "SELECT column_name AS column_name, is_nullable AS is_nullable, data_type AS data_type FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = " . $mysql->quote($table)
        )->fetchAll();
        $targetColumns = [];
        foreach ($target as $column) {
            $targetColumns[(string) $column['column_name']] = $column;
        }
        $sourceColumns = $sqlite->query("SELECT name FROM pragma_table_info(" . $sqlite->quote($table) . ")")
            ->fetchAll(PDO::FETCH_COLUMN);
        $columns = array_values(array_filter($sourceColumns, static fn(string $c): bool => isset($targetColumns[$c])));
        $numeric = ['bigint', 'int', 'tinyint', 'double', 'decimal', 'float'];

        $insert = $mysql->prepare(
            "INSERT INTO `$table` (`" . implode('`, `', $columns) . "`) VALUES ("
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $rows = $sqlite->query("SELECT `" . implode('`, `', $columns) . "` FROM `$table`");
        $count = 0;
        $mysql->beginTransaction();
        foreach ($rows as $row) {
            $values = [];
            foreach ($columns as $column) {
                $value = $row[$column];
                // SQLite longgar soal tipe: teks kosong di kolom angka menjadi NULL bila boleh.
                if ($value === '' && in_array($targetColumns[$column]['data_type'], $numeric, true)
                    && $targetColumns[$column]['is_nullable'] === 'YES') {
                    $value = null;
                }
                $values[] = $value;
            }
            $insert->execute($values);
            $count++;
        }
        $mysql->commit();
        $total += $count;
        echo str_pad($table, 26), " $count baris\n";
    }
} catch (Throwable $error) {
    if ($mysql->inTransaction()) {
        $mysql->rollBack();
    }
    fwrite(STDERR, 'Gagal: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    $mysql->exec('SET FOREIGN_KEY_CHECKS = 1');
}

echo "Selesai: $total baris disalin dari $source\n";

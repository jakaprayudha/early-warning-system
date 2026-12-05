<?php
declare(strict_types=1);

function asset_url(string $path): string
{
    $file = dirname(__DIR__) . '/public/assets/' . $path;
    $version = is_file($file) ? (string) filemtime($file) : '0';
    return '/assets/' . $path . '?v=' . $version;
}

function load_env_file(string $path): void
{
    if (!is_readable($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) === 1 && getenv($name) === false) {
            putenv($name . '=' . $value);
        }
    }
}

load_env_file(dirname(__DIR__) . '/.env');

function env_value(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (PHP_SAPI !== 'cli') {
    ini_set('session.use_strict_mode', '1');
    session_name('ews_session');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        throw new RuntimeException('Unable to start the session.');
    }
}

// Pola LIKE aman: %, _ dan ! dilindungi; pakai bersama klausa  ESCAPE '!'.
// (Bukan backslash: parser prepared statement PDO MySQL salah membaca '\\' di dalam SQL.)
function sql_like_escape(string $value): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

// Koneksi MySQL/MariaDB dari .env: DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD
// (atau DB_SOCKET). Skema database/mysql_schema.sql dipasang otomatis bila database masih kosong.
function db(): PDO
{
    static $connection;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $database = env_value('DB_DATABASE', 'db_ews');
    $socket = env_value('DB_SOCKET');
    $dsn = $socket !== null
        ? 'mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4'
        : 'mysql:host=' . env_value('DB_HOST', '127.0.0.1') . ';port=' . env_value('DB_PORT', '3306')
            . ';dbname=' . $database . ';charset=utf8mb4';

    $connection = new PDO($dsn, env_value('DB_USERNAME', 'root'), env_value('DB_PASSWORD', '') ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ]);
    $connection->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
    // Tanpa ANSI_QUOTES agar "teks" tetap dibaca sebagai string; tanpa ONLY_FULL_GROUP_BY.
    $connection->exec(
        "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION',"
        . " time_zone = '+00:00'"
    );

    try {
        $connection->query('SELECT 1 FROM users LIMIT 1')->fetchAll();
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) !== 1146) { // 1146 = tabel belum ada
            throw $error;
        }
        db_install_schema($connection);
    }

    return $connection;
}

function db_install_schema(PDO $connection): void
{
    $sql = file_get_contents(dirname(__DIR__) . '/database/mysql_schema.sql');
    if ($sql === false) {
        throw new RuntimeException('database/mysql_schema.sql tidak ditemukan.');
    }
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $statement) {
        $connection->exec($statement);
    }
}

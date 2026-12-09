<?php
declare(strict_types=1);

$projectRoot = __DIR__;
$envFile = $projectRoot . DIRECTORY_SEPARATOR . '.env';

if (!is_file($envFile) || !is_readable($envFile)) {
    throw new RuntimeException('Le fichier .env est absent ou illisible.');
}

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }

    [$key, $value] = explode('=', $line, 2);
    $key = trim($key);
    $value = trim($value);
    if ($value !== '' && strlen($value) >= 2) {
        $quote = $value[0];
        if (($quote === '"' || $quote === "'") && $value[strlen($value) - 1] === $quote) {
            $value = stripcslashes(substr($value, 1, -1));
        }
    }

    if ($key !== '' && getenv($key) === false) {
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }
}

function app_env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function app_db_driver(): string
{
    $driver = strtolower((string) app_env('DB_DRIVER', 'mysql'));
    if (!in_array($driver, ['mysql', 'sqlite'], true)) {
        throw new RuntimeException('DB_DRIVER doit être mysql ou sqlite.');
    }

    return $driver;
}

if (app_env('APP_ENV', 'production') === 'production') {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

function app_db(): PDO
{
    $projectRoot = __DIR__;
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    if (app_db_driver() === 'sqlite') {
        $databasePath = app_env(
            'DB_SQLITE_PATH',
            $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'olive_pvd.sqlite'
        );
        if ($databasePath === null || $databasePath === '') {
            throw new RuntimeException('DB_SQLITE_PATH doit désigner un fichier SQLite.');
        }
        if (
            !str_starts_with($databasePath, DIRECTORY_SEPARATOR)
            && preg_match('/^[A-Za-z]:[\\\\\/]/', $databasePath) !== 1
        ) {
            $databasePath = $projectRoot . DIRECTORY_SEPARATOR
                . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $databasePath);
        }
        $databaseDirectory = dirname($databasePath);
        if (!is_dir($databaseDirectory)
            && !mkdir($databaseDirectory, 0700, true)
            && !is_dir($databaseDirectory)
        ) {
            throw new RuntimeException('Le dossier de la base SQLite ne peut pas être créé.');
        }

        $connection = new PDO('sqlite:' . $databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $connection->exec('PRAGMA foreign_keys = ON');
        $schemaPath = $projectRoot . DIRECTORY_SEPARATOR . 'database'
            . DIRECTORY_SEPARATOR . 'schema.sqlite.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            $connection = null;
            throw new RuntimeException('Le schéma SQLite de test est absent ou illisible.');
        }
        $connection->exec($schema);
        $reportColumns = $connection->query('PRAGMA table_info(reports)')->fetchAll(PDO::FETCH_COLUMN, 1);
        foreach ([
            'file_path' => 'TEXT NULL',
            'file_size' => 'INTEGER NULL',
            'mime_type' => 'TEXT NULL',
        ] as $column => $definition) {
            if (!in_array($column, $reportColumns, true)) {
                $connection->exec("ALTER TABLE reports ADD COLUMN {$column} {$definition}");
            }
        }

        return $connection;
    }

    $required = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
    foreach ($required as $key) {
        if (app_env($key) === null || app_env($key) === '') {
            throw new RuntimeException("La variable {$key} doit être configurée dans .env.");
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        app_env('DB_HOST'),
        app_env('DB_PORT'),
        app_env('DB_NAME')
    );
    $connection = new PDO($dsn, app_env('DB_USER'), app_env('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $connection;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

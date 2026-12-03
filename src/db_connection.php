<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Shared PostgreSQL PDO Connection Helper
 */

function getDatabaseConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databaseUrl = trim((string) (getenv('DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? '')));

    if ($databaseUrl !== '') {
        $parts = parse_url($databaseUrl);
        if ($parts === false || empty($parts['host'])) {
            throw new RuntimeException('Invalid DATABASE_URL environment variable.');
        }

        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? (int) $parts['port'] : 5432;
        $dbname = isset($parts['path']) && $parts['path'] !== ''
            ? ltrim((string) $parts['path'], '/')
            : 'postgres';
        $user = isset($parts['user']) ? urldecode((string) $parts['user']) : '';
        $pass = isset($parts['pass']) ? urldecode((string) $parts['pass']) : '';

        $query = [];
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $query);
        }

        $sslmode = (string) ($query['sslmode'] ?? 'require');
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
            $host,
            $port,
            $dbname,
            $sslmode
        );
    } else {
        $host = (string) (getenv('DB_HOST') ?: ($_ENV['DB_HOST'] ?? '127.0.0.1'));
        $port = (int) (getenv('DB_PORT') ?: ($_ENV['DB_PORT'] ?? 5432));
        $dbname = (string) (getenv('DB_NAME') ?: ($_ENV['DB_NAME'] ?? 'postgres'));
        $user = (string) (getenv('DB_USER') ?: ($_ENV['DB_USER'] ?? 'postgres'));
        $pass = (string) (getenv('DB_PASS') ?: ($_ENV['DB_PASS'] ?? ''));
        $sslmode = (string) (getenv('DB_SSLMODE') ?: ($_ENV['DB_SSLMODE'] ?? 'require'));

        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
            $host,
            $port,
            $dbname,
            $sslmode
        );
    }

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

// Expose $pdo as well in case any caller expects a variable directly
if (!isset($pdo)) {
    try {
        $pdo = getDatabaseConnection();
    } catch (Throwable $e) {
        $pdo = null;
    }
}
<?php

declare(strict_types=1);

$databaseUrl = getenv('DATABASE_URL');

if (!$databaseUrl) {
    throw new RuntimeException('DATABASE_URL environment variable is not set.');
}

$parts = parse_url($databaseUrl);

if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
    throw new RuntimeException('Invalid DATABASE_URL format.');
}

$host   = $parts['host'];
$port   = $parts['port'] ?? 5432;
$dbname = ltrim($parts['path'], '/');
$user   = $parts['user'] ?? '';
$pass   = $parts['pass'] ?? '';

$dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);

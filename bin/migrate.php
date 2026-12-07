<?php
// php bin/migrate.php  — applies db/schema.sql (idempotent: CREATE TABLE IF NOT EXISTS).
$env = getenv() + ['DB_USER' => null, 'DB_PASS' => null];
$pdo = new PDO($env['DB_DSN'], $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
require __DIR__ . '/../vendor/autoload.php';
foreach (Hip\Schema::statements(__DIR__ . '/../db/schema.sql') as $sql) {
    $pdo->exec($sql);
}
echo "ok\n";

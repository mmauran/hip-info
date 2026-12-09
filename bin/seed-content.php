<?php
// DB_DSN=... DB_USER=... DB_PASS=... php bin/seed-content.php [--overwrite]   (same environment as bin/migrate.php)
// Loads the English app content (db/seed/content.json). Re-running only adds what is missing;
// --overwrite resets topics, messages and sugar targets to the seed text (it discards admin edits to those).
require __DIR__ . '/../vendor/autoload.php';
$env = getenv() + ['DB_USER' => null, 'DB_PASS' => null];
$pdo = new PDO($env['DB_DSN'], $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ((new Hip\Content\ContentSeeder($pdo))->seed(__DIR__ . '/../db/seed/content.json', in_array('--overwrite', $argv, true)) as $table => $n) {
    echo "$table: $n written\n";
}

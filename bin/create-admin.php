<?php
// php bin/create-admin.php "Full Name" email@example.org [admin|researcher]
// Password is read from HIP_ADMIN_PASSWORD or prompted (min 12 chars). Needed once to bootstrap the first administrator.
$env = getenv() + ['DB_USER' => null, 'DB_PASS' => null];
[, $name, $email, $role] = $argv + [null, null, null, 'admin'];
if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ['admin', 'researcher'], true)) {
    fwrite(STDERR, "Usage: php bin/create-admin.php \"Full Name\" email@example.org [admin|researcher]\n");
    exit(1);
}
$password = getenv('HIP_ADMIN_PASSWORD') ?: '';
if ($password === '') {
    fwrite(STDERR, 'Password (min 12 chars): ');
    system('stty -echo 2>/dev/null');
    $password = trim((string) fgets(STDIN));
    system('stty echo 2>/dev/null');
    fwrite(STDERR, "\n");
}
if (mb_strlen($password) < 12) {
    fwrite(STDERR, "Password must be at least 12 characters.\n");
    exit(1);
}
$pdo = new PDO($env['DB_DSN'], $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->prepare('INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)')
    ->execute([$name, strtolower($email), password_hash($password, PASSWORD_ARGON2ID), $role]);
echo "Created $role $email\n";

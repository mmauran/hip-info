<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// Real environment variables win; .env is a convenience for dev (parsed without a library).
$env = $_ENV + $_SERVER;
if (is_file($f = __DIR__ . '/../.env')) {
    foreach (parse_ini_file($f, false, INI_SCANNER_RAW) ?: [] as $k => $v) {
        $env[$k] ??= trim($v, '"');
    }
}

Hip\App::create($env, __DIR__ . '/../var')->run();

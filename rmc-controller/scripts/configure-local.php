<?php

// Local-only convenience; does not connect to or modify any database.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__);
$path = $root.'/.env';
$text = is_file($path) ? file_get_contents($path) : file_get_contents($root.'/.env.example');
$values = [
    'APP_NAME' => '"RMC Control"',
    'APP_ENV' => 'local',
    'APP_DEBUG' => 'true',
    'APP_URL' => 'http://127.0.0.1:8000',
    'APP_TIMEZONE' => 'Asia/Jakarta',
    'APP_LOCALE' => 'id',
    'DB_CONNECTION' => 'mysql',
    'DB_DATABASE' => 'rmc-controller',
    'SESSION_DRIVER' => 'file',
    'CACHE_STORE' => 'file',
    'QUEUE_CONNECTION' => 'sync',
    'PHP_CLI_SERVER_WORKERS' => '1',
    'RMC_ADMIN_EMAIL' => 'admin@rmc.local',
];
foreach (
    ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => ''] as $key => $value
) {
    if (! preg_match('/^'.preg_quote($key, '/').'=/m', $text)) {
        $values[$key] = $value;
    }
}
if (! preg_match('/^RMC_ADMIN_PASSWORD=.+$/m', $text)) {
    $values['RMC_ADMIN_PASSWORD'] = bin2hex(random_bytes(16)).'aA';
}
foreach ($values as $key => $value) {
    $line = $key.'='.$value;
    if (preg_match('/^'.preg_quote($key, '/').'=.*/m', $text)) {
        $text = preg_replace('/^'.preg_quote($key, '/').'=.*/m', $line, $text);
    } else {
        $text .= "\n".$line;
    }
}
file_put_contents($path, $text."\n");
echo "Konfigurasi lokal tersimpan. Kredensial admin hanya berada di .env.\n";

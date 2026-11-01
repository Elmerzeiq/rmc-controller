<?php

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__))->load();
if (($_ENV['DB_DATABASE'] ?? '') !== 'rmc-controller') {
    throw new RuntimeException('DB_DATABASE wajib rmc-controller.');
}
$pdo = new PDO(
    'mysql:host='.($_ENV['DB_HOST'] ?? '127.0.0.1').';port='.($_ENV['DB_PORT'] ?? '3306').';charset=utf8mb4',
    $_ENV['DB_USERNAME'] ?? 'root',
    $_ENV['DB_PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$pdo->exec('CREATE DATABASE IF NOT EXISTS `rmc-controller` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
echo "Database rmc-controller tersedia.\n";

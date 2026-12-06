<?php

declare(strict_types=1);

use App\Core\Env;

$base = dirname(__DIR__);

return [
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG'),

    // Set when the API is served from a sub-folder, e.g. "/api" on shared hosting.
    'base_path' => Env::get('APP_BASE_PATH', ''),

    // Shared secret: the retail website sends it in X-Client-Key with every request.
    'client_key' => Env::get('CLIENT_KEY', ''),

    // The retail website, for links in emails.
    'web' => [
        'url' => Env::get('WEB_URL', 'https://www.retail.pkapparel.com'),
    ],

    'db' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => Env::int('DB_PORT', 3306),
        'name' => Env::get('DB_NAME', 'pkapparel_retail'),
        'user' => Env::get('DB_USER', 'pkapparel_retail'),
        'password' => Env::get('DB_PASSWORD', ''),
    ],

    'mail' => [
        // "log" writes emails to storage/logs/mail-*.log (development); "smtp" sends them.
        'driver' => Env::get('MAIL_DRIVER', 'log'),
        'host' => Env::get('MAIL_HOST', ''),
        'port' => Env::int('MAIL_PORT', 465),
        'username' => Env::get('MAIL_USERNAME', ''),
        'password' => Env::get('MAIL_PASSWORD', ''),
        'encryption' => Env::get('MAIL_ENCRYPTION', 'ssl'),
        // The shop's emails come from its own mailbox, retail@pkapparel.com (owner decision 2026-12-06).
        'from_address' => Env::get('MAIL_FROM_ADDRESS', 'retail@pkapparel.com'),
        'from_name' => Env::get('MAIL_FROM_NAME', 'PK Apparel'),
    ],

    'paths' => [
        'storage' => $base . '/storage',
        'templates' => $base . '/templates',
        // Product photos (App\Services\ImageStore); the website serves them on its own domain at /uploads/…
        'uploads' => $base . '/public/uploads',
    ],
];

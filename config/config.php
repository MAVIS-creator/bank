<?php

declare(strict_types=1);

use CampusCart\Core\Env;

$rootDir = dirname(__DIR__);
Env::load($rootDir . '/.env');

return [
    'app' => [
        'env' => Env::get('APP_ENV', 'local'),
        'debug' => Env::bool('APP_DEBUG', false),
        'timezone' => Env::get('APP_TIMEZONE', 'UTC'),
        'root_dir' => $rootDir,
        'public_dir' => $rootDir . '/public',
        'uploads_dir' => $rootDir . '/public/uploads/products',
    ],
    'db' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => Env::int('DB_PORT', 3306),
        'name' => Env::get('DB_NAME', 'campuscart'),
        'user' => Env::get('DB_USER', 'root'),
        'pass' => Env::get('DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
    'wallet' => [
        'initial_kobo' => Env::int('INITIAL_WALLET_KOBO', 5000000),
        'max_topup_kobo' => Env::int('MAX_TOPUP_KOBO', 50000000),
        'currency' => 'NGN',
    ],
    'inventory' => [
        'low_stock_threshold' => Env::int('LOW_STOCK_THRESHOLD', 3),
    ],
    'security' => [
        'session_name' => Env::get('SESSION_NAME', 'CAMPUSCART_SID'),
        'login_max_attempts_email' => Env::int('LOGIN_MAX_ATTEMPTS_EMAIL', 5),
        'login_max_attempts_ip' => Env::int('LOGIN_MAX_ATTEMPTS_IP', 15),
        'login_window_minutes' => Env::int('LOGIN_WINDOW_MINUTES', 15),
    ],
];

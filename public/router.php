<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in development server:
 *   PHP_CLI_SERVER_WORKERS=8 php -S 0.0.0.0:8080 -t public public/router.php
 */

$uriPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

// Route /api/v1/* to the API front controller
if (preg_match('#^/api/v1(/.*)?$#', $uriPath)) {
    require __DIR__ . '/api/index.php';
    return true;
}

// Block direct access to dotfiles
if (preg_match('#/\.#', $uriPath)) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}

// Serve existing static files inside public/
$file = realpath(__DIR__ . $uriPath);
if ($file !== false && str_starts_with($file, realpath(__DIR__) . DIRECTORY_SEPARATOR) && is_file($file)) {
    return false;
}

// Default to index.html for root
if ($uriPath === '/' || $uriPath === '') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    return true;
}

http_response_code(404);
echo 'Not Found';
return true;

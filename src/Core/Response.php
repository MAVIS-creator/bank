<?php

declare(strict_types=1);

namespace CampusCart\Core;

final class Response
{
    public static function sendSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }

    public static function success(mixed $data, int $status = 200): never
    {
        self::sendSecurityHeaders();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function noContent(): never
    {
        self::sendSecurityHeaders();
        http_response_code(204);
        exit;
    }

    public static function rawJson(int $status, string $jsonBody): never
    {
        self::sendSecurityHeaders();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo $jsonBody;
        exit;
    }

    /**
     * @param array<string, mixed>|null $details
     */
    public static function error(
        int $status,
        string $code,
        string $message,
        ?array $details = null
    ): never {
        self::sendSecurityHeaders();
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');

        $error = [
            'code' => $code,
            'message' => $message,
        ];
        if ($details !== null && $details !== []) {
            $error['details'] = $details;
        }

        echo json_encode(['error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

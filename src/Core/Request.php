<?php

declare(strict_types=1);

namespace CampusCart\Core;

final class Request
{
    public readonly string $method;
    public readonly string $path;
    /** @var array<string, mixed> */
    public readonly array $query;
    /** @var array<string, mixed> */
    public readonly array $body;
    /** @var array<string, string> */
    public readonly array $headers;
    public readonly string $ip;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function __construct(
        string $method,
        string $path,
        array $query,
        array $body,
        array $headers,
        string $ip
    ) {
        $this->method = $method;
        $this->path = $path;
        $this->query = $query;
        $this->body = $body;
        $this->headers = $headers;
        $this->ip = $ip;
    }

    public static function capture(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $uriPath = (string) (parse_url($rawUri, PHP_URL_PATH) ?: '/');

        // Extract normalized route path starting after /api/v1 (or /api/index.php/v1)
        $path = '/';
        if (preg_match('#/api/(?:index\.php/)?v1(?:/(.*))?$#', $uriPath, $m)) {
            $path = '/' . ltrim($m[1] ?? '', '/');
        } elseif (!empty($_SERVER['PATH_INFO'])) {
            $info = (string) $_SERVER['PATH_INFO'];
            $info = preg_replace('#^/v1(?=/|$)#', '', $info) ?? $info;
            $path = '/' . ltrim($info, '/');
        }

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = trim((string) $value);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = trim((string) $value);
            }
        }

        $body = [];
        $contentType = strtolower($headers['content-type'] ?? '');
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            if (str_contains($contentType, 'multipart/form-data') || str_contains($contentType, 'application/x-www-form-urlencoded')) {
                $body = $_POST;
            } else {
                $raw = file_get_contents('php://input');
                if ($raw !== false && trim($raw) !== '') {
                    $decoded = json_decode($raw, true);
                    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                        throw new ApiException(400, 'MALFORMED_JSON', 'Request body must be a valid JSON object.');
                    }
                    $body = $decoded;
                }
            }
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return new self($method, $path, $_GET, $body, $headers, $ip);
    }

    public function header(string $name): ?string
    {
        $key = strtolower($name);
        return $this->headers[$key] ?? null;
    }

    public function queryString(string $key, string $default = ''): string
    {
        $val = $this->query[$key] ?? $default;
        return is_scalar($val) ? trim((string) $val) : $default;
    }

    public function queryInt(string $key, int $default): int
    {
        $val = $this->query[$key] ?? null;
        if ($val === null || $val === '') {
            return $default;
        }
        return filter_var($val, FILTER_VALIDATE_INT) !== false ? (int) $val : $default;
    }
}

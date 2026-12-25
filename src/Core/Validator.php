<?php

declare(strict_types=1);

namespace CampusCart\Core;

final class Validator
{
    public static function requireString(
        array $data,
        string $field,
        int $minLen = 1,
        int $maxLen = 255
    ): string {
        if (!array_key_exists($field, $data) || !is_scalar($data[$field])) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' is required.", ['field' => $field]);
        }
        $value = trim((string) $data[$field]);
        $len = mb_strlen($value, 'UTF-8');
        if ($len < $minLen || $len > $maxLen) {
            throw new ApiException(
                422,
                'VALIDATION_ERROR',
                "Field '{$field}' must be between {$minLen} and {$maxLen} characters.",
                ['field' => $field]
            );
        }
        return $value;
    }

    public static function requireEmail(array $data, string $field = 'email'): string
    {
        $email = strtolower(self::requireString($data, $field, 5, 190));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Please enter a valid email address.', ['field' => $field]);
        }
        return $email;
    }

    public static function requirePassword(array $data, string $field = 'password', int $minLen = 8): string
    {
        if (!array_key_exists($field, $data) || !is_string($data[$field])) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' is required.", ['field' => $field]);
        }
        $password = $data[$field];
        $len = strlen($password);
        if ($len < $minLen || $len > 128) {
            throw new ApiException(
                422,
                'VALIDATION_ERROR',
                "Password must be between {$minLen} and 128 characters.",
                ['field' => $field]
            );
        }
        return $password;
    }

    public static function requirePin(array $data, string $field = 'pin'): string
    {
        if (!array_key_exists($field, $data) || !is_scalar($data[$field])) {
            throw new ApiException(422, 'PIN_REQUIRED', 'A 4-digit Transaction PIN is required.', ['field' => $field]);
        }
        $pin = trim((string) $data[$field]);
        if (!preg_match('/^\d{4}$/', $pin)) {
            throw new ApiException(422, 'INVALID_PIN_FORMAT', 'Transaction PIN must be exactly 4 numeric digits (0-9).', ['field' => $field]);
        }
        return $pin;
    }

    public static function requirePositiveInt(
        array $data,
        string $field,
        int $max = 100000000
    ): int {
        if (!array_key_exists($field, $data) || is_bool($data[$field])) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be a positive integer.", ['field' => $field]);
        }
        $raw = $data[$field];
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', $raw))) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be a positive integer.", ['field' => $field]);
        }
        $val = (int) $raw;
        if ($val < 1 || $val > $max) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be between 1 and {$max}.", ['field' => $field]);
        }
        return $val;
    }

    public static function requireNonNegativeInt(
        array $data,
        string $field,
        int $max = 100000000
    ): int {
        if (!array_key_exists($field, $data) || is_bool($data[$field])) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be a non-negative integer.", ['field' => $field]);
        }
        $raw = $data[$field];
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', $raw))) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be a non-negative integer.", ['field' => $field]);
        }
        $val = (int) $raw;
        if ($val < 0 || $val > $max) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be between 0 and {$max}.", ['field' => $field]);
        }
        return $val;
    }

    public static function requireSignedInt(
        array $data,
        string $field,
        int $min = -100000,
        int $max = 100000
    ): int {
        if (!array_key_exists($field, $data) || is_bool($data[$field])) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be an integer.", ['field' => $field]);
        }
        $raw = $data[$field];
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^-?\d+$/', $raw))) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be an integer.", ['field' => $field]);
        }
        $val = (int) $raw;
        if ($val < $min || $val > $max) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Field '{$field}' must be between {$min} and {$max}.", ['field' => $field]);
        }
        return $val;
    }

    /**
     * Rejects client-supplied price, total, or balance tampering on cart/checkout requests.
     *
     * @param array<string, mixed> $body
     */
    public static function forbidClientPricingFields(array $body): void
    {
        $forbidden = ['price', 'price_kobo', 'unit_price_kobo', 'total', 'total_kobo', 'amount_kobo', 'balance', 'balance_kobo', 'discount_kobo'];
        foreach ($forbidden as $field) {
            if (array_key_exists($field, $body)) {
                throw new ApiException(
                    422,
                    'CLIENT_PRICING_FORBIDDEN',
                    "Client-supplied monetary field '{$field}' is not accepted. Prices and totals are calculated strictly on the server.",
                    ['field' => $field]
                );
            }
        }
    }

    /**
     * @return array{page: int, limit: int, offset: int}
     */
    public static function pagination(Request $request, int $defaultLimit = 20, int $maxLimit = 100): array
    {
        $page = max(1, $request->queryInt('page', 1));
        $limit = $request->queryInt('limit', $defaultLimit);
        $limit = max(1, min($maxLimit, $limit));
        $offset = ($page - 1) * $limit;

        return [
            'page' => $page,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    public static function positiveIdParam(array $params, string $name = 'id'): int
    {
        $raw = (string) ($params[$name] ?? '');
        if (!preg_match('/^\d+$/', $raw) || (int) $raw <= 0) {
            throw new ApiException(400, 'INVALID_ID', "Invalid resource identifier '{$name}'.");
        }
        return (int) $raw;
    }
}

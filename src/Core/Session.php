<?php

declare(strict_types=1);

namespace CampusCart\Core;

final class Session
{
    private static bool $configured = false;

    public static function start(string $sessionName = 'CAMPUSCART_SID'): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (!self::$configured) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_trans_sid', '0');

            $isHttps = (
                (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
                || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443)
            );

            session_name($sessionName);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            self::$configured = true;
        }

        session_start();

        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
            $_SESSION['cart'] = [];
        }
        if (!isset($_SESSION['cart_revision']) || !is_int($_SESSION['cart_revision'])) {
            $_SESSION['cart_revision'] = 1;
        }
    }

    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?: '',
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }

        session_destroy();
    }

    public static function csrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function rotateCsrfToken(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $expected = self::csrfToken();
        return hash_equals($expected, $token);
    }

    public static function userId(): ?int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        $id = $_SESSION['user_id'] ?? null;
        return is_int($id) && $id > 0 ? $id : null;
    }

    public static function setUser(int $userId, string $role): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        $_SESSION['user_id'] = $userId;
        $_SESSION['user_role'] = $role;
    }

    /**
     * @return array<int, int> Map of product_id => quantity
     */
    public static function getCart(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        $clean = [];
        foreach ($_SESSION['cart'] ?? [] as $productId => $qty) {
            $pid = (int) $productId;
            $q = (int) $qty;
            if ($pid > 0 && $q > 0) {
                $clean[$pid] = $q;
            }
        }
        return $clean;
    }

    /**
     * @param array<int, int> $cart
     */
    public static function setCart(array $cart): int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        $clean = [];
        foreach ($cart as $productId => $qty) {
            $pid = (int) $productId;
            $q = (int) $qty;
            if ($pid > 0 && $q > 0) {
                $clean[$pid] = $q;
            }
        }
        $_SESSION['cart'] = $clean;
        $_SESSION['cart_revision'] = ((int) ($_SESSION['cart_revision'] ?? 1)) + 1;
        return $_SESSION['cart_revision'];
    }

    public static function cartRevision(): int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }
        return (int) ($_SESSION['cart_revision'] ?? 1);
    }
}

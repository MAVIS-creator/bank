<?php

declare(strict_types=1);

namespace CampusCart\Middleware;

use CampusCart\Core\ApiException;
use CampusCart\Core\Database;
use CampusCart\Core\Request;
use CampusCart\Core\Session;
use PDO;

final class AuthMiddleware
{
    public static function requireCsrf(Request $request): void
    {
        $token = $request->header('x-csrf-token');
        if ($token === null && isset($request->body['_csrf']) && is_string($request->body['_csrf'])) {
            $token = $request->body['_csrf'];
        }
        if (!Session::verifyCsrf($token)) {
            throw new ApiException(403, 'CSRF_INVALID', 'Invalid or missing CSRF token. Refresh the page and try again.');
        }
    }

    /**
     * Fetches the currently authenticated user directly from the database so
     * role and active status are always authoritative.
     *
     * @return array{id: int, name: string, email: string, role: string, created_at: string}
     */
    public static function requireAuth(PDO $pdo): array
    {
        $user = self::currentUser($pdo);
        if ($user === null) {
            throw new ApiException(401, 'UNAUTHENTICATED', 'Authentication is required to access this resource.');
        }
        return $user;
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, created_at: string}|null
     */
    public static function currentUser(PDO $pdo): ?array
    {
        $userId = Session::userId();
        if ($userId === null) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT id, name, email, role, is_active, created_at FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();

        if (!$row || (int) $row['is_active'] !== 1) {
            unset($_SESSION['user_id'], $_SESSION['user_role']);
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'created_at' => (string) Database::toIsoUtc((string) $row['created_at']),
        ];
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, created_at: string}
     */
    public static function requireCustomer(PDO $pdo): array
    {
        $user = self::requireAuth($pdo);
        if ($user['role'] !== 'customer') {
            throw new ApiException(403, 'FORBIDDEN', 'Customer account required for this action.');
        }
        return $user;
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, created_at: string}
     */
    public static function requireAdmin(PDO $pdo): array
    {
        $user = self::requireAuth($pdo);
        if ($user['role'] !== 'admin') {
            throw new ApiException(403, 'FORBIDDEN', 'Administrator privileges are required for this action.');
        }
        return $user;
    }
}

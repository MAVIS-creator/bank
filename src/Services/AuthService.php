<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\AuditLogger;
use CampusCart\Core\Database;
use CampusCart\Core\Session;
use PDO;

final class AuthService
{
    private const DUMMY_BCRYPT = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function register(
        string $name,
        string $email,
        string $password,
        string $ip,
        ?string $pin = null
    ): array {
        $initialKobo = (int) ($this->config['wallet']['initial_kobo'] ?? 5000000);
        $currency = (string) ($this->config['wallet']['currency'] ?? 'NGN');
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $pinHash = ($pin !== null && $pin !== '') ? password_hash($pin, PASSWORD_DEFAULT) : null;

        $existingStmt = $this->pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $existingStmt->execute([$email]);
        if ($existingStmt->fetch()) {
            throw new ApiException(409, 'EMAIL_TAKEN', 'An account with this email address already exists.');
        }

        try {
            $result = Database::transaction($this->pdo, function (PDO $pdo) use ($name, $email, $passwordHash, $pinHash, $initialKobo, $currency, $ip): array {
                $userStmt = $pdo->prepare(
                    'INSERT INTO users (name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)'
                );
                $userStmt->execute([$name, $email, $passwordHash, 'customer']);
                $userId = (int) $pdo->lastInsertId();

                $accountNumber = sprintf('2026%06d', $userId);
                $walletStmt = $pdo->prepare(
                    'INSERT INTO wallets (user_id, account_number, balance_kobo, pin_hash, currency) VALUES (?, ?, ?, ?, ?)'
                );
                $walletStmt->execute([$userId, $accountNumber, $initialKobo, $pinHash, $currency]);
                $walletId = (int) $pdo->lastInsertId();

                $ref = sprintf('CC-INIT-%010d', $userId);
                $txStmt = $pdo->prepare(
                    'INSERT INTO wallet_transactions
                        (wallet_id, user_id, order_id, reference, type, category, amount_kobo, balance_after_kobo, description)
                     VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)'
                );
                $txStmt->execute([
                    $walletId,
                    $userId,
                    $ref,
                    'credit',
                    'initial_credit',
                    $initialKobo,
                    $initialKobo,
                    'Initial simulated CampusCart wallet credit',
                ]);

                AuditLogger::log(
                    $pdo,
                    $userId,
                    'user_registered',
                    'user',
                    $userId,
                    [
                        'email' => $email,
                        'initial_wallet_kobo' => $initialKobo,
                        'account_number' => $accountNumber,
                        'has_pin' => $pinHash !== null,
                    ],
                    $ip
                );

                $createdStmt = $pdo->prepare('SELECT created_at FROM users WHERE id = ?');
                $createdStmt->execute([$userId]);
                $createdAt = (string) ($createdStmt->fetchColumn() ?: gmdate('Y-m-d H:i:s'));

                return [
                    'user' => [
                        'id' => $userId,
                        'name' => $name,
                        'email' => $email,
                        'role' => 'customer',
                        'created_at' => (string) Database::toIsoUtc($createdAt),
                    ],
                    'wallet' => [
                        'id' => $walletId,
                        'account_number' => $accountNumber,
                        'balance_kobo' => $initialKobo,
                        'has_pin' => $pinHash !== null,
                        'currency' => $currency,
                    ],
                ];
            });
        } catch (\PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                throw new ApiException(409, 'EMAIL_TAKEN', 'An account with this email address already exists.');
            }
            throw $e;
        }

        // Preserve any guest cart in the session while regenerating ID and rotating CSRF token
        Session::regenerate();
        Session::setUser($result['user']['id'], $result['user']['role']);
        $csrf = Session::rotateCsrfToken();

        return [
            'user' => $result['user'],
            'wallet' => $result['wallet'],
            'csrf_token' => $csrf,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function login(string $email, string $password, string $ip): array
    {
        $this->enforceLoginRateLimit($email, $ip);

        $stmt = $this->pdo->prepare(
            'SELECT id, name, email, password_hash, role, is_active, created_at FROM users WHERE email = ? LIMIT 1'
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        $hash = $row ? (string) $row['password_hash'] : self::DUMMY_BCRYPT;
        $validPassword = password_verify($password, $hash);

        if (!$row || !$validPassword || (int) $row['is_active'] !== 1) {
            $this->recordLoginAttempt($email, $ip, false);
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Invalid email or password.');
        }

        $this->recordLoginAttempt($email, $ip, true);

        $userId = (int) $row['id'];
        $role = (string) $row['role'];

        // Preserve guest cart across session regeneration
        Session::regenerate();
        Session::setUser($userId, $role);
        $csrf = Session::rotateCsrfToken();

        AuditLogger::log($this->pdo, $userId, 'user_logged_in', 'user', $userId, ['role' => $role], $ip);

        return [
            'user' => [
                'id' => $userId,
                'name' => (string) $row['name'],
                'email' => (string) $row['email'],
                'role' => $role,
                'created_at' => (string) Database::toIsoUtc((string) $row['created_at']),
            ],
            'csrf_token' => $csrf,
        ];
    }

    public function logout(?int $userId, string $ip): void
    {
        if ($userId !== null) {
            AuditLogger::log($this->pdo, $userId, 'user_logged_out', 'user', $userId, null, $ip);
        }
        Session::destroy();
    }

    /**
     * @return array<string, mixed>
     */
    public function updateProfile(
        int $userId,
        string $name,
        ?string $currentPassword,
        ?string $newPassword,
        string $ip
    ): array {
        $stmt = $this->pdo->prepare('SELECT id, name, email, password_hash, role, created_at FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(404, 'USER_NOT_FOUND', 'User account not found.');
        }

        $passwordChanged = false;
        if ($newPassword !== null && $newPassword !== '') {
            if ($currentPassword === null || !password_verify($currentPassword, (string) $row['password_hash'])) {
                throw new ApiException(422, 'INVALID_CURRENT_PASSWORD', 'Current password is incorrect.', ['field' => 'current_password']);
            }
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd = $this->pdo->prepare('UPDATE users SET name = ?, password_hash = ? WHERE id = ?');
            $upd->execute([$name, $newHash, $userId]);
            $passwordChanged = true;
        } else {
            $upd = $this->pdo->prepare('UPDATE users SET name = ? WHERE id = ?');
            $upd->execute([$name, $userId]);
        }

        AuditLogger::log(
            $this->pdo,
            $userId,
            'profile_updated',
            'user',
            $userId,
            ['password_changed' => $passwordChanged],
            $ip
        );

        return [
            'id' => $userId,
            'name' => $name,
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'created_at' => (string) Database::toIsoUtc((string) $row['created_at']),
        ];
    }

    private function enforceLoginRateLimit(string $email, string $ip): void
    {
        $maxEmail = (int) ($this->config['security']['login_max_attempts_email'] ?? 5);
        $maxIp = (int) ($this->config['security']['login_max_attempts_ip'] ?? 15);
        $windowMinutes = (int) ($this->config['security']['login_window_minutes'] ?? 15);

        $cutoff = gmdate('Y-m-d H:i:s', time() - ($windowMinutes * 60));

        $emailStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND succeeded = 0 AND attempted_at >= ?'
        );
        $emailStmt->execute([$email, $cutoff]);
        $emailFails = (int) $emailStmt->fetchColumn();

        $ipStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND succeeded = 0 AND attempted_at >= ?'
        );
        $ipStmt->execute([$ip, $cutoff]);
        $ipFails = (int) $ipStmt->fetchColumn();

        if ($emailFails >= $maxEmail || $ipFails >= $maxIp) {
            throw new ApiException(
                429,
                'RATE_LIMITED',
                "Too many failed login attempts. Please try again after {$windowMinutes} minutes."
            );
        }
    }

    private function recordLoginAttempt(string $email, string $ip, bool $succeeded): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO login_attempts (ip_address, email, succeeded) VALUES (?, ?, ?)'
        );
        $stmt->execute([$ip, $email, $succeeded ? 1 : 0]);
    }
}

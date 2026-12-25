<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\AuditLogger;
use CampusCart\Core\Database;
use PDO;

final class WalletService
{
    private const MAX_PIN_ATTEMPTS = 5;
    private const PIN_LOCK_MINUTES = 10;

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
    public function getWallet(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, account_number, balance_kobo, pin_hash, pin_failed_attempts,
                    pin_locked_until, currency, created_at, updated_at
             FROM wallets
             WHERE user_id = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new ApiException(404, 'WALLET_NOT_FOUND', 'Simulated wallet not found for this account.');
        }

        // Balance reconciliation check against immutable ledger
        $sumStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN type = 'credit' THEN CAST(amount_kobo AS SIGNED) ELSE -CAST(amount_kobo AS SIGNED) END), 0)
             FROM wallet_transactions
             WHERE wallet_id = ?"
        );
        $sumStmt->execute([(int) $row['id']]);
        $ledgerBalance = (int) $sumStmt->fetchColumn();
        $balanceKobo = (int) $row['balance_kobo'];

        $lockedUntil = $row['pin_locked_until'] !== null ? (string) $row['pin_locked_until'] : null;
        $isLocked = $lockedUntil !== null && strtotime($lockedUntil . ' UTC') > time();

        return [
            'id' => (int) $row['id'],
            'account_number' => (string) $row['account_number'],
            'balance_kobo' => $balanceKobo,
            'ledger_balance_kobo' => $ledgerBalance,
            'reconciled' => $balanceKobo === $ledgerBalance,
            'has_pin' => $row['pin_hash'] !== null && $row['pin_hash'] !== '',
            'pin_locked' => $isLocked,
            'pin_locked_until' => $isLocked ? Database::toIsoUtc($lockedUntil) : null,
            'currency' => (string) $row['currency'],
            'created_at' => Database::toIsoUtc((string) $row['created_at']),
            'updated_at' => Database::toIsoUtc((string) $row['updated_at']),
        ];
    }

    /**
     * Sets a 4-digit Transaction PIN (first time) or updates it (requires current PIN or account password).
     *
     * @return array<string, mixed>
     */
    public function setPin(
        int $userId,
        string $newPin,
        ?string $currentPin,
        ?string $accountPassword,
        string $ip
    ): array {
        $stmt = $this->pdo->prepare(
            'SELECT w.id, w.pin_hash, u.password_hash
             FROM wallets w
             INNER JOIN users u ON u.id = w.user_id
             WHERE w.user_id = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(404, 'WALLET_NOT_FOUND', 'Customer wallet not found.');
        }

        $hadPin = $row['pin_hash'] !== null && $row['pin_hash'] !== '';
        if ($hadPin) {
            $verified = false;
            if ($currentPin !== null && $currentPin !== '') {
                $verified = password_verify($currentPin, (string) $row['pin_hash']);
            } elseif ($accountPassword !== null && $accountPassword !== '') {
                $verified = password_verify($accountPassword, (string) $row['password_hash']);
            } else {
                throw new ApiException(
                    422,
                    'CURRENT_VERIFICATION_REQUIRED',
                    'Provide your current 4-digit PIN or account password to change your Transaction PIN.'
                );
            }

            if (!$verified) {
                throw new ApiException(403, 'INVALID_VERIFICATION', 'Current PIN or account password is incorrect.');
            }
        }

        $newHash = password_hash($newPin, PASSWORD_DEFAULT);
        $upd = $this->pdo->prepare(
            'UPDATE wallets SET pin_hash = ?, pin_failed_attempts = 0, pin_locked_until = NULL WHERE id = ?'
        );
        $upd->execute([$newHash, (int) $row['id']]);

        AuditLogger::log(
            $this->pdo,
            $userId,
            $hadPin ? 'wallet_pin_changed' : 'wallet_pin_set',
            'wallet',
            (int) $row['id'],
            null,
            $ip
        );

        return $this->getWallet($userId);
    }

    /**
     * Verifies a customer's 4-digit Transaction PIN with lockout protection.
     * Must be called OUTSIDE an active DB transaction so failed-attempt increments commit durably.
     */
    public function verifyPinForUser(
        int $userId,
        ?string $pin,
        bool $mustHavePin,
        string $ip
    ): void {
        $stmt = $this->pdo->prepare(
            'SELECT id, pin_hash, pin_failed_attempts, pin_locked_until FROM wallets WHERE user_id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(404, 'WALLET_NOT_FOUND', 'Customer wallet not found.');
        }

        $walletId = (int) $row['id'];
        $pinHash = $row['pin_hash'] !== null ? (string) $row['pin_hash'] : '';
        if ($pinHash === '') {
            if ($mustHavePin) {
                throw new ApiException(
                    409,
                    'PIN_NOT_SET',
                    'Please set a 4-digit Transaction PIN in your Wallet before sending transfers.'
                );
            }
            return;
        }

        $lockedUntil = $row['pin_locked_until'] !== null ? (string) $row['pin_locked_until'] : null;
        if ($lockedUntil !== null && strtotime($lockedUntil . ' UTC') > time()) {
            throw new ApiException(
                429,
                'PIN_LOCKED',
                'Transaction PIN is temporarily locked after too many failed attempts. Please wait or reset your PIN with your account password.',
                ['locked_until' => Database::toIsoUtc($lockedUntil)]
            );
        }

        if ($pin === null || trim($pin) === '') {
            throw new ApiException(422, 'PIN_REQUIRED', 'Please enter your 4-digit Transaction PIN.', ['field' => 'pin']);
        }
        $cleanPin = trim($pin);
        if (!preg_match('/^\d{4}$/', $cleanPin)) {
            throw new ApiException(422, 'INVALID_PIN_FORMAT', 'Transaction PIN must be exactly 4 numeric digits.', ['field' => 'pin']);
        }

        if (!password_verify($cleanPin, $pinHash)) {
            $nextFails = ((int) $row['pin_failed_attempts']) + 1;
            $lockNow = $nextFails >= self::MAX_PIN_ATTEMPTS;

            if ($lockNow) {
                $lockTs = gmdate('Y-m-d H:i:s', time() + (self::PIN_LOCK_MINUTES * 60));
                $upd = $this->pdo->prepare(
                    'UPDATE wallets SET pin_failed_attempts = ?, pin_locked_until = ? WHERE id = ?'
                );
                $upd->execute([$nextFails, $lockTs, $walletId]);

                AuditLogger::log($this->pdo, $userId, 'wallet_pin_locked', 'wallet', $walletId, [
                    'attempts' => $nextFails,
                ], $ip);

                throw new ApiException(
                    429,
                    'PIN_LOCKED',
                    'Too many incorrect Transaction PIN attempts. PIN locked for ' . self::PIN_LOCK_MINUTES . ' minutes.',
                    ['locked_until' => Database::toIsoUtc($lockTs)]
                );
            }

            $upd = $this->pdo->prepare('UPDATE wallets SET pin_failed_attempts = ? WHERE id = ?');
            $upd->execute([$nextFails, $walletId]);

            $remaining = self::MAX_PIN_ATTEMPTS - $nextFails;
            AuditLogger::log($this->pdo, $userId, 'wallet_pin_failed', 'wallet', $walletId, [
                'attempts' => $nextFails,
                'remaining' => $remaining,
            ], $ip);

            throw new ApiException(
                403,
                'INVALID_PIN',
                "Incorrect Transaction PIN. {$remaining} attempt(s) remaining.",
                ['remaining_attempts' => $remaining]
            );
        }

        if ((int) $row['pin_failed_attempts'] > 0 || $lockedUntil !== null) {
            $reset = $this->pdo->prepare(
                'UPDATE wallets SET pin_failed_attempts = 0, pin_locked_until = NULL WHERE id = ?'
            );
            $reset->execute([$walletId]);
        }
    }

    /**
     * Looks up a recipient customer by 10-digit account number or email for transfer confirmation.
     *
     * @return array<string, mixed>
     */
    public function lookupRecipient(int $senderUserId, string $identifier): array
    {
        $recipient = $this->resolveRecipient($senderUserId, $identifier);
        return [
            'name' => $recipient['name'],
            'account_number' => $recipient['account_number'],
        ];
    }

    /**
     * Atomic, idempotent, deadlock-free User-to-User (P2P) simulated wallet transfer.
     * Locks sender and recipient wallets in strictly ascending wallet_id order (ORDER BY id ASC FOR UPDATE)
     * so simultaneous A->B and B->A transfers can never deadlock.
     *
     * @return array{replayed: bool, http_status: int, raw_json: string}
     */
    public function transfer(
        int $senderUserId,
        string $recipientIdentifier,
        int $amountKobo,
        ?string $pin,
        string $note,
        string $idempotencyKey,
        string $ip
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 100 || !preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey)) {
            throw new ApiException(
                422,
                'INVALID_IDEMPOTENCY_KEY',
                'A valid Idempotency-Key header (8-100 characters) is required for wallet transfers.'
            );
        }

        $maxTransfer = (int) ($this->config['wallet']['max_topup_kobo'] ?? 50000000);
        if ($amountKobo < 100 || $amountKobo > $maxTransfer) {
            throw new ApiException(
                422,
                'INVALID_TRANSFER_AMOUNT',
                'Transfer amount must be between NGN 1.00 and NGN ' . number_format($maxTransfer / 100, 2) . '.'
            );
        }

        $cleanNote = mb_substr(trim($note), 0, 160, 'UTF-8');
        $recipient = $this->resolveRecipient($senderUserId, $recipientIdentifier);

        $senderStmt = $this->pdo->prepare(
            'SELECT w.id AS wallet_id, w.account_number, u.name
             FROM wallets w
             INNER JOIN users u ON u.id = w.user_id
             WHERE w.user_id = ?
             LIMIT 1'
        );
        $senderStmt->execute([$senderUserId]);
        $senderMeta = $senderStmt->fetch();
        if (!$senderMeta) {
            throw new ApiException(404, 'WALLET_NOT_FOUND', 'Sender wallet not found.');
        }

        $senderWalletId = (int) $senderMeta['wallet_id'];
        $recipientWalletId = $recipient['wallet_id'];
        $requestHash = hash('sha256', (string) json_encode([
            'recipient_wallet_id' => $recipientWalletId,
            'amount_kobo' => $amountKobo,
            'note' => $cleanNote,
        ]));

        // Fast-path idempotency replay check before verifying PIN (network retry safety)
        $preIdem = $this->pdo->prepare(
            'SELECT request_hash, response_json FROM wallet_transfers WHERE sender_user_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $preIdem->execute([$senderUserId, $idempotencyKey]);
        $existingFast = $preIdem->fetch();
        if ($existingFast) {
            if (!hash_equals((string) $existingFast['request_hash'], $requestHash)) {
                throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'This Idempotency-Key was already used for a different transfer.');
            }
            return [
                'replayed' => true,
                'http_status' => 201,
                'raw_json' => (string) $existingFast['response_json'],
            ];
        }

        // Verify 4-digit Transaction PIN outside DB transaction so failed attempts persist durably
        $this->verifyPinForUser($senderUserId, $pin, true, $ip);

        return Database::transaction($this->pdo, function (PDO $pdo) use (
            $senderUserId,
            $senderWalletId,
            $senderMeta,
            $recipient,
            $recipientWalletId,
            $amountKobo,
            $cleanNote,
            $idempotencyKey,
            $requestHash,
            $ip
        ): array {
            // Lock both wallets in strictly ascending ID order -> deadlock-free even under simultaneous A<->B transfers!
            $lockIds = [$senderWalletId, $recipientWalletId];
            sort($lockIds, SORT_NUMERIC);

            $lockStmt = $pdo->prepare(
                'SELECT id, user_id, account_number, balance_kobo
                 FROM wallets
                 WHERE id IN (?, ?)
                 ORDER BY id ASC
                 FOR UPDATE'
            );
            $lockStmt->execute([$lockIds[0], $lockIds[1]]);
            $locked = [];
            foreach ($lockStmt->fetchAll() as $w) {
                $locked[(int) $w['id']] = $w;
            }

            if (!isset($locked[$senderWalletId], $locked[$recipientWalletId])) {
                throw new ApiException(404, 'WALLET_NOT_FOUND', 'Wallet account not found.');
            }

            // Re-check idempotency inside lock (handles parallel double-clicks cleanly)
            $idemStmt = $pdo->prepare(
                'SELECT request_hash, response_json
                 FROM wallet_transfers
                 WHERE sender_user_id = ? AND idempotency_key = ?
                 FOR UPDATE'
            );
            $idemStmt->execute([$senderUserId, $idempotencyKey]);
            $existing = $idemStmt->fetch();
            if ($existing) {
                if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                    throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'This Idempotency-Key was already used for a different transfer.');
                }
                return [
                    'replayed' => true,
                    'http_status' => 201,
                    'raw_json' => (string) $existing['response_json'],
                ];
            }

            $senderBalance = (int) $locked[$senderWalletId]['balance_kobo'];
            $recipientBalance = (int) $locked[$recipientWalletId]['balance_kobo'];

            if ($senderBalance < $amountKobo) {
                throw new ApiException(
                    409,
                    'INSUFFICIENT_FUNDS',
                    'Insufficient simulated wallet balance for this transfer.',
                    ['required_kobo' => $amountKobo, 'balance_kobo' => $senderBalance]
                );
            }

            // Conditional debit sender
            $debitStmt = $pdo->prepare(
                'UPDATE wallets SET balance_kobo = balance_kobo - ? WHERE id = ? AND balance_kobo >= ?'
            );
            $debitStmt->execute([$amountKobo, $senderWalletId, $amountKobo]);
            if ($debitStmt->rowCount() !== 1) {
                throw new ApiException(409, 'INSUFFICIENT_FUNDS', 'Insufficient simulated wallet balance for this transfer.');
            }

            // Credit recipient
            $creditStmt = $pdo->prepare('UPDATE wallets SET balance_kobo = balance_kobo + ? WHERE id = ?');
            $creditStmt->execute([$amountKobo, $recipientWalletId]);

            $senderNewBalance = $senderBalance - $amountKobo;
            $recipientNewBalance = $recipientBalance + $amountKobo;

            $ref = 'CC-TRF-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $noteSuffix = $cleanNote !== '' ? " — {$cleanNote}" : '';

            $txStmt = $pdo->prepare(
                'INSERT INTO wallet_transactions
                    (wallet_id, user_id, order_id, reference, type, category, amount_kobo, balance_after_kobo, description)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)'
            );

            // Sender debit ledger entry
            $txStmt->execute([
                $senderWalletId,
                $senderUserId,
                "{$ref}-OUT",
                'debit',
                'transfer_out',
                $amountKobo,
                $senderNewBalance,
                "Transfer to {$recipient['name']} ({$recipient['account_number']}){$noteSuffix}",
            ]);

            // Recipient credit ledger entry
            $txStmt->execute([
                $recipientWalletId,
                $recipient['user_id'],
                "{$ref}-IN",
                'credit',
                'transfer_in',
                $amountKobo,
                $recipientNewBalance,
                "Transfer from {$senderMeta['name']} ({$senderMeta['account_number']}){$noteSuffix}",
            ]);

            $createdAt = gmdate('Y-m-d\TH:i:s\Z');
            $payload = [
                'data' => [
                    'reference' => $ref,
                    'amount_kobo' => $amountKobo,
                    'balance_kobo' => $senderNewBalance,
                    'recipient' => [
                        'name' => $recipient['name'],
                        'account_number' => $recipient['account_number'],
                    ],
                    'note' => $cleanNote,
                    'created_at' => $createdAt,
                ],
            ];
            $rawJson = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $trfStmt = $pdo->prepare(
                'INSERT INTO wallet_transfers
                    (reference, sender_user_id, sender_wallet_id, recipient_user_id, recipient_wallet_id,
                     amount_kobo, note, idempotency_key, request_hash, response_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $trfStmt->execute([
                $ref,
                $senderUserId,
                $senderWalletId,
                $recipient['user_id'],
                $recipientWalletId,
                $amountKobo,
                $cleanNote !== '' ? $cleanNote : null,
                $idempotencyKey,
                $requestHash,
                $rawJson,
            ]);
            $transferId = (int) $pdo->lastInsertId();

            // Inject transfer_id into stored response JSON
            $payload['data']['transfer_id'] = $transferId;
            $rawJson = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $updJson = $pdo->prepare('UPDATE wallet_transfers SET response_json = ? WHERE id = ?');
            $updJson->execute([$rawJson, $transferId]);

            AuditLogger::log($pdo, $senderUserId, 'wallet_transfer', 'wallet_transfer', $transferId, [
                'reference' => $ref,
                'recipient_user_id' => $recipient['user_id'],
                'recipient_account' => $recipient['account_number'],
                'amount_kobo' => $amountKobo,
            ], $ip);

            return [
                'replayed' => false,
                'http_status' => 201,
                'raw_json' => $rawJson,
            ];
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    public function getTransfers(int $userId, int $page, int $limit): array
    {
        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM wallet_transfers WHERE sender_user_id = ? OR recipient_user_id = ?'
        );
        $countStmt->execute([$userId, $userId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.reference, t.sender_user_id, t.recipient_user_id, t.amount_kobo, t.note, t.created_at,
                    su.name AS sender_name, sw.account_number AS sender_account,
                    ru.name AS recipient_name, rw.account_number AS recipient_account
             FROM wallet_transfers t
             INNER JOIN users su ON su.id = t.sender_user_id
             INNER JOIN wallets sw ON sw.id = t.sender_wallet_id
             INNER JOIN users ru ON ru.id = t.recipient_user_id
             INNER JOIN wallets rw ON rw.id = t.recipient_wallet_id
             WHERE t.sender_user_id = ? OR t.recipient_user_id = ?
             ORDER BY t.id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $userId, PDO::PARAM_INT);
        $stmt->bindValue(3, $limit, PDO::PARAM_INT);
        $stmt->bindValue(4, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static function (array $r) use ($userId): array {
            $isSender = (int) $r['sender_user_id'] === $userId;
            return [
                'id' => (int) $r['id'],
                'reference' => (string) $r['reference'],
                'direction' => $isSender ? 'sent' : 'received',
                'counterparty_name' => $isSender ? (string) $r['recipient_name'] : (string) $r['sender_name'],
                'counterparty_account' => $isSender ? (string) $r['recipient_account'] : (string) $r['sender_account'],
                'amount_kobo' => (int) $r['amount_kobo'],
                'note' => $r['note'] !== null ? (string) $r['note'] : '',
                'created_at' => Database::toIsoUtc((string) $r['created_at']),
            ];
        }, $stmt->fetchAll());

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) max(1, (int) ceil($total / $limit)),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getTransactions(int $userId, int $page, int $limit): array
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ?');
        $countStmt->execute([$userId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            'SELECT id, wallet_id, order_id, reference, type, category, amount_kobo,
                    balance_after_kobo, description, created_at
             FROM wallet_transactions
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'order_id' => $r['order_id'] !== null ? (int) $r['order_id'] : null,
            'reference' => (string) $r['reference'],
            'type' => (string) $r['type'],
            'category' => (string) $r['category'],
            'amount_kobo' => (int) $r['amount_kobo'],
            'balance_after_kobo' => (int) $r['balance_after_kobo'],
            'description' => (string) $r['description'],
            'created_at' => Database::toIsoUtc((string) $r['created_at']),
        ], $stmt->fetchAll());

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) max(1, (int) ceil($total / $limit)),
            ],
        ];
    }

    /**
     * Simulated self-funding top-up for classroom wallet demonstration.
     *
     * @return array<string, mixed>
     */
    public function topUp(int $userId, int $amountKobo, string $ip): array
    {
        $maxTopup = (int) ($this->config['wallet']['max_topup_kobo'] ?? 50000000);
        if ($amountKobo < 10000 || $amountKobo > $maxTopup) {
            throw new ApiException(
                422,
                'INVALID_TOPUP_AMOUNT',
                'Simulated top-up amount must be between NGN 100.00 and NGN ' . number_format($maxTopup / 100, 2) . '.'
            );
        }

        return $this->creditWallet(
            $userId,
            $amountKobo,
            'top_up',
            'Simulated wallet top-up',
            $userId,
            'wallet_topup',
            $ip
        );
    }

    /**
     * Administrator-controlled wallet funding.
     *
     * @return array<string, mixed>
     */
    public function adminCredit(int $customerId, int $amountKobo, string $reason, int $adminId, string $ip): array
    {
        $maxTopup = (int) ($this->config['wallet']['max_topup_kobo'] ?? 50000000);
        if ($amountKobo < 100 || $amountKobo > $maxTopup) {
            throw new ApiException(
                422,
                'INVALID_CREDIT_AMOUNT',
                'Credit amount must be between NGN 1.00 and NGN ' . number_format($maxTopup / 100, 2) . '.'
            );
        }

        return $this->creditWallet(
            $customerId,
            $amountKobo,
            'admin_adjustment',
            $reason !== '' ? "Admin credit: {$reason}" : 'Administrator simulated wallet credit',
            $adminId,
            'admin_wallet_credit',
            $ip
        );
    }

    /**
     * @return array{user_id: int, wallet_id: int, name: string, account_number: string}
     */
    private function resolveRecipient(int $senderUserId, string $identifier): array
    {
        $clean = trim($identifier);
        if ($clean === '') {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Recipient account number or email is required.');
        }

        $stmt = $this->pdo->prepare(
            "SELECT u.id AS user_id, u.name, u.is_active, w.id AS wallet_id, w.account_number
             FROM wallets w
             INNER JOIN users u ON u.id = w.user_id
             WHERE u.role = 'customer' AND u.is_active = 1
               AND (w.account_number = ? OR LOWER(u.email) = LOWER(?))
             LIMIT 1"
        );
        $stmt->execute([$clean, $clean]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new ApiException(404, 'RECIPIENT_NOT_FOUND', 'No active customer wallet matched that account number or email.');
        }

        if ((int) $row['user_id'] === $senderUserId) {
            throw new ApiException(422, 'SELF_TRANSFER_FORBIDDEN', 'You cannot transfer funds to your own wallet.');
        }

        return [
            'user_id' => (int) $row['user_id'],
            'wallet_id' => (int) $row['wallet_id'],
            'name' => (string) $row['name'],
            'account_number' => (string) $row['account_number'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function creditWallet(
        int $targetUserId,
        int $amountKobo,
        string $category,
        string $description,
        int $actorUserId,
        string $auditAction,
        string $ip
    ): array {
        return Database::transaction($this->pdo, function (PDO $pdo) use (
            $targetUserId,
            $amountKobo,
            $category,
            $description,
            $actorUserId,
            $auditAction,
            $ip
        ): array {
            $lockStmt = $pdo->prepare(
                'SELECT id, account_number, balance_kobo, currency FROM wallets WHERE user_id = ? FOR UPDATE'
            );
            $lockStmt->execute([$targetUserId]);
            $wallet = $lockStmt->fetch();

            if (!$wallet) {
                throw new ApiException(404, 'WALLET_NOT_FOUND', 'Customer wallet not found.');
            }

            $walletId = (int) $wallet['id'];
            $newBalance = (int) $wallet['balance_kobo'] + $amountKobo;

            $upd = $pdo->prepare('UPDATE wallets SET balance_kobo = ? WHERE id = ?');
            $upd->execute([$newBalance, $walletId]);

            $ref = 'CC-CR-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
            $ins = $pdo->prepare(
                'INSERT INTO wallet_transactions
                    (wallet_id, user_id, order_id, reference, type, category, amount_kobo, balance_after_kobo, description)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $walletId,
                $targetUserId,
                $ref,
                'credit',
                $category,
                $amountKobo,
                $newBalance,
                $description,
            ]);
            $txId = (int) $pdo->lastInsertId();

            AuditLogger::log($pdo, $actorUserId, $auditAction, 'wallet', $walletId, [
                'target_user_id' => $targetUserId,
                'amount_kobo' => $amountKobo,
                'balance_after_kobo' => $newBalance,
                'reference' => $ref,
            ], $ip);

            return [
                'wallet' => [
                    'id' => $walletId,
                    'account_number' => (string) $wallet['account_number'],
                    'balance_kobo' => $newBalance,
                    'currency' => (string) $wallet['currency'],
                ],
                'transaction' => [
                    'id' => $txId,
                    'reference' => $ref,
                    'type' => 'credit',
                    'category' => $category,
                    'amount_kobo' => $amountKobo,
                    'balance_after_kobo' => $newBalance,
                    'description' => $description,
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ],
            ];
        });
    }
}

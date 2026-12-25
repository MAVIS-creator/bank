<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\AuditLogger;
use CampusCart\Core\Database;
use PDO;

final class WalletService
{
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
            'SELECT id, user_id, account_number, balance_kobo, currency, created_at, updated_at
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

        return [
            'id' => (int) $row['id'],
            'account_number' => (string) $row['account_number'],
            'balance_kobo' => $balanceKobo,
            'ledger_balance_kobo' => $ledgerBalance,
            'reconciled' => $balanceKobo === $ledgerBalance,
            'currency' => (string) $row['currency'],
            'created_at' => Database::toIsoUtc((string) $row['created_at']),
            'updated_at' => Database::toIsoUtc((string) $row['updated_at']),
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
        $txResult = Database::transaction($this->pdo, function (PDO $pdo) use (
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

        return $txResult;
    }
}

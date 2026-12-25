<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\AuditLogger;
use CampusCart\Core\Database;
use PDO;

final class CheckoutService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly WalletService $walletService
    ) {
    }

    /**
     * Executes atomic checkout inside a single InnoDB transaction:
     * 1. Fast-path idempotency replay check + verify 4-digit Transaction PIN (when configured on wallet).
     * 2. Lock customer wallet (FOR UPDATE) -> serializes same-user concurrent requests.
     * 3. Check checkout_requests idempotency record for (user_id, idempotency_key).
     * 4. Validate cart revision and non-empty cart.
     * 5. Lock cart product rows in strictly ascending ID order (prevents deadlocks across users).
     * 6. Verify active products, sufficient stock, authoritative DB prices, and wallet balance.
     * 7. Perform conditional stock decrements and conditional wallet debit.
     * 8. Insert order, order_items, wallet_transactions ledger debit, checkout_requests, and audit_log.
     * 9. Commit atomically (or roll back everything on any failure).
     *
     * @param array<int, int> $sessionCart Map of product_id => quantity
     * @return array{replayed: bool, http_status: int, raw_json: string, clear_cart: bool}
     */
    public function process(
        int $userId,
        string $idempotencyKey,
        ?int $expectedCartRevision,
        array $sessionCart,
        int $actualCartRevision,
        string $ip,
        ?string $pin = null
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if (strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 100 || !preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey)) {
            throw new ApiException(
                422,
                'INVALID_IDEMPOTENCY_KEY',
                'A valid Idempotency-Key header (8-100 alphanumeric/._:- characters) is required for checkout.'
            );
        }

        // Canonicalize cart intent by sorting product IDs ascending
        ksort($sessionCart, SORT_NUMERIC);
        $canonicalItems = [];
        foreach ($sessionCart as $pid => $qty) {
            if ((int) $pid > 0 && (int) $qty > 0) {
                $canonicalItems[(int) $pid] = (int) $qty;
            }
        }
        $requestHash = hash('sha256', (string) json_encode($canonicalItems));

        // Fast-path idempotency check so network retries of already-completed checkouts replay cleanly
        $preIdem = $this->pdo->prepare(
            'SELECT request_hash, http_status, response_json
             FROM checkout_requests
             WHERE user_id = ? AND idempotency_key = ?
             LIMIT 1'
        );
        $preIdem->execute([$userId, $idempotencyKey]);
        $existingPre = $preIdem->fetch();
        if ($existingPre) {
            if ($canonicalItems !== [] && !hash_equals((string) $existingPre['request_hash'], $requestHash)) {
                throw new ApiException(
                    409,
                    'IDEMPOTENCY_CONFLICT',
                    'This Idempotency-Key was already used for a different checkout cart.'
                );
            }
            if ($existingPre['response_json'] !== null && $existingPre['http_status'] !== null) {
                return [
                    'replayed' => true,
                    'http_status' => (int) $existingPre['http_status'],
                    'raw_json' => (string) $existingPre['response_json'],
                    'clear_cart' => false,
                ];
            }
        }

        // Verify 4-digit Transaction PIN outside transaction (when wallet has a PIN configured)
        $this->walletService->verifyPinForUser($userId, $pin, false, $ip);

        return Database::transaction($this->pdo, function (PDO $pdo) use (
            $userId,
            $idempotencyKey,
            $expectedCartRevision,
            $canonicalItems,
            $actualCartRevision,
            $requestHash,
            $ip
        ): array {
            // Step 1: Lock customer wallet first (serializes concurrent checkouts for the same user)
            $walletStmt = $pdo->prepare(
                'SELECT id, account_number, balance_kobo, currency FROM wallets WHERE user_id = ? FOR UPDATE'
            );
            $walletStmt->execute([$userId]);
            $wallet = $walletStmt->fetch();
            if (!$wallet) {
                throw new ApiException(404, 'WALLET_NOT_FOUND', 'Customer wallet not found.');
            }
            $walletId = (int) $wallet['id'];
            $walletBalance = (int) $wallet['balance_kobo'];

            // Step 2: Check idempotency key BEFORE rejecting empty cart so retries after
            // a lost response still return the original committed order cleanly!
            $idemStmt = $pdo->prepare(
                'SELECT id, request_hash, status, order_id, http_status, response_json
                 FROM checkout_requests
                 WHERE user_id = ? AND idempotency_key = ?
                 FOR UPDATE'
            );
            $idemStmt->execute([$userId, $idempotencyKey]);
            $existingReq = $idemStmt->fetch();

            if ($existingReq) {
                // If the client submits a non-empty cart with DIFFERENT intent under the same key, reject!
                if ($canonicalItems !== [] && !hash_equals((string) $existingReq['request_hash'], $requestHash)) {
                    throw new ApiException(
                        409,
                        'IDEMPOTENCY_CONFLICT',
                        'This Idempotency-Key was already used for a different checkout cart.'
                    );
                }

                if ($existingReq['response_json'] !== null && $existingReq['http_status'] !== null) {
                    return [
                        'replayed' => true,
                        'http_status' => (int) $existingReq['http_status'],
                        'raw_json' => (string) $existingReq['response_json'],
                        'clear_cart' => false,
                    ];
                }
            }

            // Step 3: Validate cart revision and non-empty cart
            if ($expectedCartRevision !== null && $expectedCartRevision !== $actualCartRevision) {
                throw new ApiException(
                    409,
                    'STALE_CART',
                    'Your cart was modified before checkout started. Please review your updated cart and try again.',
                    ['expected_revision' => $expectedCartRevision, 'current_revision' => $actualCartRevision]
                );
            }

            if ($canonicalItems === []) {
                throw new ApiException(422, 'EMPTY_CART', 'Your shopping cart is empty.');
            }

            // Step 4: Lock all product rows in strictly ascending ID order (prevents cross-user deadlocks)
            $productIds = array_keys($canonicalItems);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $prodStmt = $pdo->prepare(
                "SELECT id, name, price_kobo, stock, is_active
                 FROM products
                 WHERE id IN ({$placeholders})
                 ORDER BY id ASC
                 FOR UPDATE"
            );
            $prodStmt->execute($productIds);

            $lockedProducts = [];
            foreach ($prodStmt->fetchAll() as $row) {
                $lockedProducts[(int) $row['id']] = $row;
            }

            // Step 5: Verify every item is active and has sufficient stock; calculate server-side total
            $orderLines = [];
            $totalKobo = 0;

            foreach ($canonicalItems as $productId => $qty) {
                $product = $lockedProducts[$productId] ?? null;
                if (!$product || (int) $product['is_active'] !== 1) {
                    throw new ApiException(
                        409,
                        'PRODUCT_UNAVAILABLE',
                        'One or more items in your cart are no longer available.',
                        ['product_id' => $productId]
                    );
                }

                $availableStock = (int) $product['stock'];
                if ($availableStock < $qty) {
                    throw new ApiException(
                        409,
                        'OUT_OF_STOCK',
                        $availableStock === 0
                            ? "{$product['name']} is out of stock."
                            : "Only {$availableStock} unit(s) of {$product['name']} left in stock.",
                        [
                            'product_id' => $productId,
                            'product_name' => (string) $product['name'],
                            'available_stock' => $availableStock,
                            'requested_quantity' => $qty,
                        ]
                    );
                }

                $unitPriceKobo = (int) $product['price_kobo'];
                $lineTotalKobo = $unitPriceKobo * $qty;
                $totalKobo += $lineTotalKobo;

                $orderLines[] = [
                    'product_id' => $productId,
                    'product_name' => (string) $product['name'],
                    'unit_price_kobo' => $unitPriceKobo,
                    'quantity' => $qty,
                    'line_total_kobo' => $lineTotalKobo,
                ];
            }

            // Step 6: Verify wallet balance is sufficient
            if ($walletBalance < $totalKobo) {
                throw new ApiException(
                    409,
                    'INSUFFICIENT_FUNDS',
                    'Insufficient simulated wallet balance to complete this purchase.',
                    [
                        'required_kobo' => $totalKobo,
                        'balance_kobo' => $walletBalance,
                        'shortfall_kobo' => $totalKobo - $walletBalance,
                    ]
                );
            }

            // Step 7: Conditional inventory decrement (in sorted product_id order)
            $decStockStmt = $pdo->prepare(
                'UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ? AND is_active = 1'
            );
            foreach ($orderLines as $line) {
                $decStockStmt->execute([$line['quantity'], $line['product_id'], $line['quantity']]);
                if ($decStockStmt->rowCount() !== 1) {
                    throw new ApiException(
                        409,
                        'OUT_OF_STOCK',
                        "{$line['product_name']} went out of stock during checkout.",
                        ['product_id' => $line['product_id']]
                    );
                }
            }

            // Step 8: Conditional wallet debit
            $debitStmt = $pdo->prepare(
                'UPDATE wallets SET balance_kobo = balance_kobo - ? WHERE id = ? AND balance_kobo >= ?'
            );
            $debitStmt->execute([$totalKobo, $walletId, $totalKobo]);
            if ($debitStmt->rowCount() !== 1) {
                throw new ApiException(
                    409,
                    'INSUFFICIENT_FUNDS',
                    'Insufficient simulated wallet balance to complete this purchase.'
                );
            }
            $newBalanceKobo = $walletBalance - $totalKobo;

            // Step 9: Create order and order items with unique references
            $datePart = gmdate('Ymd');
            $orderRef = 'CC-ORD-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(4)));
            $paymentRef = 'CC-PAY-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(5)));

            $orderStmt = $pdo->prepare(
                'INSERT INTO orders (order_ref, payment_ref, user_id, total_kobo, status)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $orderStmt->execute([$orderRef, $paymentRef, $userId, $totalKobo, 'paid']);
            $orderId = (int) $pdo->lastInsertId();

            $itemStmt = $pdo->prepare(
                'INSERT INTO order_items (order_id, product_id, product_name, unit_price_kobo, quantity, line_total_kobo)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($orderLines as $line) {
                $itemStmt->execute([
                    $orderId,
                    $line['product_id'],
                    $line['product_name'],
                    $line['unit_price_kobo'],
                    $line['quantity'],
                    $line['line_total_kobo'],
                ]);
            }

            // Step 10: Insert immutable wallet ledger debit (UNIQUE order_id enforces single debit)
            $txStmt = $pdo->prepare(
                'INSERT INTO wallet_transactions
                    (wallet_id, user_id, order_id, reference, type, category, amount_kobo, balance_after_kobo, description)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $txStmt->execute([
                $walletId,
                $userId,
                $orderId,
                $paymentRef,
                'debit',
                'order_payment',
                $totalKobo,
                $newBalanceKobo,
                "Payment for order {$orderRef}",
            ]);

            $createdStmt = $pdo->prepare('SELECT created_at FROM orders WHERE id = ?');
            $createdStmt->execute([$orderId]);
            $createdAt = (string) Database::toIsoUtc((string) ($createdStmt->fetchColumn() ?: gmdate('Y-m-d H:i:s')));

            $responsePayload = [
                'data' => [
                    'order_id' => $orderId,
                    'order_ref' => $orderRef,
                    'payment_ref' => $paymentRef,
                    'total_kobo' => $totalKobo,
                    'balance_kobo' => $newBalanceKobo,
                    'status' => 'paid',
                    'items' => $orderLines,
                    'created_at' => $createdAt,
                ],
            ];
            $rawJson = (string) json_encode($responsePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            // Step 11: Persist idempotency completion record inside the same atomic transaction
            $idemInsert = $pdo->prepare(
                'INSERT INTO checkout_requests
                    (user_id, idempotency_key, request_hash, status, order_id, http_status, response_json)
                 VALUES (?, ?, ?, ?, ?, 201, ?)'
            );
            $idemInsert->execute([
                $userId,
                $idempotencyKey,
                $requestHash,
                'completed',
                $orderId,
                $rawJson,
            ]);

            // Step 12: Record audit log
            AuditLogger::log($pdo, $userId, 'checkout_completed', 'order', $orderId, [
                'order_ref' => $orderRef,
                'payment_ref' => $paymentRef,
                'total_kobo' => $totalKobo,
                'item_count' => count($orderLines),
            ], $ip);

            return [
                'replayed' => false,
                'http_status' => 201,
                'raw_json' => $rawJson,
                'clear_cart' => true,
            ];
        }, 3);
    }
}

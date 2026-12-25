<?php

declare(strict_types=1);

/**
 * CampusCart Automated End-to-End & Concurrency Test Suite (CSC 415)
 *
 * Tests Phases 2-10 against a live multi-worker PHP HTTP server and MariaDB InnoDB:
 * - Catalogue search, filtering, pagination
 * - CSRF protection & session security
 * - Registration + atomic wallet creation (5,000,000 kobo)
 * - Guest cart persistence & preservation across registration/login
 * - Wrong password & login rate limiting (429)
 * - Role-based authorization & order ownership isolation
 * - Real parallel simultaneous checkout of last unit (stock = 1) using curl_multi
 * - Idempotency key replay & conflicting-intent rejection
 * - Price tampering & invalid quantity rejection
 * - Insufficient funds rejection & atomic rollback
 * - Simulated wallet top-up & ledger balance reconciliation
 * - Admin CRUD, atomic stock adjustments, negative-stock prevention, image upload security, audit logs
 *
 * Usage: php tests/run_tests.php [base_url]
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$baseUrl = rtrim($argv[1] ?? 'http://127.0.0.1:8080/api/v1', '/');
$rootDir = dirname(__DIR__);

$passed = 0;
$failed = 0;
$cookieFiles = [];

function assertTrue(bool $cond, string $message): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$message}\n";
    } else {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$message}\n");
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected === $actual) {
        assertTrue(true, $message);
    } else {
        assertTrue(
            false,
            "{$message} (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")"
        );
    }
}

function newCookieJar(): string
{
    global $cookieFiles;
    $path = tempnam(sys_get_temp_dir(), 'cc_cookie_');
    $cookieFiles[] = $path;
    return $path;
}

/**
 * @param array<string, mixed>|null $jsonBody
 * @param array<string, string> $headers
 * @return array{status: int, json: array<string, mixed>|null, raw: string}
 */
function httpCall(
    string $method,
    string $url,
    string $cookieJar,
    ?array $jsonBody = null,
    array $headers = [],
    ?array $multipartBody = null
): array {
    $ch = curl_init($url);
    $hdrs = ['Accept: application/json'];
    foreach ($headers as $k => $v) {
        $hdrs[] = "{$k}: {$v}";
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_TIMEOUT => 15,
    ]);

    if ($multipartBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipartBody);
    } elseif ($jsonBody !== null) {
        $hdrs[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody));
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrs);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("HTTP call failed ({$method} {$url}): {$err}");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    return [
        'status' => $status,
        'json' => is_array($decoded) ? $decoded : null,
        'raw' => $raw,
    ];
}

echo "=== CampusCart Automated Integration & Concurrency Test Suite ===\n";
echo "Target API: {$baseUrl}\n\n";

// Reset database to clean seeded state
echo "0. Resetting database to clean seeded state...\n";
$installCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rootDir . '/database/install.php');
exec($installCmd, $installOut, $installCode);
if ($installCode !== 0) {
    fwrite(STDERR, "Failed to reset database:\n" . implode("\n", $installOut) . "\n");
    exit(1);
}
echo "  Database reset OK.\n\n";

try {
    // 1. Public Catalogue & Categories
    echo "1. Public Catalogue, Search, Filtering & 404...\n";
    $jarPublic = newCookieJar();
    $res = httpCall('GET', "{$baseUrl}/products", $jarPublic);
    assertSame(200, $res['status'], 'GET /products returns 200');
    assertSame(6, count($res['json']['data']['items'] ?? []), 'Seeded catalogue has 6 active products');

    $speaker = null;
    foreach ($res['json']['data']['items'] as $item) {
        if ((int) $item['id'] === 2) {
            $speaker = $item;
        }
    }
    assertTrue($speaker !== null, 'Product #2 (Bluetooth speaker) exists');
    assertSame(1, $speaker['stock'] ?? null, 'Product #2 starts with stock = 1 (last-unit test item)');
    assertSame(800000, $speaker['price_kobo'] ?? null, 'Product #2 price is 800000 kobo (NGN 8,000)');

    $resSearch = httpCall('GET', "{$baseUrl}/products?q=speaker", $jarPublic);
    assertSame(1, count($resSearch['json']['data']['items'] ?? []), 'Search q=speaker returns 1 product');

    $resCat = httpCall('GET', "{$baseUrl}/products?category=Stationery", $jarPublic);
    assertSame(1, count($resCat['json']['data']['items'] ?? []), 'Category filter Stationery returns 1 product');

    $resCats = httpCall('GET', "{$baseUrl}/categories", $jarPublic);
    assertSame(3, count($resCats['json']['data'] ?? []), 'GET /categories returns 3 active categories');

    $res404 = httpCall('GET', "{$baseUrl}/products/999999", $jarPublic);
    assertSame(404, $res404['status'], 'Missing product returns 404');

    // 2. CSRF Enforcement
    echo "\n2. CSRF Protection...\n";
    $resNoCsrf = httpCall('POST', "{$baseUrl}/cart/items", $jarPublic, ['product_id' => 1, 'quantity' => 1]);
    assertSame(403, $resNoCsrf['status'], 'POST /cart/items without CSRF header returns 403');
    assertSame('CSRF_INVALID', $resNoCsrf['json']['error']['code'] ?? null, 'Error code is CSRF_INVALID');

    // 3. Guest Cart, Persistence, Validation & Registration with Guest Cart Preservation
    echo "\n3. Guest Cart, Validation, Registration & Atomic Wallet Creation...\n";
    $jarA = newCookieJar();
    $sessA = httpCall('GET', "{$baseUrl}/auth/session", $jarA);
    assertSame(200, $sessA['status'], 'GET /auth/session returns 200');
    $csrfA = (string) ($sessA['json']['data']['csrf_token'] ?? '');
    assertTrue(strlen($csrfA) === 64, 'Session issues 64-hex CSRF token');

    // Tampered price rejected
    $tamperCart = httpCall('POST', "{$baseUrl}/cart/items", $jarA, ['product_id' => 4, 'quantity' => 1, 'price_kobo' => 1], ['X-CSRF-Token' => $csrfA]);
    assertSame(422, $tamperCart['status'], 'Client-supplied price_kobo on cart rejected with 422');
    assertSame('CLIENT_PRICING_FORBIDDEN', $tamperCart['json']['error']['code'] ?? null, 'Tampered cart error code is CLIENT_PRICING_FORBIDDEN');

    // Invalid quantity rejected
    $badQty = httpCall('POST', "{$baseUrl}/cart/items", $jarA, ['product_id' => 4, 'quantity' => 0], ['X-CSRF-Token' => $csrfA]);
    assertSame(422, $badQty['status'], 'Zero quantity rejected with 422');

    // Add valid guest cart item
    $addGuest = httpCall('POST', "{$baseUrl}/cart/items", $jarA, ['product_id' => 4, 'quantity' => 2], ['X-CSRF-Token' => $csrfA]);
    assertSame(200, $addGuest['status'], 'Guest adds 2x Notebook set to session cart');
    assertSame(500000, $addGuest['json']['data']['total_kobo'] ?? null, 'Server calculates cart total = 500000 kobo');

    // Refresh cart in separate request (persistence check)
    $refreshCart = httpCall('GET', "{$baseUrl}/cart", $jarA);
    assertSame(2, $refreshCart['json']['data']['item_count'] ?? null, 'Cart persists across HTTP requests (page refresh)');

    // Register Customer A
    $regA = httpCall('POST', "{$baseUrl}/auth/register", $jarA, [
        'name' => 'Customer Alpha',
        'email' => 'alpha@example.test',
        'password' => 'PassAlpha123!',
    ], ['X-CSRF-Token' => $csrfA]);
    assertSame(201, $regA['status'], 'Customer A registration returns 201');
    assertSame(5000000, $regA['json']['data']['wallet']['balance_kobo'] ?? null, 'Customer A wallet starts at 5000000 kobo (NGN 50,000)');
    $csrfA = (string) ($regA['json']['data']['csrf_token'] ?? '');
    assertTrue(strlen($csrfA) === 64, 'Registration rotates CSRF token');

    // Verify guest cart was preserved across session regeneration
    $postRegCart = httpCall('GET', "{$baseUrl}/cart", $jarA);
    assertSame(2, $postRegCart['json']['data']['item_count'] ?? null, 'Guest cart preserved after registration & session ID regeneration');

    // Clear cart
    $clrA = httpCall('DELETE', "{$baseUrl}/cart", $jarA, null, ['X-CSRF-Token' => $csrfA]);
    assertSame(0, $clrA['json']['data']['item_count'] ?? null, 'DELETE /cart clears session cart');

    // Register Customer B
    $jarB = newCookieJar();
    $sessB = httpCall('GET', "{$baseUrl}/auth/session", $jarB);
    $csrfB = (string) ($sessB['json']['data']['csrf_token'] ?? '');
    $regB = httpCall('POST', "{$baseUrl}/auth/register", $jarB, [
        'name' => 'Customer Beta',
        'email' => 'beta@example.test',
        'password' => 'PassBeta123!',
    ], ['X-CSRF-Token' => $csrfB]);
    assertSame(201, $regB['status'], 'Customer B registration returns 201');
    assertSame(5000000, $regB['json']['data']['wallet']['balance_kobo'] ?? null, 'Customer B wallet starts at 5000000 kobo');
    $csrfB = (string) ($regB['json']['data']['csrf_token'] ?? '');
    $customerBId = (int) ($regB['json']['data']['user']['id'] ?? 0);

    // 4. Auth Errors, Rate Limiting & Role Guards
    echo "\n4. Authorization Guards & Login Rate Limiting...\n";
    $unauthWallet = httpCall('GET', "{$baseUrl}/wallet", $jarPublic);
    assertSame(401, $unauthWallet['status'], 'Unauthenticated GET /wallet returns 401');

    $unauthAdmin = httpCall('GET', "{$baseUrl}/admin/dashboard", $jarPublic);
    assertSame(401, $unauthAdmin['status'], 'Unauthenticated GET /admin/dashboard returns 401');

    $custAdmin = httpCall('GET', "{$baseUrl}/admin/dashboard", $jarA);
    assertSame(403, $custAdmin['status'], 'Customer accessing GET /admin/dashboard returns 403');

    $custCreateProd = httpCall('POST', "{$baseUrl}/admin/products", $jarA, [
        'name' => 'Hack',
        'category' => 'Electronics',
        'description' => 'Should fail',
        'price_kobo' => 1000,
        'stock' => 1,
    ], ['X-CSRF-Token' => $csrfA]);
    assertSame(403, $custCreateProd['status'], 'Customer POST /admin/products returns 403');

    // Rate limit test on fresh session
    $jarRL = newCookieJar();
    $csrfRL = (string) (httpCall('GET', "{$baseUrl}/auth/session", $jarRL)['json']['data']['csrf_token'] ?? '');
    for ($i = 1; $i <= 5; $i++) {
        $badLogin = httpCall('POST', "{$baseUrl}/auth/login", $jarRL, [
            'email' => 'ratelimit-target@example.test',
            'password' => 'WrongPassword123',
        ], ['X-CSRF-Token' => $csrfRL]);
        assertSame(401, $badLogin['status'], "Failed login attempt #{$i} returns 401");
    }
    $rateLimited = httpCall('POST', "{$baseUrl}/auth/login", $jarRL, [
        'email' => 'ratelimit-target@example.test',
        'password' => 'WrongPassword123',
    ], ['X-CSRF-Token' => $csrfRL]);
    assertSame(429, $rateLimited['status'], '6th login attempt triggers 429 RATE_LIMITED');

    // 5. PHASE 8: Simultaneous Last-Unit Concurrency Test!
    echo "\n5. PHASE 8 — Simultaneous Last-Unit Purchase (stock = 1)...\n";
    $cartA = httpCall('POST', "{$baseUrl}/cart/items", $jarA, ['product_id' => 2, 'quantity' => 1], ['X-CSRF-Token' => $csrfA]);
    $cartB = httpCall('POST', "{$baseUrl}/cart/items", $jarB, ['product_id' => 2, 'quantity' => 1], ['X-CSRF-Token' => $csrfB]);
    assertSame(200, $cartA['status'], 'Customer A adds last Bluetooth speaker (stock=1) to cart');
    assertSame(200, $cartB['status'], 'Customer B adds last Bluetooth speaker (stock=1) to cart');

    $revA = (int) $cartA['json']['data']['cart_revision'];
    $revB = (int) $cartB['json']['data']['cart_revision'];
    $keyA = 'race_key_alpha_' . bin2hex(random_bytes(6));
    $keyB = 'race_key_beta_' . bin2hex(random_bytes(6));

    // Fire BOTH checkouts in parallel via curl_multi
    $makeCheckoutHandle = static function (string $cookieJar, string $csrf, string $idemKey, int $rev) use ($baseUrl) {
        $ch = curl_init("{$baseUrl}/checkout");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $cookieJar,
            CURLOPT_COOKIEFILE => $cookieJar,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                "X-CSRF-Token: {$csrf}",
                "Idempotency-Key: {$idemKey}",
            ],
            CURLOPT_POSTFIELDS => json_encode(['cart_revision' => $rev]),
        ]);
        return $ch;
    };

    $mh = curl_multi_init();
    $chA = $makeCheckoutHandle($jarA, $csrfA, $keyA, $revA);
    $chB = $makeCheckoutHandle($jarB, $csrfB, $keyB, $revB);
    curl_multi_add_handle($mh, $chA);
    curl_multi_add_handle($mh, $chB);

    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh, 1.0);
        }
    } while ($active && $status === CURLM_OK);

    $resRaceA = [
        'status' => (int) curl_getinfo($chA, CURLINFO_HTTP_CODE),
        'json' => json_decode((string) curl_multi_getcontent($chA), true),
    ];
    $resRaceB = [
        'status' => (int) curl_getinfo($chB, CURLINFO_HTTP_CODE),
        'json' => json_decode((string) curl_multi_getcontent($chB), true),
    ];
    curl_multi_remove_handle($mh, $chA);
    curl_multi_remove_handle($mh, $chB);
    curl_close($chA);
    curl_close($chB);
    curl_multi_close($mh);

    $statuses = [$resRaceA['status'], $resRaceB['status']];
    sort($statuses);
    assertSame([201, 409], $statuses, 'Simultaneous checkouts produce exactly ONE 201 success and ONE 409 conflict');

    $winnerIsA = $resRaceA['status'] === 201;
    $winnerRes = $winnerIsA ? $resRaceA : $resRaceB;
    $loserRes = $winnerIsA ? $resRaceB : $resRaceA;
    $winnerJar = $winnerIsA ? $jarA : $jarB;
    $loserJar = $winnerIsA ? $jarB : $jarA;
    $winnerCsrf = $winnerIsA ? $csrfA : $csrfB;
    $loserCsrf = $winnerIsA ? $csrfB : $csrfA;
    $winnerKey = $winnerIsA ? $keyA : $keyB;
    $winnerOrderId = (int) ($winnerRes['json']['data']['order_id'] ?? 0);

    assertSame('OUT_OF_STOCK', $loserRes['json']['error']['code'] ?? null, 'Losing checkout error code is OUT_OF_STOCK');
    assertSame(4200000, $winnerRes['json']['data']['balance_kobo'] ?? null, 'Winner balance debited to 4200000 kobo (NGN 42,000)');

    $winnerWallet = httpCall('GET', "{$baseUrl}/wallet", $winnerJar)['json']['data'];
    $loserWallet = httpCall('GET', "{$baseUrl}/wallet", $loserJar)['json']['data'];
    assertSame(4200000, $winnerWallet['balance_kobo'] ?? null, 'Winner DB wallet balance = 4200000 kobo');
    assertSame(true, $winnerWallet['reconciled'] ?? null, 'Winner wallet reconciles with ledger');
    assertSame(5000000, $loserWallet['balance_kobo'] ?? null, 'Loser DB wallet balance unchanged = 5000000 kobo');
    assertSame(true, $loserWallet['reconciled'] ?? null, 'Loser wallet reconciles with ledger');

    $speakerAfter = httpCall('GET', "{$baseUrl}/products/2", $jarPublic)['json']['data'];
    assertSame(0, $speakerAfter['stock'] ?? null, 'Bluetooth speaker final stock is EXACTLY 0 (no overselling)');

    // 6. Idempotency Replay & Conflicting Intent & Tampered Checkout
    echo "\n6. Idempotency Replay, Conflict Detection & Price Tampering...\n";
    $replay = httpCall('POST', "{$baseUrl}/checkout", $winnerJar, [], [
        'X-CSRF-Token' => $winnerCsrf,
        'Idempotency-Key' => $winnerKey,
    ]);
    assertSame(201, $replay['status'], 'Replaying winner Idempotency-Key returns original 201');
    assertSame($winnerOrderId, $replay['json']['data']['order_id'] ?? null, 'Replayed response returns exact same order_id');
    $winnerWalletAfterReplay = httpCall('GET', "{$baseUrl}/wallet", $winnerJar)['json']['data'];
    assertSame(4200000, $winnerWalletAfterReplay['balance_kobo'] ?? null, 'No second charge occurred on idempotency replay');

    // Reuse same key with DIFFERENT cart items -> 409 IDEMPOTENCY_CONFLICT
    $addDiff = httpCall('POST', "{$baseUrl}/cart/items", $winnerJar, ['product_id' => 4, 'quantity' => 1], ['X-CSRF-Token' => $winnerCsrf]);
    $conflictKey = httpCall('POST', "{$baseUrl}/checkout", $winnerJar, [
        'cart_revision' => $addDiff['json']['data']['cart_revision'],
    ], [
        'X-CSRF-Token' => $winnerCsrf,
        'Idempotency-Key' => $winnerKey,
    ]);
    assertSame(409, $conflictKey['status'], 'Reusing Idempotency-Key with different cart returns 409');
    assertSame('IDEMPOTENCY_CONFLICT', $conflictKey['json']['error']['code'] ?? null, 'Error code is IDEMPOTENCY_CONFLICT');

    // Tampered total_kobo on checkout rejected
    $tamperCheckout = httpCall('POST', "{$baseUrl}/checkout", $winnerJar, [
        'cart_revision' => $addDiff['json']['data']['cart_revision'],
        'total_kobo' => 100,
    ], [
        'X-CSRF-Token' => $winnerCsrf,
        'Idempotency-Key' => 'tamper_key_' . bin2hex(random_bytes(6)),
    ]);
    assertSame(422, $tamperCheckout['status'], 'Client-supplied total_kobo on checkout rejected with 422');

    // 7. Order Ownership Isolation
    echo "\n7. Order Ownership & Receipt Access...\n";
    $winnerReceipt = httpCall('GET', "{$baseUrl}/orders/{$winnerOrderId}", $winnerJar);
    assertSame(200, $winnerReceipt['status'], 'Winner can view own order receipt');
    $loserSpy = httpCall('GET', "{$baseUrl}/orders/{$winnerOrderId}", $loserJar);
    assertSame(404, $loserSpy['status'], 'Other customer viewing winner order gets 404 (ownership enforced)');

    // 8. Insufficient Funds Rollback & Simulated Top-Up
    echo "\n8. Insufficient Balance Rollback & Wallet Top-Up...\n";
    httpCall('DELETE', "{$baseUrl}/cart", $loserJar, null, ['X-CSRF-Token' => $loserCsrf]);
    $addBackpacks = httpCall('POST', "{$baseUrl}/cart/items", $loserJar, ['product_id' => 5, 'quantity' => 5], ['X-CSRF-Token' => $loserCsrf]);
    assertSame(7500000, $addBackpacks['json']['data']['total_kobo'] ?? null, '5x Campus backpack total = 7500000 kobo');

    $insuff = httpCall('POST', "{$baseUrl}/checkout", $loserJar, [
        'cart_revision' => $addBackpacks['json']['data']['cart_revision'],
    ], [
        'X-CSRF-Token' => $loserCsrf,
        'Idempotency-Key' => 'insuff_key_' . bin2hex(random_bytes(6)),
    ]);
    assertSame(409, $insuff['status'], 'Checkout exceeding balance rejected with 409');
    assertSame('INSUFFICIENT_FUNDS', $insuff['json']['error']['code'] ?? null, 'Error code is INSUFFICIENT_FUNDS');
    $backpackStockCheck = httpCall('GET', "{$baseUrl}/products/5", $jarPublic)['json']['data']['stock'];
    assertSame(6, $backpackStockCheck, 'Backpack stock unchanged at 6 after rollback');

    // Top up loser wallet by 3,000,000 kobo (NGN 30,000 -> total 8,000,000)
    $topup = httpCall('POST', "{$baseUrl}/wallet/topup", $loserJar, ['amount_kobo' => 3000000], ['X-CSRF-Token' => $loserCsrf]);
    assertSame(201, $topup['status'], 'Simulated wallet top-up succeeds (201)');
    assertSame(8000000, $topup['json']['data']['wallet']['balance_kobo'] ?? null, 'Balance after top-up is 8000000 kobo');

    // Retry checkout with new key -> succeeds!
    $buyBackpacks = httpCall('POST', "{$baseUrl}/checkout", $loserJar, [
        'cart_revision' => $addBackpacks['json']['data']['cart_revision'],
    ], [
        'X-CSRF-Token' => $loserCsrf,
        'Idempotency-Key' => 'buy_pack_' . bin2hex(random_bytes(6)),
    ]);
    assertSame(201, $buyBackpacks['status'], 'Checkout succeeds after simulated top-up');
    assertSame(500000, $buyBackpacks['json']['data']['balance_kobo'] ?? null, 'Remaining balance is 500000 kobo');
    assertSame(1, httpCall('GET', "{$baseUrl}/products/5", $jarPublic)['json']['data']['stock'], 'Backpack stock decremented from 6 to 1');
    assertSame(true, httpCall('GET', "{$baseUrl}/wallet", $loserJar)['json']['data']['reconciled'], 'Wallet reconciles after top-up + purchase');

    // 9. Administrator Endpoints, Historical Prices, Stock Delta & Image Upload
    echo "\n9. Administrator Dashboard, Inventory, Image Upload & Audit Logs...\n";
    $jarAdmin = newCookieJar();
    $csrfAdmin = (string) (httpCall('GET', "{$baseUrl}/auth/session", $jarAdmin)['json']['data']['csrf_token'] ?? '');
    $loginAdmin = httpCall('POST', "{$baseUrl}/auth/login", $jarAdmin, [
        'email' => 'admin@campuscart.test',
        'password' => 'Admin1234!',
    ], ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(200, $loginAdmin['status'], 'Admin login returns 200');
    assertSame('admin', $loginAdmin['json']['data']['user']['role'] ?? null, 'Admin role verified');
    $csrfAdmin = (string) ($loginAdmin['json']['data']['csrf_token'] ?? '');

    $dash = httpCall('GET', "{$baseUrl}/admin/dashboard", $jarAdmin)['json']['data'];
    assertSame(4, $dash['customer_count'] ?? null, 'Dashboard reports 4 customers (2 seeded + 2 registered)');
    assertSame(2, $dash['order_count'] ?? null, 'Dashboard reports 2 paid orders');
    assertSame(8300000, $dash['sales_kobo'] ?? null, 'Dashboard simulated revenue = 8300000 kobo');

    // Update product price and verify historical order price is preserved!
    $updPrice = httpCall('PATCH', "{$baseUrl}/admin/products/2", $jarAdmin, ['price_kobo' => 950000], ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(200, $updPrice['status'], 'Admin updates Bluetooth speaker price to 950000 kobo');
    $histOrder = httpCall('GET', "{$baseUrl}/admin/orders/{$winnerOrderId}", $jarAdmin)['json']['data'];
    assertSame(800000, $histOrder['items'][0]['unit_price_kobo'] ?? null, 'Historical order item price preserved at 800000 kobo');

    // Atomic stock adjustments
    $restock = httpCall('POST', "{$baseUrl}/admin/products/2/stock", $jarAdmin, ['delta' => 3], ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(3, $restock['json']['data']['stock'] ?? null, 'Admin restocks Bluetooth speaker (+3 -> 3)');
    $negStock = httpCall('POST', "{$baseUrl}/admin/products/2/stock", $jarAdmin, ['delta' => -10], ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(409, $negStock['status'], 'Negative resulting stock rejected with 409');
    assertSame(3, httpCall('GET', "{$baseUrl}/products/2", $jarPublic)['json']['data']['stock'], 'Stock remains 3 after rejected negative delta');

    // Create & soft-deactivate product
    $createdProd = httpCall('POST', "{$baseUrl}/admin/products", $jarAdmin, [
        'name' => 'Scientific Calculator',
        'category' => 'Stationery',
        'description' => 'CSC exam approved calculator.',
        'price_kobo' => 650000,
        'stock' => 5,
        'icon' => '🧮',
    ], ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(201, $createdProd['status'], 'Admin creates new product (201)');
    $newPid = (int) ($createdProd['json']['data']['id'] ?? 0);

    $deact = httpCall('DELETE', "{$baseUrl}/admin/products/{$newPid}", $jarAdmin, null, ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(false, $deact['json']['data']['is_active'] ?? null, 'DELETE /admin/products/{id} soft-deactivates product');
    assertSame(404, httpCall('GET', "{$baseUrl}/products/{$newPid}", $jarPublic)['status'], 'Deactivated product hidden from public catalogue');

    // Valid PNG upload & invalid PHP file upload rejection
    $tmpPng = tempnam(sys_get_temp_dir(), 'cc_img_') . '.png';
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    file_put_contents($tmpPng, $pngBytes);
    $uploadOk = httpCall('POST', "{$baseUrl}/admin/products/1/image", $jarAdmin, null, ['X-CSRF-Token' => $csrfAdmin], [
        'image' => new CURLFile($tmpPng, 'image/png', 'headphones.png'),
    ]);
    assertSame(200, $uploadOk['status'], 'Admin valid PNG upload succeeds (200)');
    $uploadedRel = (string) ($uploadOk['json']['data']['image_url'] ?? '');
    assertTrue(str_starts_with($uploadedRel, 'uploads/products/product_1_'), 'Uploaded image stored under uploads/products/');
    @unlink($tmpPng);
    if ($uploadedRel !== '') {
        @unlink($rootDir . '/public/' . $uploadedRel);
    }

    $tmpBad = tempnam(sys_get_temp_dir(), 'cc_bad_') . '.php';
    file_put_contents($tmpBad, '<?php echo "bad";');
    $uploadBad = httpCall('POST', "{$baseUrl}/admin/products/1/image", $jarAdmin, null, ['X-CSRF-Token' => $csrfAdmin], [
        'image' => new CURLFile($tmpBad, 'application/x-php', 'shell.php'),
    ]);
    assertSame(422, $uploadBad['status'], 'Non-image PHP upload rejected with 422');
    @unlink($tmpBad);

    // Admin wallet credit, transactions & audit logs
    $adminCredit = httpCall('POST', "{$baseUrl}/admin/customers/{$customerBId}/wallet/credit", $jarAdmin, [
        'amount_kobo' => 1000000,
        'reason' => 'CSC 415 demo bonus',
    ], ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(201, $adminCredit['status'], 'Admin customer wallet credit returns 201');

    $txMonitor = httpCall('GET', "{$baseUrl}/admin/transactions", $jarAdmin);
    assertTrue(count($txMonitor['json']['data']['items'] ?? []) >= 6, 'Admin transaction monitor lists platform ledger entries');

    $audit = httpCall('GET', "{$baseUrl}/admin/audit-logs", $jarAdmin);
    assertTrue(count($audit['json']['data']['items'] ?? []) >= 8, 'Audit log records auth, checkout, inventory, and wallet events');

    // 10. Phase 4 Extensions — 4-Digit Transaction PIN & P2P Wallet Transfers
    echo "\n10. 4-Digit Transaction PIN, Lockout/Reset & Atomic P2P Wallet Transfers...\n";
    // Login as seeded Customer 1 (student@example.test, PIN 1234, Acct 2026000002) and Customer 2 (ada@example.test, PIN 1234, Acct 2026000003)
    $jarS1 = newCookieJar();
    $csrfS1 = (string) (httpCall('GET', "{$baseUrl}/auth/session", $jarS1)['json']['data']['csrf_token'] ?? '');
    $loginS1 = httpCall('POST', "{$baseUrl}/auth/login", $jarS1, [
        'email' => 'student@example.test',
        'password' => 'Student1234!',
    ], ['X-CSRF-Token' => $csrfS1]);
    assertSame(200, $loginS1['status'], 'Seeded Customer 1 login returns 200');
    $csrfS1 = (string) ($loginS1['json']['data']['csrf_token'] ?? '');

    $jarS2 = newCookieJar();
    $csrfS2 = (string) (httpCall('GET', "{$baseUrl}/auth/session", $jarS2)['json']['data']['csrf_token'] ?? '');
    $loginS2 = httpCall('POST', "{$baseUrl}/auth/login", $jarS2, [
        'email' => 'ada@example.test',
        'password' => 'Student1234!',
    ], ['X-CSRF-Token' => $csrfS2]);
    assertSame(200, $loginS2['status'], 'Seeded Customer 2 login returns 200');
    $csrfS2 = (string) ($loginS2['json']['data']['csrf_token'] ?? '');

    $w1 = httpCall('GET', "{$baseUrl}/wallet", $jarS1)['json']['data'];
    assertSame(true, $w1['has_pin'] ?? null, 'Seeded Customer 1 has 4-digit Transaction PIN configured');
    assertSame('2026000002', $w1['account_number'] ?? null, 'Customer 1 account number is 2026000002');

    // Checkout PIN enforcement on seeded user with PIN
    $addPinItem = httpCall('POST', "{$baseUrl}/cart/items", $jarS1, ['product_id' => 4, 'quantity' => 1], ['X-CSRF-Token' => $csrfS1]);
    $noPinCheckout = httpCall('POST', "{$baseUrl}/checkout", $jarS1, [
        'cart_revision' => $addPinItem['json']['data']['cart_revision'],
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => 'nopin_' . bin2hex(random_bytes(5))]);
    assertSame(422, $noPinCheckout['status'], 'Checkout without PIN rejected with 422 when PIN is set');
    assertSame('PIN_REQUIRED', $noPinCheckout['json']['error']['code'] ?? null, 'Error code is PIN_REQUIRED');

    $badPinCheckout = httpCall('POST', "{$baseUrl}/checkout", $jarS1, [
        'cart_revision' => $addPinItem['json']['data']['cart_revision'],
        'pin' => '9999',
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => 'badpin_' . bin2hex(random_bytes(5))]);
    assertSame(403, $badPinCheckout['status'], 'Checkout with wrong PIN rejected with 403');
    assertSame('INVALID_PIN', $badPinCheckout['json']['error']['code'] ?? null, 'Error code is INVALID_PIN');

    $goodPinCheckout = httpCall('POST', "{$baseUrl}/checkout", $jarS1, [
        'cart_revision' => $addPinItem['json']['data']['cart_revision'],
        'pin' => '1234',
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => 'goodpin_' . bin2hex(random_bytes(5))]);
    assertSame(201, $goodPinCheckout['status'], 'Checkout with valid 4-digit PIN succeeds (201)');
    assertSame(4750000, $goodPinCheckout['json']['data']['balance_kobo'] ?? null, 'Customer 1 balance updated to 4750000 kobo');

    // Recipient lookup & self-transfer rejection
    $lookupOk = httpCall('GET', "{$baseUrl}/wallet/recipient?q=2026000003", $jarS1);
    assertSame(200, $lookupOk['status'], 'Recipient lookup by account number returns 200');
    assertSame('Adaeze Nwosu', $lookupOk['json']['data']['name'] ?? null, 'Recipient lookup returns verified customer name');

    $lookupSelf = httpCall('GET', "{$baseUrl}/wallet/recipient?q=2026000002", $jarS1);
    assertSame(422, $lookupSelf['status'], 'Self recipient lookup rejected with 422');

    // P2P transfer with wrong PIN rejected, valid PIN succeeds + idempotency replay
    $trfKey = 'trf_key_' . bin2hex(random_bytes(6));
    $trfBadPin = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS1, [
        'recipient' => '2026000003',
        'amount_kobo' => 500000,
        'pin' => '0000',
        'note' => 'Lab book share',
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => $trfKey]);
    assertSame(403, $trfBadPin['status'], 'P2P transfer with wrong PIN rejected with 403');

    $trfOk = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS1, [
        'recipient' => '2026000003',
        'amount_kobo' => 500000,
        'pin' => '1234',
        'note' => 'Lab book share',
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => $trfKey]);
    assertSame(201, $trfOk['status'], 'P2P transfer 500000 kobo (NGN 5,000) succeeds (201)');
    assertSame(4250000, $trfOk['json']['data']['balance_kobo'] ?? null, 'Sender balance reduced to 4250000 kobo');

    // Replay same transfer key -> no double debit
    $trfReplay = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS1, [
        'recipient' => '2026000003',
        'amount_kobo' => 500000,
        'pin' => '1234',
        'note' => 'Lab book share',
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => $trfKey]);
    assertSame(201, $trfReplay['status'], 'P2P transfer idempotency replay returns 201');
    assertSame($trfOk['json']['data']['reference'] ?? null, $trfReplay['json']['data']['reference'] ?? null, 'Replayed transfer returns identical reference');

    // Same transfer key with DIFFERENT amount -> 409 IDEMPOTENCY_CONFLICT
    $trfConflict = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS1, [
        'recipient' => '2026000003',
        'amount_kobo' => 600000,
        'pin' => '1234',
        'note' => 'Tampered retry',
    ], ['X-CSRF-Token' => $csrfS1, 'Idempotency-Key' => $trfKey]);
    assertSame(409, $trfConflict['status'], 'Reusing transfer key with different amount returns 409');

    $w2After = httpCall('GET', "{$baseUrl}/wallet", $jarS2)['json']['data'];
    assertSame(5500000, $w2After['balance_kobo'] ?? null, 'Recipient balance credited to 5500000 kobo');
    assertSame(true, $w2After['reconciled'] ?? null, 'Recipient wallet reconciles with ledger');

    // Simultaneous bidirectional P2P transfer (A->B 250000 AND B->A 100000 at the exact same instant -> deadlock-free!)
    $mhTrf = curl_multi_init();
    $mkTrf = static function (string $jar, string $csrf, string $to, int $amt, string $key) use ($baseUrl) {
        $ch = curl_init("{$baseUrl}/wallet/transfer");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                "X-CSRF-Token: {$csrf}",
                "Idempotency-Key: {$key}",
            ],
            CURLOPT_POSTFIELDS => json_encode(['recipient' => $to, 'amount_kobo' => $amt, 'pin' => '1234', 'note' => 'Simultaneous P2P']),
        ]);
        return $ch;
    };
    $chT1 = $mkTrf($jarS1, $csrfS1, '2026000003', 250000, 'bidir_1_' . bin2hex(random_bytes(5)));
    $chT2 = $mkTrf($jarS2, $csrfS2, '2026000002', 100000, 'bidir_2_' . bin2hex(random_bytes(5)));
    curl_multi_add_handle($mhTrf, $chT1);
    curl_multi_add_handle($mhTrf, $chT2);
    do {
        $st = curl_multi_exec($mhTrf, $act);
        if ($act) {
            curl_multi_select($mhTrf, 1.0);
        }
    } while ($act && $st === CURLM_OK);
    $bidir1 = (int) curl_getinfo($chT1, CURLINFO_HTTP_CODE);
    $bidir2 = (int) curl_getinfo($chT2, CURLINFO_HTTP_CODE);
    curl_multi_remove_handle($mhTrf, $chT1);
    curl_multi_remove_handle($mhTrf, $chT2);
    curl_close($chT1);
    curl_close($chT2);
    curl_multi_close($mhTrf);
    assertSame([201, 201], [$bidir1, $bidir2], 'Simultaneous bidirectional A->B and B->A transfers both succeed deadlock-free');

    $w1Final = httpCall('GET', "{$baseUrl}/wallet", $jarS1)['json']['data'];
    $w2Final = httpCall('GET', "{$baseUrl}/wallet", $jarS2)['json']['data'];
    assertSame(4100000, $w1Final['balance_kobo'] ?? null, 'Customer 1 net balance = 4250000 - 250000 + 100000 = 4100000 kobo');
    assertSame(5650000, $w2Final['balance_kobo'] ?? null, 'Customer 2 net balance = 5500000 + 250000 - 100000 = 5650000 kobo');
    assertSame(true, $w1Final['reconciled'] && $w2Final['reconciled'], 'Both wallets reconcile 100% after bidirectional transfers');

    // PIN Lockout after 5 failures + Password Reset unlock
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $failPin = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS2, [
            'recipient' => '2026000002',
            'amount_kobo' => 10000,
            'pin' => '7777',
        ], ['X-CSRF-Token' => $csrfS2, 'Idempotency-Key' => 'lock_' . $attempt . '_' . bin2hex(random_bytes(4))]);
        assertSame(403, $failPin['status'], "Wrong PIN attempt #{$attempt} returns 403");
    }
    $lockPin = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS2, [
        'recipient' => '2026000002',
        'amount_kobo' => 10000,
        'pin' => '7777',
    ], ['X-CSRF-Token' => $csrfS2, 'Idempotency-Key' => 'lock_5_' . bin2hex(random_bytes(4))]);
    assertSame(429, $lockPin['status'], '5th wrong PIN attempt locks PIN with 429 PIN_LOCKED');

    // Unlock by changing PIN using account password
    $resetPin = httpCall('POST', "{$baseUrl}/wallet/pin", $jarS2, [
        'password' => 'Student1234!',
        'pin' => '5678',
    ], ['X-CSRF-Token' => $csrfS2]);
    assertSame(200, $resetPin['status'], 'Customer resets locked PIN using account password (200)');
    assertSame(false, $resetPin['json']['data']['pin_locked'] ?? null, 'PIN lockout cleared after password reset');

    $trfNewPin = httpCall('POST', "{$baseUrl}/wallet/transfer", $jarS2, [
        'recipient' => '2026000002',
        'amount_kobo' => 50000,
        'pin' => '5678',
        'note' => 'After PIN reset',
    ], ['X-CSRF-Token' => $csrfS2, 'Idempotency-Key' => 'newpin_' . bin2hex(random_bytes(5))]);
    assertSame(201, $trfNewPin['status'], 'Transfer with newly reset PIN 5678 succeeds (201)');

    // 11. Logout
    echo "\n11. Logout & Session Destruction...\n";
    $logout = httpCall('POST', "{$baseUrl}/auth/logout", $jarAdmin, null, ['X-CSRF-Token' => $csrfAdmin]);
    assertSame(204, $logout['status'], 'POST /auth/logout returns 204');
    $afterLogout = httpCall('GET', "{$baseUrl}/auth/me", $jarAdmin);
    assertSame(401, $afterLogout['status'], 'GET /auth/me after logout returns 401');
} finally {
    foreach ($cookieFiles as $f) {
        @unlink($f);
    }
}

echo "\n===================================================\n";
echo "Test Summary: {$passed} passed, {$failed} failed\n";
echo "===================================================\n";

exit($failed > 0 ? 1 : 0);

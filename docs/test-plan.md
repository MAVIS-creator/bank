# CampusCart — Test Plan & Automated QA Verification Report (Phase 13)

## Automated Test Environment

- **PHP Runtime:** PHP 8.3.6 (`PHP_CLI_SERVER_WORKERS=8` multi-worker server)
- **Database:** MariaDB 10.11.14 (`InnoDB` storage engine)
- **Test Runner:** [`tests/run_tests.php`](../tests/run_tests.php)
- **Executed Command:** `php tests/run_tests.php http://127.0.0.1:8080/api/v1`

---

## Executed Automated QA Matrix (**118 / 118 Passed**)

| # | Test Area | Verified Scenario | Result |
|---|---|---|---|
| 1 | Catalogue & Search | `GET /products` returns 6 seeded active items; search (`q=speaker`), category filter (`Stationery`), `/categories`, and `404` on missing ID | **PASS** |
| 2 | CSRF Protection | `POST /cart/items` without `X-CSRF-Token` rejected with `403 CSRF_INVALID` | **PASS** |
| 3 | Registration & Atomic Wallet | New customers receive `201`, rotated CSRF token, unique `2026XXXXXX` wallet funded at `5000000` kobo (₦50,000), optional 4-digit PIN hash, and opening ledger entry | **PASS** |
| 4 | Session Cart & Guest Preservation | Cart persists across HTTP requests (page refresh); server calculates totals; guest cart preserved after registration/login session ID regeneration | **PASS** |
| 5 | Input & Price-Tampering Guards | Client-supplied `price_kobo`/`total_kobo` rejected (`422 CLIENT_PRICING_FORBIDDEN`); zero/negative quantities rejected (`422`) | **PASS** |
| 6 | Auth & Login Rate Limiting | Wrong password returns `401`; 5 failed attempts trigger `429 RATE_LIMITED` on the 6th attempt | **PASS** |
| 7 | Role & Ownership Isolation | Unauthenticated wallet/admin returns `401`; customer accessing `/admin/*` returns `403`; customer viewing another user's order returns `404` | **PASS** |
| 8 | **Simultaneous Last-Unit Race (2-Way & 6-Way)** | Distinct customer sessions simultaneously POST `/checkout` for Product #2 (`stock = 1`, ₦8,000) via `curl_multi`: exactly `1` returns `201` (balance ₦42,000), all others return `409 OUT_OF_STOCK` (balance untouched at ₦50,000), final stock = `0`, all wallets reconciled | **PASS** |
| 9 | **Idempotency & 4× Double-Click Stress** | Replaying winner's `Idempotency-Key` (and firing 4 simultaneous identical requests) returns the exact original `201` `order_id` with zero extra charges; reusing key with different cart rejected (`409 IDEMPOTENCY_CONFLICT`) | **PASS** |
| 10 | Insufficient Funds Rollback | Purchase exceeding wallet balance rejected with `409 INSUFFICIENT_FUNDS`; wallet balance and product stock completely unchanged | **PASS** |
| 11 | Simulated Top-Up & Reconciliation | `POST /wallet/topup` atomically credits wallet and appends ledger entry; `reconciled === true` verified after top-up and checkout | **PASS** |
| 12 | **4-Digit Transaction PIN & Lockout/Reset** | Missing PIN returns `422 PIN_REQUIRED`; wrong PIN returns `403 INVALID_PIN`; 5 wrong attempts trigger `429 PIN_LOCKED`; password-verified `POST /wallet/pin` resets & unlocks PIN cleanly; valid PIN authorizes checkout & transfers | **PASS** |
| 13 | **User-to-User (P2P) Wallet Transfers** | Recipient lookup by account number/email succeeds; self-transfer rejected (`422`); valid transfer debits sender & credits recipient atomically with dual ledger entries (`transfer_out` + `transfer_in`); idempotency replay prevents double transfer; conflicting retry rejected (`409`) | **PASS** |
| 14 | **Bidirectional Simultaneous P2P (`A ↔ B`)** | Customer 1 sends ₦2,500 to Customer 2 while Customer 2 simultaneously sends ₦1,000 to Customer 1 via `curl_multi`: both succeed `201` with **zero deadlocks** (sorted `wallet_id ASC` locks) and 100% net balance & ledger reconciliation | **PASS** |
| 15 | Admin Inventory, Prices & Image Uploads | Dashboard stats, historical order price preserved after product price change, atomic stock `+3` and negative-stock rejection (`409`), soft deactivation (`DELETE`), valid PNG image upload (`200`), non-image `.php` upload rejection (`422`), admin wallet credit, transaction monitor, and audit logs | **PASS** |
| 16 | Logout & Session Destruction | `POST /auth/logout` returns `204`; subsequent `GET /auth/me` returns `401` | **PASS** |
| 17 | **Database Restart Persistence** | Stopped MariaDB cleanly (`orders = 3, transfers = 4, total_wallet_kobo = 15450000`), restarted `mariadbd`, and verified exact counts and balances survived intact | **PASS** |

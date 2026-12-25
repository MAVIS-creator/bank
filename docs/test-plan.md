# CampusCart — Test Plan & Automated Verification Report

## Automated Test Environment

- **PHP Runtime:** PHP 8.3.6 (`PHP_CLI_SERVER_WORKERS=8` multi-worker server)
- **Database:** MariaDB 10.11.14 (`InnoDB` default engine)
- **Test Runner:** [`tests/run_tests.php`](../tests/run_tests.php)
- **Executed Command:** `php tests/run_tests.php http://127.0.0.1:8080/api/v1`

---

## Executed Automated Test Matrix (85 / 85 Passed)

| # | Test Area | Verified Scenario | Result |
|---|---|---|---|
| 1 | Catalogue & Search | `GET /products` returns 6 seeded active items; search (`q=speaker`), category filter (`Stationery`), `/categories`, and `404` on missing ID | **PASS** |
| 2 | CSRF Protection | `POST /cart/items` without `X-CSRF-Token` rejected with `403 CSRF_INVALID` | **PASS** |
| 3 | Registration & Atomic Wallet | New customers receive `201`, rotated CSRF token, unique `2026XXXXXX` wallet funded at `5000000` kobo (₦50,000), and initial credit ledger row | **PASS** |
| 4 | Session Cart & Guest Preservation | Cart persists across HTTP requests (page refresh); totals calculated strictly on server; guest cart preserved after registration/login session ID regeneration | **PASS** |
| 5 | Input & Price-Tampering Guards | Client-supplied `price_kobo`/`total_kobo` rejected (`422 CLIENT_PRICING_FORBIDDEN`); zero/negative quantities rejected (`422`) | **PASS** |
| 6 | Auth & Rate Limiting | Wrong password returns `401`; 5 failed attempts trigger `429 RATE_LIMITED` on the 6th attempt | **PASS** |
| 7 | Role & Ownership Isolation | Unauthenticated wallet/admin returns `401`; customer accessing `/admin/*` returns `403`; customer viewing another user's order returns `404` | **PASS** |
| 8 | **Phase 8 — Simultaneous Last-Unit Race** | Two distinct customer sessions simultaneously POST `/checkout` for Product #2 (`stock = 1`, ₦8,000) via `curl_multi`: exactly 1 returns `201` (balance ₦42,000), 1 returns `409 OUT_OF_STOCK` (balance ₦50,000), final stock = `0`, both wallets reconciled with ledger | **PASS** |
| 9 | **Stress Race (6-Way Parallel)** | 6 distinct customer sessions simultaneously race for `stock = 1`: `wins = 1`, `out_of_stock = 5`, `other = 0`, final stock = `0` | **PASS** |
| 10 | **Idempotency & Double-Click Safety** | Replaying winner's `Idempotency-Key` (and firing 4 simultaneous identical requests) returns the exact original `201` `order_id` with zero extra charges; reusing key with different cart rejected with `409 IDEMPOTENCY_CONFLICT` | **PASS** |
| 11 | Insufficient Funds Rollback | Purchase exceeding wallet balance rejected with `409 INSUFFICIENT_FUNDS`; wallet balance and product stock completely unchanged | **PASS** |
| 12 | Simulated Top-Up & Reconciliation | `POST /wallet/topup` atomically credits wallet and appends ledger entry; `reconciled === true` verified after top-up and checkout | **PASS** |
| 13 | Admin Inventory, Prices & Uploads | Dashboard stats, historical order price preserved after product price change, atomic stock `+3` and negative-stock rejection (`409`), soft deactivation (`DELETE`), valid PNG image upload (`200`), non-image `.php` upload rejection (`422`), admin wallet credit, transaction monitor, and audit logs | **PASS** |
| 14 | Logout | `POST /auth/logout` returns `204`; subsequent `GET /auth/me` returns `401` | **PASS** |

---

## Remaining Physical Classroom LAN Verification (Phase 12/13)

To complete the final CSC 415 presentation report, execute the live multi-device LAN test on your physical laptop + phones (with internet disconnected) following [`docs/lan-setup-guide.md`](lan-setup-guide.md):
- Verify host laptop access at `http://localhost/bank/public/`
- Verify simultaneous phone/laptop connections at `http://<HOST_IP>/bank/public/` without internet
- Verify Apache/MySQL restart preserves all orders, wallet balances, and inventory in MariaDB

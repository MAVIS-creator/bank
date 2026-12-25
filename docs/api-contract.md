# CSC 415 — CampusCart REST API Contract (Implemented)

**Status:** Implemented and verified against PHP 8.3 + MariaDB 10.11 (InnoDB).

- **Base Path:** `/api/v1` (resolved relative to `public/`, e.g. `http://localhost/bank/public/api/v1` or `http://192.168.1.10/bank/public/api/v1`)
- **Runtime:** PHP 8.1+, PDO (`ATTR_EMULATE_PREPARES = false`), MySQL/MariaDB InnoDB. No internet, CDN, or external payment gateway required.
- **Currency:** All monetary values are integer **kobo** (`5000000` = ₦50,000.00).
- **Timestamps:** ISO 8601 UTC (`YYYY-MM-DDTHH:MM:SSZ`).
- **Pagination:** Default `limit=20`, maximum `limit=100`, `page>=1`.
- **Envelopes:**
  - Success: `{"data": ...}` (or empty body with `204 No Content`)
  - Error: `{"error": {"code": "...", "message": "...", "details": {...}}}`
- **CSRF Header:** Every `POST`, `PATCH`, and `DELETE` request requires `X-CSRF-Token` matching the current PHP session token returned by `GET /auth/session` (or rotated after login/register).

---

## Authentication and Session

| Method | Path | Access | Request / Response |
|---|---|---|---|
| `GET` | `/auth/session` | Public | Returns `{ user, csrf_token, cart_count, cart_revision }` |
| `POST` | `/auth/register` | Public + CSRF | Body: `{ name, email, password }`; `201` `{ user, wallet, csrf_token }`. Atomically creates customer account, `2026XXXXXX` wallet (`5000000` kobo), initial credit ledger entry, and preserves guest cart. |
| `POST` | `/auth/login` | Public + CSRF | Body: `{ email, password }`; `200` `{ user, csrf_token }`. Regenerates session ID, preserves guest cart, rotates CSRF token. Rate-limited (`429 RATE_LIMITED`). |
| `POST` | `/auth/logout` | Signed in + CSRF | Destroys PHP session and expires session cookie; `204 No Content`. |
| `GET` | `/auth/me` | Signed in | Returns `{ id, name, email, role, created_at }`. |
| `PATCH` | `/auth/me` | Signed in + CSRF | Body: `{ name, current_password?, new_password? }`; `200` updated user profile. |

---

## Catalogue

| Method | Path | Access | Request / Response |
|---|---|---|---|
| `GET` | `/products` | Public | Query: `q`, `category`, `page`, `limit`; returns `{ items, pagination }` of active products with `price_kobo`, `stock`, `icon`, `image_url`. |
| `GET` | `/products/{id}` | Public | Active product details or `404 PRODUCT_NOT_FOUND`. |
| `GET` | `/categories` | Public | Distinct active categories with `id`, `name`, `slug`, `product_count`. |

---

## Session Cart

| Method | Path | Access | Request / Response |
|---|---|---|---|
| `GET` | `/cart` | Public | Returns `{ items, total_kobo, item_count, cart_revision, is_valid, warnings }` hydrated with authoritative DB prices and stock. |
| `POST` | `/cart/items` | Public + CSRF | Body: `{ product_id, quantity }`; adds quantity, validates stock (`409 OUT_OF_STOCK`), rejects client pricing fields (`422 CLIENT_PRICING_FORBIDDEN`). |
| `PATCH` | `/cart/items/{id}` | Public + CSRF | Body: `{ quantity }` (positive integer); sets absolute quantity, validates stock. |
| `DELETE` | `/cart/items/{id}` | Public + CSRF | Removes line item from session cart. |
| `DELETE` | `/cart` | Public + CSRF | Clears entire session cart. |

Cart state is stored as `product_id => quantity` in PHP sessions and does not reserve inventory. Every cart mutation increments `cart_revision`.

---

## Wallet, Checkout and Orders

| Method | Path | Access | Request / Response |
|---|---|---|---|
| `GET` | `/wallet` | Customer | Returns `{ id, account_number, balance_kobo, ledger_balance_kobo, reconciled, has_pin, pin_locked, pin_locked_until, currency }`. |
| `GET` | `/wallet/transactions` | Customer | Query: `page`, `limit`; paginated own ledger entries (`credit` / `debit`, references, running `balance_after_kobo`). |
| `POST` | `/wallet/topup` | Customer + CSRF | Body: `{ amount_kobo }` (10,000–50,000,000 kobo); `201` `{ wallet, transaction }`. Simulated self-funding with atomic wallet lock and ledger credit. |
| `POST` | `/wallet/pin` | Customer + CSRF | Body: `{ pin, current_pin?, password? }`; sets or updates 4-digit Transaction PIN (`0-9`) and clears lockout when verified with current PIN or account password. |
| `GET` | `/wallet/recipient` | Customer | Query: `q` (10-digit account number or email); returns `{ name, account_number }` for transfer verification (`422 SELF_TRANSFER_FORBIDDEN` on self, `404` if missing). |
| `POST` | `/wallet/transfer` | Customer + CSRF | Header: `Idempotency-Key`. Body: `{ recipient, amount_kobo, pin, note? }`; `201` atomic, deadlock-free P2P wallet transfer (locks both wallets `ORDER BY id ASC FOR UPDATE`). |
| `GET` | `/wallet/transfers` | Customer | Query: `page`, `limit`; paginated sent and received P2P transfers. |
| `POST` | `/checkout` | Customer + CSRF | Header: `Idempotency-Key` (8–100 chars). Body: `{ cart_revision?, pin? }` (`pin` required whenever wallet has a 4-digit PIN configured). `201` `{ order_id, order_ref, payment_ref, total_kobo, balance_kobo, status, items, created_at }`. |
| `GET` | `/orders` | Customer | Query: `page`, `limit`; paginated own orders with nested line items. |
| `GET` | `/orders/{id}` | Customer | Own order receipt details with historical `unit_price_kobo`, customer info, and `payment_ref`; returns `404 ORDER_NOT_FOUND` if missing or owned by another user. |

### Checkout Transaction Invariants

1. No client-supplied monetary fields (`price_kobo`, `total_kobo`, `amount_kobo`, `balance_kobo`) are accepted (`422 CLIENT_PRICING_FORBIDDEN`).
2. Session cart snapshot is read and the PHP session lock is released before entering the database transaction.
3. Within one InnoDB transaction (with bounded deadlock retry up to 3 attempts):
   - Lock customer wallet (`SELECT ... FROM wallets WHERE user_id = ? FOR UPDATE`).
   - Check `checkout_requests` for `(user_id, idempotency_key)`: replay committed `201` response if intent matches (or cart already cleared), or reject `409 IDEMPOTENCY_CONFLICT` if reused with a different cart.
   - Validate `cart_revision` (`409 STALE_CART`) and non-empty cart (`422 EMPTY_CART`).
   - Lock cart product rows in **strictly ascending `id` order** (`ORDER BY id ASC FOR UPDATE`) to eliminate cross-customer deadlocks.
   - Verify active products, sufficient stock (`409 OUT_OF_STOCK`), authoritative DB prices, and sufficient balance (`409 INSUFFICIENT_FUNDS`).
   - Perform conditional `UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ? AND is_active = 1`.
   - Perform conditional `UPDATE wallets SET balance_kobo = balance_kobo - ? WHERE id = ? AND balance_kobo >= ?`.
   - Insert `orders`, `order_items`, `wallet_transactions` (UNIQUE `order_id`), `checkout_requests` (UNIQUE `(user_id, idempotency_key)`), and `audit_logs`.
   - Commit transaction; rollback everything on any error.
4. After commit, clear the session cart only if `cart_revision` is unchanged.

---

## Administrator

All `/admin/*` endpoints require an authenticated user whose database `role` is `'admin'` (`401` if unauthenticated, `403` if customer).

| Method | Path | Access | Request / Response |
|---|---|---|---|
| `GET` | `/admin/dashboard` | Admin | `{ customer_count, product_count, active_product_count, order_count, sales_kobo, total_wallet_balance_kobo, low_stock_threshold, low_stock_count, low_stock_products, top_products }` |
| `GET` | `/admin/products` | Admin | Query: `q`, `category`, `status` (`all`/`active`/`inactive`), `page`, `limit`. |
| `POST` | `/admin/products` | Admin + CSRF | Body: `{ name, description, category, price_kobo, stock, icon? }`; `201`. |
| `PATCH` | `/admin/products/{id}` | Admin + CSRF | Body: partial `{ name, description, category, price_kobo, icon, is_active }`; `200`. |
| `POST` | `/admin/products/{id}/stock` | Admin + CSRF | Body: `{ delta }` (signed non-zero integer); atomic row-locked adjustment rejecting negative results (`409 INVALID_STOCK_ADJUSTMENT`). |
| `POST` | `/admin/products/{id}/image` | Admin + CSRF | `multipart/form-data` with `image` file (JPEG/PNG/WEBP verified via `finfo`, max 2 MB); stored locally in `public/uploads/products/`. |
| `DELETE` | `/admin/products/{id}` | Admin + CSRF | Soft-deactivates product (`is_active = 0`) to preserve order history. |
| `GET` | `/admin/orders` | Admin | Query: `q`, `page`, `limit`; paginated store orders with customer info. |
| `GET` | `/admin/orders/{id}` | Admin | Full order receipt details. |
| `GET` | `/admin/customers` | Admin | Query: `q`, `page`, `limit`; customers with account number, wallet balance, order count, and total spent. |
| `POST` | `/admin/customers/{id}/wallet/credit` | Admin + CSRF | Body: `{ amount_kobo, reason? }`; `201` admin-controlled wallet credit + ledger & audit entry. |
| `GET` | `/admin/transactions` | Admin | Query: `type` (`credit`/`debit`), `page`, `limit`; platform-wide wallet transaction monitor. |
| `GET` | `/admin/audit-logs` | Admin | Query: `action`, `page`, `limit`; chronological administrative and system activity log. |

---

## HTTP Status Codes

| Code | Meaning |
|---|---|
| `200` | Success |
| `201` | Resource created (registration, order checkout, top-up, product creation) |
| `204` | No content (logout) |
| `400` | Malformed JSON or invalid resource ID |
| `401` | Unauthenticated or invalid login credentials |
| `403` | CSRF violation or insufficient role privileges |
| `404` | Resource not found or not owned by caller |
| `405` | HTTP method not allowed |
| `409` | Domain conflict (`OUT_OF_STOCK`, `INSUFFICIENT_FUNDS`, `IDEMPOTENCY_CONFLICT`, `STALE_CART`, `EMAIL_TAKEN`, `INVALID_STOCK_ADJUSTMENT`) |
| `422` | Input validation or client price-tampering error |
| `429` | Login rate limit exceeded |
| `500` | Generic internal/database error (details hidden when `APP_DEBUG=false`) |

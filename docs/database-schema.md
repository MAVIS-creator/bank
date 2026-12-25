# CampusCart — Database Schema Documentation

CampusCart uses **MySQL 8.0+ / MariaDB 10.4+** with the **InnoDB** transactional storage engine, `utf8mb4_unicode_ci` collation, strict SQL mode, and UTC timestamps (`DATETIME(3)`).

All monetary columns use **unsigned integer kobo** (`BIGINT UNSIGNED`, where `5000000` = ₦50,000.00) to guarantee zero floating-point rounding errors.

---

## Table Summary (11 InnoDB Tables)

| # | Table | Purpose | Key Integrity Constraints |
|---|---|---|---|
| 1 | `users` | Customer & administrator accounts | `UNIQUE(email)`, bcrypt `password_hash`, `role ENUM('customer','admin')` |
| 2 | `categories` | Product classifications | `UNIQUE(name)`, `UNIQUE(slug)` |
| 3 | `products` | Storefront catalog & live inventory | `INT UNSIGNED stock`, `CHECK(price_kobo > 0)`, `FK(category_id)` |
| 4 | `wallets` | Individual simulated bank accounts & 4-digit PIN | `UNIQUE(user_id)`, `UNIQUE(account_number)`, `BIGINT UNSIGNED balance_kobo`, bcrypt `pin_hash`, `pin_failed_attempts`, `pin_locked_until` |
| 5 | `orders` | Customer purchase headers | `UNIQUE(order_ref)`, `UNIQUE(payment_ref)`, `CHECK(total_kobo > 0)`, `FK(user_id)` |
| 6 | `order_items` | Line items per order | Snapshots `product_name` and `unit_price_kobo` to preserve historical pricing |
| 7 | `wallet_transactions` | Immutable credit & debit ledger | `UNIQUE(reference)`, `UNIQUE(order_id)` (prevents double order debits), `CHECK(amount_kobo > 0)` |
| 8 | `wallet_transfers` | Atomic user-to-user P2P transfers | `UNIQUE(reference)`, `UNIQUE(sender_user_id, idempotency_key)`, `CHECK(amount_kobo > 0)` |
| 9 | `checkout_requests` | Checkout idempotency deduplication | `UNIQUE(user_id, idempotency_key)`, `request_hash` (SHA-256 of canonical cart) |
| 10 | `audit_logs` | Administrative & security audit trail | Records `actor_user_id`, `action`, `entity_type`, `entity_id`, `details_json`, `ip_address` |
| 11 | `login_attempts` | Brute-force login rate limiting | Indexed by `(ip_address, attempted_at)` and `(email, attempted_at)` |

---

## Financial & Concurrency Invariants Enforced by Schema + Transactions

1. **Zero Negative Balances or Inventory:** Enforced at three layers — application validation, conditional SQL `WHERE stock >= ?` / `WHERE balance_kobo >= ?`, and `UNSIGNED` column types.
2. **Wallet Ledger Reconciliation:** For every wallet $w$:
   $$\text{wallets.balance\_kobo} = \sum_{\text{credit}} \text{amount\_kobo} - \sum_{\text{debit}} \text{amount\_kobo}$$
3. **Deadlock Prevention:**
   - **Checkout:** Locks customer's own wallet first, then locks cart `products` in strictly ascending `id` order (`ORDER BY id ASC FOR UPDATE`).
   - **P2P Transfers:** Locks both sender and recipient `wallets` in strictly ascending `id` order (`WHERE id IN (?, ?) ORDER BY id ASC FOR UPDATE`), eliminating deadlocks even under simultaneous bidirectional `A ↔ B` transfers.
4. **Idempotent Payments & Transfers:** `UNIQUE(user_id, idempotency_key)` on `checkout_requests` and `UNIQUE(sender_user_id, idempotency_key)` on `wallet_transfers` guarantee network retries return the original committed outcome without duplicate debits.

Full DDL: [`database/schema.sql`](../database/schema.sql) · Seed Data: [`database/seed.sql`](../database/seed.sql).

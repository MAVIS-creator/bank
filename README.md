# CampusCart — CSC 415 LAN-Based E-Commerce & Simulated Wallet System

CampusCart is a complete offline-first, LAN-based e-commerce web application with an internal simulated banking/wallet engine built for **CSC 415**. Multiple students and administrators connected to the same local Wi-Fi network or hotspot can register, browse products, manage session-based shopping carts, send user-to-user wallet transfers, make PIN-protected atomic simulated payments, view printable receipts, and administer store inventory — with **zero internet access, zero CDNs, and zero external payment gateways**.

---

## Technology Stack

| Layer | Technology |
|---|---|
| Frontend | HTML5, CSS3, Vanilla JavaScript (100% locally hosted) |
| Backend | PHP 8.1+ REST API (zero external frameworks/Composer required) |
| Database | MySQL 8.0+ / MariaDB 10.4+ (InnoDB storage engine) |
| DB Access | PDO with native prepared statements (`ATTR_EMULATE_PREPARES = false`) |
| Auth & Cart | Strict PHP Sessions (`HttpOnly`, `SameSite=Lax`) + CSRF tokens |
| Payment Engine | Simulated internal wallet ledger, 4-digit Transaction PIN & P2P transfers (integer **kobo**) |
| Web Server | Apache / XAMPP (or PHP built-in multi-worker server for development) |

---

## Implemented Features

- **Database Foundation (`database/schema.sql`, `database/seed.sql`)**: 11 InnoDB tables (`users`, `categories`, `products`, `wallets`, `orders`, `order_items`, `wallet_transactions`, `wallet_transfers`, `checkout_requests`, `audit_logs`, `login_attempts`) with foreign keys, unsigned balances/stock, and ledger uniqueness constraints.
- **Authentication & Security**: Bcrypt password & 4-digit PIN hashing (`password_hash`/`password_verify`), strict PHP session mode, session ID regeneration on login/register (while preserving guest cart), CSRF tokens on every state-changing request, role-based access control, order ownership isolation, anti-price-tampering validation, login rate limiting (`429`), and 5-attempt PIN lockout (`429`) with password-verified reset.
- **Simulated Banking, 4-Digit PIN & P2P Transfers**: Automatic wallet generation (`2026XXXXXX` account number) funded with **₦50,000.00** (`5000000` kobo) upon registration, 4-digit Transaction PIN protection on checkouts and transfers, atomic deadlock-free user-to-user wallet transfers (recipient verification + sorted `wallet_id ASC` row locks + idempotency), immutable credit/debit ledger, real-time balance reconciliation, simulated customer top-ups, and administrator wallet credits.
- **Catalogue & Inventory**: Server-side product search, category filtering, pagination, live stock badges, out-of-stock protection, admin product creation/editing/soft-deactivation, atomic signed stock deltas, and validated local product image uploads (`public/uploads/products/`).
- **Session Shopping Cart**: Persisted across page refreshes in PHP sessions, guest cart preserved after sign-in/registration, server-calculated totals from authoritative DB prices, and stale-cart/stock warning detection.
- **Atomic Checkout & Concurrency Safety**: Single InnoDB transaction with `SELECT ... FOR UPDATE` wallet lock, idempotency deduplication (`Idempotency-Key`), sorted product row locks (deadlock-free), conditional stock decrement and wallet debit, automatic rollback on failure, and bounded deadlock retries. Verified under parallel simultaneous last-unit races (`stock = 1`).
- **Orders & Printable Receipts**: Customer order history, historical unit price preservation, unique `CC-ORD-...` / `CC-PAY-...` references, and print-ready receipt view (`@media print`).
- **Administrator Portal**: Live dashboard metrics, low-stock alerts, inventory CRUD, order monitoring, customer management, transaction monitor, sales breakdown, and system audit logs.

---

## Quick Installation (XAMPP on Windows / macOS / Linux)

1. **Copy the project** into XAMPP's web root:
   - Windows: `C:\xampp\htdocs\bank`
   - Linux: `/opt/lampp/htdocs/bank`
   - macOS: `/Applications/XAMPP/htdocs/bank`
2. **Start Apache and MySQL** from the XAMPP Control Panel.
3. **Configure environment** (optional — defaults match standard XAMPP `root` with blank password):
   ```bash
   cp .env.example .env
   ```
4. **Install the database** using **either** method:
   - **Option A — CLI (recommended):**
     ```bash
     php database/install.php
     ```
   - **Option B — phpMyAdmin:**
     Open `http://localhost/phpmyadmin`, import [`database/schema.sql`](database/schema.sql), then import [`database/seed.sql`](database/seed.sql).
5. **Open CampusCart in your browser:**
   - Host laptop: `http://localhost/bank/public/`
   - Admin portal: `http://localhost/bank/public/#admin`
   - Other devices on the same Wi-Fi/LAN: `http://<HOST_IP>/bank/public/` (e.g., `http://192.168.1.10/bank/public/`)

See [`docs/lan-setup-guide.md`](docs/lan-setup-guide.md) for complete LAN firewall setup, IP discovery, and classroom demo instructions.

---

## Classroom Test Accounts

All seeded accounts use non-real classroom credentials:

| Role | Email | Password | Account # | Demo PIN | Initial Balance |
|---|---|---|---|---|---|
| Administrator | `admin@campuscart.test` | `Admin1234!` | — | — | — |
| Customer 1 | `student@example.test` | `Student1234!` | `2026000002` | `1234` | ₦50,000.00 |
| Customer 2 | `ada@example.test` | `Student1234!` | `2026000003` | `1234` | ₦50,000.00 |

Product #2 (**Bluetooth speaker**, ₦8,000.00) is seeded with `stock = 1` specifically for the CSC 415 simultaneous last-unit checkout demonstration.

---

## Running Automated Tests (118 Checks)

Start the multi-worker PHP server (or Apache) and run the end-to-end, PIN, P2P transfer, and parallel concurrency test suite:

```bash
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8080 -t public public/router.php
php tests/run_tests.php http://127.0.0.1:8080/api/v1
```

---

## Documentation (Phase 14 Deliverables)

- [REST API Contract](docs/api-contract.md)
- [Database Schema Reference](docs/database-schema.md)
- [System Architecture, Use Cases, ER Diagram & Sequence Flows](docs/architecture.md)
- [Customer User Manual](docs/user-manual.md)
- [Administrator Manual](docs/admin-manual.md)
- [XAMPP & Private LAN Deployment Guide](docs/lan-setup-guide.md)
- [Test Plan & QA Verification Report](docs/test-plan.md)
- [CSC 415 Presentation Slides & Live Demo Script](docs/presentation-slides.md)

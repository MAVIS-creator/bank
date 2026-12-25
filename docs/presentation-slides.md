# CampusCart — CSC 415 Presentation Slides & Live Demo Script

---

## Slide 1 — Title Slide
**CampusCart: Offline LAN-Based E-Commerce & Simulated Banking System**
- Course: **CSC 415**
- Architecture: Local Apache/XAMPP + PHP 8 REST API + MariaDB InnoDB + Vanilla HTML/CSS/JS
- Key Highlight: **Zero internet dependency · Atomic InnoDB Checkout · P2P Wallet Transfers · 4-Digit Transaction PIN**

---

## Slide 2 — Problem Statement & Objectives
- Campus trade and classroom demonstrations often fail when internet connectivity is unreliable or external payment APIs cannot be accessed.
- **Objectives:**
  1. Host a multi-device e-commerce store and simulated wallet on a single laptop over a private Wi-Fi/LAN.
  2. Enforce real authentication, authorization, and session-backed shopping carts.
  3. Prevent overselling, negative balances, deadlocks, and duplicate charges under concurrent multi-user traffic.
  4. Provide real-time administrative monitoring, inventory management, and audit trails.

---

## Slide 3 — Technology Stack (100% Offline)
- **Frontend:** Responsive HTML5, CSS3, Vanilla JavaScript (zero CDNs, inline SVG favicon, print-ready CSS).
- **Backend:** PHP 8.1+ structured into `Core`, `Middleware`, `Services`, and `Controllers` (zero Composer dependencies).
- **Database:** MariaDB/MySQL **InnoDB** via native PDO prepared statements (`ATTR_EMULATE_PREPARES = false`).
- **Money Precision:** All amounts stored in unsigned integer **kobo** (`5000000` = ₦50,000.00).

---

## Slide 4 — System Architecture & Security Controls
- Single host laptop runs Apache/PHP on LAN port `80` while MariaDB binds strictly to `127.0.0.1:3306`.
- `.htaccess` blocks direct web access to `src/`, `config/`, `database/`, `.env`, and disables script execution inside `public/uploads/products/`.
- **Defense-in-Depth Security:**
  - Bcrypt password & 4-digit PIN hashing (`password_hash` / `password_verify`).
  - Strict PHP sessions (`HttpOnly`, `SameSite=Lax`, ID regeneration on login/register preserving guest carts).
  - CSRF tokens on every state-changing API request.
  - Database-backed login rate limiting (`429`) and 5-attempt PIN lockout (`429`) with password-verified reset.
  - Client price-tampering rejection (`422 CLIENT_PRICING_FORBIDDEN`).

---

## Slide 5 — Database Design (11 InnoDB Tables)
- Core Store: `users`, `categories`, `products`, `orders`, `order_items` (preserves historical unit prices).
- Simulated Banking: `wallets` (`2026XXXXXX` account numbers + hashed 4-digit PIN), `wallet_transactions` (immutable ledger with `UNIQUE(order_id)`), `wallet_transfers` (P2P transfers).
- Reliability & Governance: `checkout_requests` (`UNIQUE(user_id, idempotency_key)`), `audit_logs`, `login_attempts`.
- Live invariant: every wallet's balance reconciles mathematically against `SUM(credits) - SUM(debits)`.

---

## Slide 6 — Local Banking Engine (Wallets, PIN & P2P Transfers)
- Automatic 10-digit account creation + ₦50,000.00 opening credit on registration.
- **4-Digit Transaction PIN:** Required on both checkout and P2P transfers; locks after 5 wrong tries and can be reset with account password.
- **User-to-User Transfers:** Lookup recipient by account number or email, verify name, enter PIN, and transfer atomically.
- **Deadlock-Free Locking:** Sender and recipient wallets are always locked in strictly ascending `wallet_id` order (`ORDER BY id ASC FOR UPDATE`), preventing deadlocks even during simultaneous `A ↔ B` transfers.

---

## Slide 7 — Atomic Checkout & Concurrency Control (Highlight Slide)
- Single InnoDB transaction:
  1. Verify 4-digit PIN & release PHP session lock.
  2. Lock customer wallet (`FOR UPDATE`) and check `Idempotency-Key`.
  3. Lock all cart products in sorted `id ASC` order (`FOR UPDATE`).
  4. Verify active stock, authoritative DB prices, and sufficient balance.
  5. Conditionally decrement stock and debit wallet; insert order, items, ledger debit, idempotency record, and audit log; `COMMIT`.
  6. Any failure triggers full automatic `ROLLBACK` — zero lost funds, zero negative stock.

---

## Slide 8 — Administrator Portal
- Protected at `#admin` (`admin@campuscart.test` / `Admin1234!`).
- Real-time KPIs: Registered customers, active products, paid orders, simulated revenue, low-stock alerts.
- Full management tabs: **Inventory** (CRUD, atomic `+1`/`+5`/`−1` stock deltas, local image upload, soft deactivation), **Orders** (printable receipts), **Customers** (one-click wallet credits), **Transactions**, and **Sales & Audit Logs**.

---

## Slide 9 — Quality Assurance & Concurrency Test Results
Automated suite ([`tests/run_tests.php`](../tests/run_tests.php)) executed against an 8-worker PHP 8.3 server + MariaDB 10.11 InnoDB:
- **118 / 118 automated checks passed** (0 failures).
- **2-Way & 6-Way Parallel Last-Unit Race (`stock = 1`):** Exactly `1` winner (`201`, balance ₦42,000), all others rejected with `409 OUT_OF_STOCK` (balances untouched at ₦50,000), final stock `0`.
- **4-Way Double-Click Idempotency Stress Test:** All 4 identical parallel requests returned the exact same `order_id` with a single charge.
- **Simultaneous Bidirectional `A ↔ B` P2P Transfers:** Both succeeded `201` with zero deadlocks and 100% ledger reconciliation.
- **Database Restart Persistence:** All committed orders, transfers, and wallet balances survived a full MariaDB shutdown and restart.

---

## Slide 10 — Live Demonstration Script (5 Minutes)
1. **Reset clean state:** `php database/install.php` (sets Bluetooth speaker to `stock = 1`).
2. **Storefront & Guest Cart:** Browse products on Phone 1, add item to cart, register/sign in -> show guest cart preserved.
3. **4-Digit PIN & P2P Transfer:** On Phone 1 (`student@example.test`, Acct `2026000002`), open Wallet → Send Money → verify `2026000003` (`Adaeze Nwosu`) → send ₦2,500 with PIN `1234` → refresh Phone 2 to show instant credit & ledger entry.
4. **Simultaneous Last-Unit Race:** Both phones add **Bluetooth speaker** (`stock = 1`, ₦8,000), enter PIN `1234`, and tap **Confirm simulated payment** on the count of 3 → show 1 printable receipt + 1 `Out of stock` message with loser's balance untouched.
5. **Admin Portal (`#admin`):** Show live revenue, `Bluetooth speaker` stock = `0`, low-stock alert, transaction monitor, and audit log trail.

---

## Slide 11 — Group Member Contributions *(Edit Before Submission)*

| Member Name | Matric Number | Role / Contribution |
|---|---|---|
| *(Member 1)* | *(Matric No.)* | Project Lead, Architecture & Database Schema |
| *(Member 2)* | *(Matric No.)* | Frontend UI/UX & Live API Integration |
| *(Member 3)* | *(Matric No.)* | Authentication, Security, CSRF & Session Cart |
| *(Member 4)* | *(Matric No.)* | Simulated Wallet Engine, Transaction PIN & P2P Transfers |
| *(Member 5)* | *(Matric No.)* | Atomic Checkout, Concurrency Testing & Documentation |

---

## Slide 12 — Conclusion & Future Enhancements
- CampusCart proves that reliable, concurrency-safe e-commerce and simulated banking can operate smoothly on a zero-internet local network using standard university lab tools (XAMPP, PHP, MariaDB InnoDB).
- Potential future enhancements: optional HTTPS via local classroom CA, downloadable CSV statements, order refund workflows, and barcode pickup verification.

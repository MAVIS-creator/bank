# CampusCart — System Architecture, Use Cases, ER Diagram & Sequence Flows

## 1. Local Network Deployment Architecture

```mermaid
flowchart TD
    Router["Local Wi-Fi Router / Hotspot (No Internet Required)"]
    Router --- Host["Host Laptop (Apache / XAMPP)"]
    Router --- Phone["Customer Phone (Browser)"]
    Router --- Laptop["Customer Laptop (Browser)"]
    Router --- AdminDev["Administrator Device (Browser)"]
    Host --> Public["public/ (HTML, CSS, Vanilla JS + /api/v1 Front Controller)"]
    Public --> Services["PHP 8.1+ Services & Security Middleware"]
    Services --> DB[("MariaDB / MySQL InnoDB (127.0.0.1:3306 ONLY)")]
```

---

## 2. System Use Case Diagram

```mermaid
flowchart LR
    Guest(["Guest Shopper"])
    Customer(["Registered Customer"])
    Admin(["Store Administrator"])

    Guest --> UC1["Browse & Search Catalogue"]
    Guest --> UC2["Manage Session Cart"]
    Guest --> UC3["Register Account + Auto Wallet + 4-Digit PIN"]
    Guest --> UC4["Sign In (Preserves Guest Cart)"]

    Customer --> UC1
    Customer --> UC2
    Customer --> UC5["View Wallet Balance & Ledger"]
    Customer --> UC6["Send P2P Wallet Transfer (4-Digit PIN)"]
    Customer --> UC7["Set / Change / Reset 4-Digit PIN"]
    Customer --> UC8["Simulate Wallet Top-Up"]
    Customer --> UC9["Atomic Checkout (4-Digit PIN + Idempotency)"]
    Customer --> UC10["View Order History & Print Receipts"]

    Admin --> UC11["View Dashboard KPIs & Low-Stock Alerts"]
    Admin --> UC12["Create, Edit, Deactivate & Upload Product Images"]
    Admin --> UC13["Perform Atomic Stock Adjustments"]
    Admin --> UC14["Monitor Orders, Customers & Transactions"]
    Admin --> UC15["Credit Customer Wallets & Inspect Audit Logs"]
```

---

## 3. Database Entity-Relationship Diagram (11 InnoDB Tables)

```mermaid
erDiagram
    users ||--o| wallets : owns
    users ||--o{ orders : places
    users ||--o{ wallet_transactions : records
    users ||--o{ wallet_transfers : sends_or_receives
    users ||--o{ checkout_requests : initiates
    users ||--o{ audit_logs : performs
    categories ||--o{ products : classifies
    orders ||--|{ order_items : contains
    products ||--o{ order_items : referenced_by
    wallets ||--o{ wallet_transactions : tracks
    wallets ||--o{ wallet_transfers : debits_or_credits
    orders ||--o| wallet_transactions : settled_by
    orders ||--o| checkout_requests : deduplicated_by

    users {
        bigint id PK
        varchar name
        varchar email UK
        varchar password_hash
        enum role
        tinyint is_active
    }
    categories {
        bigint id PK
        varchar name UK
        varchar slug UK
    }
    products {
        bigint id PK
        bigint category_id FK
        varchar name
        bigint price_kobo
        int stock
        varchar image_path
        tinyint is_active
    }
    wallets {
        bigint id PK
        bigint user_id UK
        varchar account_number UK
        bigint balance_kobo
        varchar pin_hash
        tinyint pin_failed_attempts
        datetime pin_locked_until
    }
    orders {
        bigint id PK
        varchar order_ref UK
        varchar payment_ref UK
        bigint user_id FK
        bigint total_kobo
        enum status
    }
    order_items {
        bigint id PK
        bigint order_id FK
        bigint product_id FK
        varchar product_name
        bigint unit_price_kobo
        int quantity
    }
    wallet_transactions {
        bigint id PK
        bigint wallet_id FK
        bigint user_id FK
        bigint order_id UK
        varchar reference UK
        enum type
        enum category
        bigint amount_kobo
        bigint balance_after_kobo
    }
    wallet_transfers {
        bigint id PK
        varchar reference UK
        bigint sender_user_id FK
        bigint recipient_user_id FK
        bigint amount_kobo
        varchar idempotency_key
    }
    checkout_requests {
        bigint id PK
        bigint user_id FK
        varchar idempotency_key
        char request_hash
        bigint order_id FK
    }
    audit_logs {
        bigint id PK
        bigint actor_user_id FK
        varchar action
        varchar entity_type
        varchar ip_address
    }
```

---

## 4. Atomic Checkout & Last-Unit Concurrency Sequence

```mermaid
sequenceDiagram
    participant A as Customer A (Session A)
    participant B as Customer B (Session B)
    participant API as PHP CheckoutController
    participant DB as MariaDB InnoDB

    A->>API: POST /api/v1/checkout (Key: K1, PIN: 1234)
    B->>API: POST /api/v1/checkout (Key: K2, PIN: 1234)
    Note over API: Verify 4-digit PIN & release PHP session lock
    API->>DB: Tx A: BEGIN & SELECT wallet(A) FOR UPDATE
    API->>DB: Tx B: BEGIN & SELECT wallet(B) FOR UPDATE
    API->>DB: Tx A: SELECT product(2) ORDER BY id ASC FOR UPDATE
    Note over DB: Tx A acquires exclusive row lock on product(2) (stock=1)
    API->>DB: Tx B: SELECT product(2) ORDER BY id ASC FOR UPDATE (waits)
    DB-->>API: Tx A verifies stock=1 >= 1 & balance >= 800000
    API->>DB: Tx A: UPDATE stock=0, UPDATE wallet-=800000, INSERT order/items/ledger/idempotency
    API->>DB: Tx A: COMMIT (releases product(2) lock)
    DB-->>API: Tx A returns 201 Paid (balance=4200000)
    Note over DB: Tx B wakes up and reads committed stock=0
    DB-->>API: Tx B sees stock=0 < 1 -> ROLLBACK
    API-->>A: 201 Created (Order Receipt)
    API-->>B: 409 Conflict (OUT_OF_STOCK, wallet unchanged at 5000000)
```

---

## 5. Deadlock-Free Bidirectional P2P Transfer Sequence

```mermaid
sequenceDiagram
    participant A as Customer A (Wallet #1)
    participant B as Customer B (Wallet #2)
    participant API as PHP WalletService
    participant DB as MariaDB InnoDB

    A->>API: POST /wallet/transfer (To #2, ₦2,500, PIN: 1234)
    B->>API: POST /wallet/transfer (To #1, ₦1,000, PIN: 1234)
    Note over API: Both sort lock targets strictly ascending: [1, 2]
    API->>DB: Tx A: SELECT wallets WHERE id IN (1, 2) ORDER BY id ASC FOR UPDATE
    API->>DB: Tx B: SELECT wallets WHERE id IN (1, 2) ORDER BY id ASC FOR UPDATE (waits on #1)
    API->>DB: Tx A: Debit #1, Credit #2, Insert transfer + 2 ledger entries, COMMIT
    Note over DB: Tx B acquires locks on #1 then #2 cleanly (no cycle possible)
    API->>DB: Tx B: Debit #2, Credit #1, Insert transfer + 2 ledger entries, COMMIT
    API-->>A: 201 Transfer Confirmed
    API-->>B: 201 Transfer Confirmed
```

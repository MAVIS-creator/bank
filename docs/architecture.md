# CampusCart — System Architecture, ER Diagram & Checkout Flow

## 1. Local Network Deployment Architecture

```mermaid
flowchart TD
    Router["Local Wi-Fi Router / Hotspot (No Internet Required)"]
    Router --- Host["Host Laptop (Apache / XAMPP)"]
    Router --- Phone["Customer Phone (Browser)"]
    Router --- Laptop["Customer Laptop (Browser)"]
    Router --- AdminDev["Administrator Device (Browser)"]
    Host --> Public["public/ (HTML, CSS, Vanilla JS + /api/v1 Front Controller)"]
    Public --> Services["PHP 8.1+ Services & Auth Middleware"]
    Services --> DB[("MariaDB / MySQL InnoDB (127.0.0.1:3306 ONLY)")]
```

---

## 2. Database Entity-Relationship Diagram

```mermaid
erDiagram
    users ||--o| wallets : owns
    users ||--o{ orders : places
    users ||--o{ wallet_transactions : records
    users ||--o{ checkout_requests : initiates
    users ||--o{ audit_logs : performs
    categories ||--o{ products : classifies
    orders ||--|{ order_items : contains
    products ||--o{ order_items : referenced_by
    wallets ||--o{ wallet_transactions : tracks
    orders ||--o| wallet_transactions : settled_by
    orders ||--o| checkout_requests : deduplicated_by

    users {
        bigint id PK
        varchar name
        varchar email UK
        varchar password_hash
        enum role
        tinyint is_active
        datetime created_at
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
        varchar icon
        varchar image_path
        tinyint is_active
    }
    wallets {
        bigint id PK
        bigint user_id UK
        varchar account_number UK
        bigint balance_kobo
        char currency
    }
    orders {
        bigint id PK
        varchar order_ref UK
        varchar payment_ref UK
        bigint user_id FK
        bigint total_kobo
        enum status
        datetime created_at
    }
    order_items {
        bigint id PK
        bigint order_id FK
        bigint product_id FK
        varchar product_name
        bigint unit_price_kobo
        int quantity
        bigint line_total_kobo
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
    checkout_requests {
        bigint id PK
        bigint user_id FK
        varchar idempotency_key
        char request_hash
        enum status
        bigint order_id FK
        smallint http_status
    }
    audit_logs {
        bigint id PK
        bigint actor_user_id FK
        varchar action
        varchar entity_type
        bigint entity_id
        varchar ip_address
    }
```

---

## 3. Atomic Checkout & Last-Unit Concurrency Sequence

```mermaid
sequenceDiagram
    participant A as Customer A (Session A)
    participant B as Customer B (Session B)
    participant API as PHP CheckoutController
    participant DB as MariaDB InnoDB

    A->>API: POST /api/v1/checkout (Idempotency-Key: K1)
    B->>API: POST /api/v1/checkout (Idempotency-Key: K2)
    Note over API: Both release PHP session lock after reading cart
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

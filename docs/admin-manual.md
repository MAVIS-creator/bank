# CampusCart — Administrator Manual (CSC 415)

This manual explains how store administrators monitor sales, manage products and stock, fund customer wallets, and audit system activity in **CampusCart**.

---

## 1. Signing In to the Administrator Portal
1. Open `#account` (e.g. `http://localhost/bank/public/#account` or `http://<HOST_IP>/bank/public/#account`).
2. Sign in with an administrator account:
   - **Seeded Admin Email:** `admin@campuscart.test`
   - **Seeded Admin Password:** `Admin1234!`
3. You are automatically taken to the **Store Management Dashboard** (`#admin`).

> **Security Note:** Administrator authorization is enforced on every `/api/v1/admin/*` endpoint by checking the user's live database role (`role = 'admin'`). Customer accounts receive `403 Forbidden`.

---

## 2. Dashboard KPI Overview
The top summary cards display real-time metrics pulled directly from MariaDB InnoDB:
- **Registered Customers:** Total active customer accounts.
- **Active Products:** Currently purchasable products vs. total catalog entries (including deactivated items).
- **Paid Orders:** Total completed checkouts.
- **Simulated Revenue:** Total NGN collected across paid orders.
- **Low-Stock Items:** Count of active products at or below `LOW_STOCK_THRESHOLD` (default `3`), accompanied by an amber alert banner in the Inventory tab.

---

## 3. Managing Inventory (`Inventory` Tab)

### Adding a New Product
Fill out the **Add new product** form on the right:
- **Name**, **Category** (existing or new — new categories are created automatically), **Description**, **Price (NGN)**, **Initial Stock**, and optional **Emoji Icon**, then click **Create product**.

### Atomic Stock Adjustments (`+1`, `+5`, `−1`)
Use the stock delta buttons beside any product. Adjustments execute inside an InnoDB `SELECT ... FOR UPDATE` transaction and reject any decrement that would make stock negative.

### Editing a Product & Uploading Local Images
1. Click **Edit** beside any product to populate the edit panel.
2. Update metadata or price and click **Save product changes**. Existing customer orders preserve the historical unit price paid at checkout.
3. Below the edit form, select a **PNG, JPEG, or WEBP** image (max 2 MB) and click **Upload image**. Images are MIME-verified on the server and saved locally inside `public/uploads/products/` (with script execution disabled).

### Deactivating & Reactivating Products
Click **Deactivate** to hide a product from the public storefront without deleting historical order references. Click **Activate** anytime to restore it.

---

## 4. Monitoring Orders (`Orders` Tab)
View every customer purchase across the store, including order reference (`CC-ORD-...`), customer name/email, itemized list, total paid, status, and timestamp. Click **Details** to view or print the full receipt (`#admin-order/{id}`).

---

## 5. Managing Customers & Crediting Wallets (`Customers` Tab)
Inspect every registered customer's 10-digit account number, live simulated balance, order count, and total spent. Click **`+₦10,000`** to issue an immediate administrator-controlled wallet credit (recorded in both `wallet_transactions` and `audit_logs`).

---

## 6. Monitoring Transactions (`Transactions` Tab)
Review a real-time ledger of every financial movement across CampusCart:
- `initial_credit` (opening ₦50,000 balance)
- `order_payment` (checkout debits)
- `transfer_out` / `transfer_in` (user-to-user P2P transfers)
- `top_up` (customer simulated top-ups)
- `admin_adjustment` (administrator credits)

---

## 7. Sales Breakdown & Audit Trail (`Sales & Audit Logs` Tab)
- **Top Selling Products:** Ranked list of products by simulated revenue and units sold.
- **System Activity & Audit Logs:** Chronological trail of authentication events, PIN changes/lockouts, checkouts, P2P transfers, stock updates, and product edits, including actor email and client IP address.

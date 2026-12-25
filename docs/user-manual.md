# CampusCart — Customer User Manual (CSC 415)

Welcome to **CampusCart**, your offline campus marketplace and simulated banking wallet running on the local network.

---

## 1. Accessing CampusCart
Open any modern browser on a phone or laptop connected to the classroom Wi-Fi/hotspot and visit the host URL provided by the administrator (for example, `http://192.168.1.10/bank/public/`).

---

## 2. Creating an Account & Setting Your 4-Digit Transaction PIN
1. Click **Sign in** in the top navigation bar, then select **New here? Create an account** (`#register`).
2. Enter your **Full Name**, **Email Address**, **Password** (minimum 8 characters), and a **4-Digit Transaction PIN** (numbers `0–9` only).
3. Click **Create account & wallet**.
4. CampusCart automatically:
   - Creates your customer profile.
   - Generates a unique 10-digit simulated wallet account number (e.g., `2026000004`).
   - Credits your wallet with **₦50,000.00** in simulated funds.
   - Preserves any items you already added to your shopping cart before signing up.

---

## 3. Browsing, Searching & Managing Your Cart
1. On the **Shop** screen (`#shop`), search by keyword or filter by category (`Electronics`, `Stationery`, `Accessories`).
2. Each product displays its live price in NGN and current stock count. Items with `0` stock are marked **Out of stock** and disabled.
3. Click **Add to cart** on any in-stock product. Your cart counter in the header updates immediately.
4. Click **Cart** (`#cart`) to adjust quantities (`+` / `−`), remove lines, or clear the cart. Your cart is stored in your server session and survives page refreshes.

---

## 4. Paying with Your Simulated Wallet (Checkout)
1. From **Cart**, click **Proceed to checkout** (`#checkout`).
2. Review your server-verified item list, total cost, and available simulated wallet balance.
3. Enter your **4-Digit Transaction PIN** (seeded demo accounts use `1234`).
4. Click **Confirm simulated payment**.
   - If stock is available and your balance is sufficient, your wallet is debited, inventory decreases atomically, and you are redirected to your **Printable Payment Receipt** (`#order/{id}`).
   - If another shopper bought the last unit milliseconds before you, CampusCart safely rejects the order (`Out of stock`) without charging your wallet.
   - Double-clicking or retrying after a temporary network drop will never charge you twice.

---

## 5. Viewing Order History & Printing Receipts
1. Open **Orders** (`#orders`) from the navigation bar to see all past purchases, references (`CC-ORD-...`), totals, and dates.
2. Click **View receipt** on any order to see the itemized breakdown (with historical unit prices preserved even if store prices change later) and click **Print receipt** for a clean print-ready copy.

---

## 6. Using Your Simulated Wallet & P2P Transfers
Open **Wallet** (`#wallet`) to view your live balance, 10-digit account number, ledger reconciliation badge (`Reconciled ✓`), and PIN status.

### A. Sending Money to Another Student (P2P Transfer)
1. In the right-hand panel, select the **Send Money** tab.
2. Enter the recipient's **10-digit Account Number** (e.g., `2026000003`) or **Email** (e.g., `ada@example.test`) and click **Verify** to confirm their name before sending.
3. Enter the **Amount (NGN)**, an optional **Note**, and your **4-Digit Transaction PIN**.
4. Click **Send transfer**. Both your wallet and the recipient's wallet update instantaneously and atomically.

### B. Managing or Resetting Your 4-Digit Transaction PIN
1. Select the **PIN** tab inside **Wallet**.
2. To change your PIN, enter your **Current PIN** and **New 4-Digit PIN**.
3. If your PIN is locked after 5 wrong attempts (or forgotten), leave **Current PIN** blank, enter your **Account Password**, enter a **New 4-Digit PIN**, and click **Update Transaction PIN** to unlock immediately.

### C. Simulating Wallet Funding (Top-Up)
1. Select the **Top-Up** tab inside **Wallet**, enter a simulated NGN amount (₦100 – ₦500,000), and click **Add simulated funds**.

---

## 7. Updating Profile & Signing Out
Click your name in the top-right navigation bar (`#account`) to update your full name, change your account password, or **Sign out**.

# CampusCart — Complete XAMPP, Admin Portal & Private LAN Setup Guide

This guide covers every step needed to install, run, administer, troubleshoot, and demonstrate CampusCart on a laptop using **XAMPP** and connect multiple phones/laptops over a private local network **without internet access**.

---

## 1. Prerequisites

- **XAMPP** with **PHP 8.1+** and **MariaDB/MySQL** (download once before going offline).
- A Wi-Fi router or a phone's **Personal Hotspot** (mobile data / internet can be turned **off**).

---

## 2. Step-by-Step Installation on the Host Laptop

### Step 1 — Place the Repository in XAMPP `htdocs`
Clone or copy the `bank` repository folder into XAMPP's `htdocs` directory:
- **Windows:** `C:\xampp\htdocs\bank`
- **Linux:** `/opt/lampp/htdocs/bank`
- **macOS:** `/Applications/XAMPP/htdocs/bank`

Verify that `C:\xampp\htdocs\bank\public\index.html` exists.

### Step 2 — Start Apache and MySQL
Open **XAMPP Control Panel** and click **Start** next to both:
- **Apache** (Port `80` / `443`)
- **MySQL** (Port `3306`)

Wait until both indicators turn green.

### Step 3 — Configure `.env` (Only if your MySQL has a password)
By default, CampusCart connects to:
- Host: `127.0.0.1`
- Port: `3306`
- Database: `campuscart`
- User: `root`
- Password: *(empty — standard XAMPP default)*

If you set a MySQL `root` password or use a custom port, copy `.env.example` to `.env` and edit the values:
```bash
cp .env.example .env
```
*(On Windows Command Prompt: `copy .env.example .env`)*

### Step 4 — Create and Seed the Database (Choose Option A or B)

#### Option A — One-Command CLI Installer (Recommended)
Open Command Prompt / PowerShell / Terminal in the `bank` folder and run:
```bash
php database/install.php
```
*(If `php` is not on your Windows PATH, run `C:\xampp\php\php.exe database\install.php`.)*

This automatically creates the `campuscart` database, creates all 10 InnoDB tables, and seeds the 6 starter products + classroom test accounts. You can re-run this command anytime to reset the demo cleanly before a presentation!

#### Option B — phpMyAdmin (Browser GUI)
1. Visit `http://localhost/phpmyadmin` on the host laptop.
2. Click the **Import** tab at the top.
3. Choose `database/schema.sql` and click **Import** (this creates the `campuscart` database and all 10 InnoDB tables).
4. Click **Import** again, choose `database/seed.sql`, and click **Import** (this loads the categories, 6 products, wallets, and test accounts).

### Step 5 — Verify on the Host Laptop
Open your browser and visit:
- **Storefront:** `http://localhost/bank/public/`
  *(Visiting `http://localhost/bank/` automatically redirects to `http://localhost/bank/public/`.)*

You should immediately see the 6 seeded products loaded from MariaDB (including **Bluetooth speaker** with `1 in stock`).

---

## 3. Accessing the Administrator Portal

The Admin Dashboard is built into the same application and is strictly protected by PHP session + database role authorization (`401`/`403` for non-admins).

### How to Open the Admin Page
1. Visit `http://localhost/bank/public/#account` (or click **Sign in** in the top bar).
2. Sign in with the seeded administrator credentials:
   - **Email:** `admin@campuscart.test`
   - **Password:** `Admin1234!`
3. You are automatically redirected to the Admin Portal at:
   - **Host URL:** `http://localhost/bank/public/#admin`
   - **LAN URL:** `http://<HOST_IP>/bank/public/#admin`

### What Is Available Inside the Admin Portal
- **KPI Summary Cards:** Registered Customers, Active/Total Products, Paid Orders, Total Simulated Revenue, and Low-Stock Alert Count.
- **Inventory Tab:**
  - View all active and inactive products with live stock counts and low-stock alert banner.
  - Atomic stock adjustments (`+1`, `+5`, `−1` — prevents negative stock).
  - Create new products (name, category, description, price in NGN, initial stock, emoji icon).
  - Edit existing products (name, category, description, price, icon) without altering historical order prices.
  - Upload local product images (PNG/JPEG/WEBP up to 2 MB, saved offline in `public/uploads/products/`).
  - Soft-deactivate or reactivate products (preserves historical order data).
- **Orders Tab:** View every customer order with references, items, totals, timestamps, and full printable receipt details (`#admin-order/{id}`).
- **Customers Tab:** View all registered customers, their generated wallet account numbers (`2026XXXXXX`), live wallet balances, order counts, total spent, and a one-click `+₦10,000` admin wallet credit button.
- **Transactions Tab:** Monitor every credit and debit entry across all simulated wallets with references and running balances.
- **Sales & Audit Logs Tab:** Top-selling products revenue breakdown and the full chronological audit trail (logins, registrations, checkouts, stock changes, wallet credits, product edits) with actor and client IP address.

---

## 4. Connecting Multiple Devices Over a Private LAN (Offline)

### Step 1 — Join the Same Local Network
Connect the host laptop and all classmate phones/laptops to the same Wi-Fi router or mobile hotspot. Internet access is **not** needed.

### Step 2 — Find the Host Laptop's Private IPv4 Address
- **Windows:** Open Command Prompt and run `ipconfig`. Look under **Wireless LAN adapter Wi-Fi** for `IPv4 Address` (for example, `192.168.1.10` or `192.168.43.15`).
- **macOS / Linux:** Run `ip addr` or `ifconfig` and look for the Wi-Fi interface IPv4 address.

### Step 3 — Allow Apache Through the Private-Network Firewall
- **Windows:**
  1. Open **Windows Defender Firewall** → **Allow an app or feature through Windows Defender Firewall**.
  2. Click **Change settings**, find **Apache HTTP Server**, check **Private** (leave **Public** unchecked), and click **OK**.
- **Linux (ufw):** `sudo ufw allow from 192.168.0.0/16 to any port 80 proto tcp`

### Step 4 — Lock Down Direct MySQL Access
Ensure MariaDB/MySQL only accepts local connections from PHP on the host laptop:
- In XAMPP's `mysql/bin/my.ini` (or `my.cnf`), verify:
  ```ini
  bind-address = 127.0.0.1
  ```
- Do **not** open port `3306` in your firewall.

### Step 5 — Open CampusCart on Classmate Devices
On any phone or laptop connected to the same Wi-Fi/hotspot, open the browser and go to:
- **Storefront:** `http://<HOST_IP>/bank/public/` (e.g. `http://192.168.1.10/bank/public/`)
- **Admin Portal:** `http://<HOST_IP>/bank/public/#admin`

*(Note: Plain HTTP is used for classroom LAN access because self-signed HTTPS certificates require installing a custom CA on every student device. Use only on a trusted private classroom network and never enter real passwords.)*

---

## 5. CSC 415 Live Classroom Concurrency Demo Procedure

1. Reset the database right before the demo so **Bluetooth speaker** has `stock = 1`:
   ```bash
   php database/install.php
   ```
2. **Phone 1:** Visit `http://<HOST_IP>/bank/public/`, sign in as `student@example.test` / `Student1234!`, add **Bluetooth speaker** (₦8,000, `1 in stock`) to cart, and open **Checkout**.
3. **Phone 2:** Visit `http://<HOST_IP>/bank/public/`, sign in as `ada@example.test` / `Student1234!`, add **Bluetooth speaker** to cart, and open **Checkout**.
4. Count down `3, 2, 1` and tap **Confirm simulated payment** on both phones simultaneously.
5. **Expected Live Result:**
   - Exactly **one** phone succeeds, lands on the printable receipt (`CC-ORD-...`), and its wallet balance drops from **₦50,000.00** to **₦42,000.00**.
   - The second phone receives an **Out of stock** error and its wallet stays untouched at **₦50,000.00**.
   - On the host laptop, sign in to `#admin` as `admin@campuscart.test` / `Admin1234!` to show `Bluetooth speaker` stock is **0**, Paid Orders = **1**, Simulated Revenue = **₦8,000.00**, and Audit Logs recorded the transaction.

---

## 6. Common XAMPP Troubleshooting

| Issue | Fix |
|---|---|
| `404 Not Found` on `/api/v1/...` | Ensure `mod_rewrite` is enabled in `httpd.conf` (`LoadModule rewrite_module modules/mod_rewrite.so`) and `AllowOverride All` is set on the `htdocs` `<Directory>` block, then restart Apache. |
| `A database error occurred` | Confirm MySQL is started in XAMPP Control Panel, `campuscart` database was imported, and `.env` matches your MySQL `DB_USER`/`DB_PASS`/`DB_PORT`. |
| Phones cannot load `http://<HOST_IP>/bank/public/` | Confirm both devices are on the exact same Wi-Fi/hotspot (some campus/router Wi-Fi networks enable "AP Isolation" which blocks device-to-device traffic — use a phone hotspot or personal router instead) and Apache is allowed on Private Firewall. |
| Apache won't start (Port 80 busy) | Change Apache's `Listen 80` in `httpd.conf` to `Listen 8080` and access `http://<HOST_IP>:8080/bank/public/`. |
| Want to run without XAMPP (PHP CLI only) | Start MariaDB/MySQL, run `php database/install.php`, then start `PHP_CLI_SERVER_WORKERS=8 php -S 0.0.0.0:8080 -t public public/router.php` and visit `http://<HOST_IP>:8080/`. |

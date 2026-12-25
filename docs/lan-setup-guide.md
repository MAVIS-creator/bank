# CampusCart — XAMPP & Private LAN Deployment Guide (Phase 12)

This guide walks through hosting CampusCart on one laptop via XAMPP so multiple classmates (phones and laptops) can connect over a private Wi-Fi router or mobile hotspot **with no internet connection**.

---

## 1. Install and Prepare XAMPP

1. Install **XAMPP** (PHP 8.1+ and MariaDB/MySQL included).
2. Clone or copy this repository into XAMPP's `htdocs` folder as `bank`:
   - Windows: `C:\xampp\htdocs\bank`
   - Linux: `/opt/lampp/htdocs/bank`
   - macOS: `/Applications/XAMPP/htdocs/bank`
3. Open **XAMPP Control Panel** and start **Apache** and **MySQL**.

---

## 2. Create and Seed the Database

### Option A — Command Line (Fastest)
Open a terminal in the project folder (`C:\xampp\htdocs\bank`) and run:
```bash
php database/install.php
```
(On Windows, if `php` is not on PATH, run `C:\xampp\php\php.exe database\install.php`.)

### Option B — phpMyAdmin
1. Open `http://localhost/phpmyadmin` on the host laptop.
2. Go to the **Import** tab and import `database/schema.sql`.
3. Import `database/seed.sql`.

---

## 3. Verify Apache Security & `.htaccess`

CampusCart includes three `.htaccess` files that work automatically with XAMPP's default `AllowOverride All`:
- **Root `.htaccess`**: Blocks direct HTTP access to `.env`, `config/`, `database/`, `docs/`, `src/`, and `tests/`, and redirects `/bank/` to `/bank/public/`.
- **`public/.htaccess`**: Rewrites `/api/v1/*` requests to `public/api/index.php` and adds security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`).
- **`public/uploads/products/.htaccess`**: Disables script execution inside the uploaded product images folder.

### Restrict Direct MySQL Access (Important!)
Confirm MariaDB/MySQL only listens locally so classmates cannot connect directly to port `3306`:
- In XAMPP's `mysql/bin/my.ini` (or `my.cnf`), ensure:
  ```ini
  bind-address = 127.0.0.1
  ```
- Do **not** open TCP port `3306` in your laptop's firewall.

---

## 4. Connect Devices on a Private LAN (No Internet Needed)

1. Connect the **host laptop** and all **client devices** (phones/laptops) to the same Wi-Fi router or mobile hotspot (mobile data/internet can be turned completely off).
2. Find the host laptop's private IPv4 address:
   - **Windows:** `ipconfig` (look for Wireless LAN adapter `IPv4 Address`, e.g. `192.168.1.10` or `192.168.43.15`)
   - **macOS / Linux:** `ip addr` or `ifconfig`
3. Allow **Apache HTTP Server (TCP port 80)** through the host laptop's firewall for **Private networks only**:
   - Windows Defender Firewall → *Allow an app through firewall* → check **Private** for *Apache HTTP Server* (leave **Public** unchecked).
4. Access CampusCart:
   - Host laptop: `http://localhost/bank/public/`
   - Classmate phones & laptops: `http://<HOST_IP>/bank/public/` (for example, `http://192.168.1.10/bank/public/`)

---

## 5. CSC 415 Live Classroom Concurrency Demo Procedure

1. Reset the database before the presentation so **Bluetooth speaker** has `stock = 1`:
   ```bash
   php database/install.php
   ```
2. On **Phone 1**, open `http://<HOST_IP>/bank/public/`, sign in as `student@example.test` / `Student1234!`, and add **Bluetooth speaker** (₦8,000, `1 in stock`) to cart, then open **Checkout**.
3. On **Phone 2**, open `http://<HOST_IP>/bank/public/`, sign in as `ada@example.test` / `Student1234!`, and add **Bluetooth speaker** to cart, then open **Checkout**.
4. Count down `3, 2, 1` and tap **Confirm simulated payment** simultaneously on both phones.
5. **Observed result:**
   - Exactly **one** student succeeds (`201`), receives a receipt, and sees their wallet drop from **₦50,000** to **₦42,000**.
   - The second student receives an **Out of stock** (`409 OUT_OF_STOCK`) notice and their wallet stays untouched at **₦50,000**.
   - The Administrator dashboard (`admin@campuscart.test` / `Admin1234!`) confirms `Bluetooth speaker` stock is **0**, Paid Orders is **1**, Simulated Revenue is **₦8,000**, and Audit Logs record the entire sequence.
6. **HTTP on LAN note:** Plain HTTP is used because self-signed HTTPS certificates trigger browser trust warnings on classroom devices without a CA. Host only on a trusted private classroom network and never use real passwords or personal financial credentials.

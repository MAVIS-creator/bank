# CSC 415 — Proposed API contract (Phase 2)
Status: designed, not implemented. Same-origin PHP JSON endpoints under /api/v1 (Apache routing or a PHP front controller). Use PHP 8.1+, PDO and MySQL/MariaDB with InnoDB. No CDN, internet or payment gateway needed. All money is integer kobo (5000000 = ₦50,000). All timestamps ISO 8601 UTC. Pagination defaults 20, maximum 100. JSON responses: {"data":...} or {"error":{"code":"...","message":"..."}}. No real credentials in test data.

## Authentication and session
| Method | Path | Access | Request / response |
|---|---|---|---|
| GET | /auth/session | Public | current user or null; CSRF token |
| POST | /auth/register | Public + CSRF | name,email,password; 201 user; create wallet and initial credit atomically |
| POST | /auth/login | Public + CSRF | email,password; 200 user and rotated CSRF token |
| POST | /auth/logout | Signed in + CSRF | destroy session; 204 |
| GET | /auth/me | Signed in | id,name,email,role |
## Catalogue
| Method | Path | Access | Request / response |
|---|---|---|---|
| GET | /products | Public | q,category,page,limit; list of active products, stock, price_kobo |
| GET | /products/{id} | Public | product or 404 |
| GET | /categories | Public | distinct active product categories |
## Session cart
| Method | Path | Access | Request / response |
|---|---|---|---|
| GET | /cart | Public | items with product_id,quantity,price_kobo,available_stock; total_kobo |
| POST | /cart/items | Public + CSRF | product_id,quantity; add quantity |
| PATCH | /cart/items/{id} | Public + CSRF | quantity (absolute positive integer) |
| DELETE | /cart/items/{id} | Public + CSRF | remove line |
| DELETE | /cart | Public + CSRF | clear cart |
Cart stored as product ID => quantity in PHP session; database is authoritative for price/stock. Cart does not reserve inventory. Regenerate session ID on login and preserve guest cart. Release session lock when appropriate, but prevent stale cart mutation during checkout or use cart revision.
## Wallet, checkout and orders
| Method | Path | Access | Request / response |
|---|---|---|---|
| GET | /wallet | Customer | balance_kobo |
| GET | /wallet/transactions | Customer | paginated own ledger entries |
| POST | /checkout | Customer + CSRF | Idempotency-Key header, cart_revision; 201 order_id,total_kobo,balance_kobo,status; repeat same key returns original outcome |
| GET | /orders | Customer | paginated own orders |
| GET | /orders/{id} | Customer | own order, items, payment reference; 404 if not owned |
No client-supplied totals or wallet amounts accepted. Checkout uses one database transaction: lock customer wallet, check existing idempotency record, lock product rows in sorted ID order, verify active stock and server prices, validate balance, conditional stock decrement, debit wallet, insert order/items/ledger, commit; then clear purchased session cart. Roll back all changes on failure. Unique (user_id,idempotency_key) and unique ledger order_id. Retry deadlocks only within a bounded policy. Duplicate keys with different checkout intent are rejected. Failed checkouts never debit wallets. Use current committed order if response lost. Two separate sessions competing for stock=1 must yield one success and one 409 OUT_OF_STOCK.
## Administrator
| Method | Path | Access | Request / response |
|---|---|---|---|
| GET | /admin/dashboard | Admin | product count, order count, sales_kobo, low-stock count |
| GET | /admin/products | Admin | paginated inventory including inactive |
| POST | /admin/products | Admin + CSRF | name,description,category,price_kobo,stock,image (optional local asset reference); 201 |
| PATCH | /admin/products/{id} | Admin + CSRF | editable metadata, price_kobo, active |
| POST | /admin/products/{id}/stock | Admin + CSRF | signed integer delta; atomic adjustment, nonnegative result |
| DELETE | /admin/products/{id} | Admin + CSRF | deactivate rather than delete historical data |
| GET | /admin/orders | Admin | paginated orders and customer details |
| GET | /admin/orders/{id} | Admin | order details |
## HTTP and security
200 success, 201 creation, 204 no content, 400 malformed, 401 unauthenticated, 403 role/CSRF violation, 404 missing/not owned, 409 stock/balance/idempotency conflict, 422 validation, 429 login rate limit, 500 generic error. PHP password_hash/password_verify, parameterized PDO queries, strict session mode, HttpOnly/SameSite=Lax cookies, Secure under HTTPS, random CSRF token on every write, validation/escaping, role checks on every admin route, no sensitive error output. Use same-origin requests and no permissive CORS. Host on trusted private LAN and explain HTTP limitations. Never expose MySQL port to classmates.
## Frontend integration
Replace browser mock state with fetch requests using credentials: same-origin; load CSRF via session endpoint. Render server responses, handle stock/balance conflicts with cart refresh, preserve an idempotency key through retries, and never trust browser role or price. Local product art can be replaced with local images. API route paths are proposed and may be adjusted consistently when implementing the PHP router.

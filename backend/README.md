# KidoNest PHP API foundation

This directory contains a dependency-free PHP API for the KidoNest storefront and Admin frontend. It provides versioned routing, JSON error handling, exact-origin CORS, database readiness checks, a CLI migration runner, Admin authentication, and product catalogue APIs.

## Requirements

- PHP 8.4 CLI/runtime
- PDO, the `pdo_mysql` extension, and `fileinfo` (for product image uploads)
- MySQL or MariaDB
- Apache `mod_rewrite` when using the supplied `.htaccess`

No Composer packages are required.

## Local setup (Windows PowerShell)

From the project directory:

```powershell
Set-Location D:\projects\Kidonest\backend
Copy-Item .env.example .env
```

Edit `.env` with the local database host, database name, username, password, and exact browser origins. Do not commit `.env` or use real credentials in `.env.example`. The database and user must already exist; the API does not create them.

Start the API using PHP's built-in development server:

```powershell
php -S 127.0.0.1:8000 -t public public/router.php
```

Test the live endpoint:

```powershell
curl.exe -i http://127.0.0.1:8000/api/v1/health/live
```

Test readiness (requires a reachable configured MySQL/MariaDB database):

```powershell
curl.exe -i http://127.0.0.1:8000/api/v1/health/ready
```

The live route does not access the database. The ready route runs `SELECT 1`; on a database/configuration failure it returns HTTP 503 with a generic JSON error and logs internal diagnostics to the PHP/server error log.

## Admin authentication

The backend exposes:

- `POST /api/v1/admin/auth/login` with JSON `{"email":"...","password":"..."}`.
- `POST /api/v1/admin/auth/logout`, requiring the `X-CSRF-Token` returned by login or `/me`.
- `GET /api/v1/admin/auth/me`.

Authentication uses server-side PHP sessions. Cookies are HttpOnly, SameSite=Lax, scoped to `/api/v1/admin`, and Secure when PHP detects HTTPS. Only active accounts can log in. Invalid, unknown, and inactive-account credentials receive the same response. Login failures are rate-limited per client IP (10 failures per 15 minutes); short-lived IP records are removed after 24 hours.

After applying migrations, create the first Owner interactively:

```powershell
php bin/create-owner.php
```

The password is entered through a hidden terminal prompt and is never echoed. The command refuses to create another Owner. Do not pipe passwords or add a default password.

Run the integration tests only against an isolated local/test database with the API server running. The tests insert and remove temporary admin accounts and rate-limit records:

```powershell
php tests/auth_integration.php
```

The test runner creates uniquely named temporary accounts and removes them in a `finally` cleanup. It also exercises the rate limiter using a documentation-only IP address.

Run the product API integration test against the same isolated local/test database with the API server running:

```powershell
php tests/product_integration.php
```

It creates temporary Admin/product fixtures and a test image, exercises authenticated CRUD and the published-only public API, and removes its fixtures afterward.

Run the category API integration test against the same isolated local/test database with the API server running:

```powershell
php tests/category_integration.php
```

It creates uniquely named temporary categories, a product, and an Admin fixture; exercises category validation, hierarchy, product deletion protection, and active-only Storefront visibility; then removes those fixtures.

## Product catalogue

The Admin Products page uses these authenticated endpoints:

- `GET /api/v1/admin/products` (supports `page`, `limit`, `q`, `category`, `status`, `stock`, and `sort`)
- `GET /api/v1/admin/products/{id}`
- `POST /api/v1/admin/products`
- `PATCH /api/v1/admin/products/{id}`
- `DELETE /api/v1/admin/products/{id}`

Write requests require the in-memory CSRF token returned by Admin auth in `X-CSRF-Token`. Product images are optional multipart uploads (up to five JPEG, PNG, WebP, or GIF files, 5 MB each). They are stored under the private `storage/products/` directory, not the public webroot. The web server/PHP account must be able to write to that directory. The API serves Admin images through authenticated routes.

## Categories

The Admin Categories page uses database-backed category records with optional one-level subcategories. Admin endpoints are `GET/POST /api/v1/admin/categories` and `GET/PATCH/DELETE /api/v1/admin/categories/{id}`; the public `GET /api/v1/store/categories` endpoint returns active categories only. A category assigned to a product or containing subcategories cannot be deleted. Products can be assigned only to active categories; published products in inactive categories are hidden from the public catalogue.

The categories migration is forward-only. It seeds the existing standard category slugs, backfills any other product category slugs, widens `products.category_slug`, and adds a foreign key. Review the migration and take a database backup before applying it to an existing database.

The Storefront reads published products from:

- `GET /api/v1/store/products` (supports `page`, `limit`, `q`, and `category`)
- `GET /api/v1/store/products/{slug}`
- `GET /api/v1/store/media/{publicId}`

Draft products and their images are not exposed through these public routes. Responses use the existing `{ "data": ... }` envelope. Published product responses include active variants with `publicId`, `sizeLabel`, `colorName`, `optionValues`, effective `price`/`salePrice`, and `inStock`. Simple products without variant rows are represented by a single compatible public option. Inactive variants are not included in public responses.

When developing locally, configure `window.KIDONEST_API_BASE_URL` for the Admin API origin (for example `http://127.0.0.1:8000`) and `window.KIDONEST_API_BASE` for the Storefront API base (for example `http://127.0.0.1:8000/api/v1`) before loading the respective scripts. Production deployments should route `/api/v1` to the backend and configure exact frontend origins in CORS.

## Database migrations

Run the non-mutating filename discovery check first. It does not connect to the database or execute migration files:

```powershell
php bin/migrate.php --dry-run
```

Apply migrations (creates the Admin authentication, product catalogue, and migration tracking tables):

```powershell
php bin/migrate.php
```

The Phase 2 migration creates `admin_users` and `admin_login_attempts`. The product catalogue migration creates `products` and `product_images` (with a cascading product-image foreign key). The Phase 6 migration adds product low-stock thresholds, product variants, a cross-catalog SKU registry, and append-only inventory movement records. Inventory adjustment writes lock the target stock row and run with their movement insert in one transaction; the `Idempotency-Key` header prevents duplicate stock changes. The runner also ensures `schema_migrations` exists and records applied migrations. There is no rollback command; MySQL/MariaDB DDL may auto-commit. Future migration files belong in `database/migrations/`, must be named `YYYYMMDDHHMMSS_lowercase_description.php`, and must return a callable that accepts a `PDO` instance. The callable should be idempotent where possible. Review and test schema changes before applying them.

The shipping and order migration creates the shipping-zone, cart, order, order-item, and status-history tables. It intentionally does not seed delivery areas or prices: configure the real service areas and charges in Admin before accepting checkout orders. Checkout rejects areas not explicitly configured as active. The customer and coupon migration creates customer and coupon/redemption records, links existing orders to backfilled customer records, and adds immutable coupon/discount snapshots to orders. Back up existing data and validate migrations against an isolated database before applying them to a live store.

Authenticated Admin endpoints added for store operations:

- Shipping: `GET/POST /api/v1/admin/shipping-zones`, `PATCH/DELETE /api/v1/admin/shipping-zones/{id}`
- Orders: `GET /api/v1/admin/orders`, `GET/PATCH /api/v1/admin/orders/{id}`, `PATCH /api/v1/admin/orders/{id}/payment`
- Customers: `GET /api/v1/admin/customers`, `GET/PATCH /api/v1/admin/customers/{id}`
- Coupons: `GET/POST /api/v1/admin/coupons`, `PATCH/DELETE /api/v1/admin/coupons/{id}`, `PATCH /api/v1/admin/coupons/{id}/status`
- Dashboard: `GET /api/v1/admin/dashboard?days=7|30|90`

Admin write requests require the CSRF token from the authenticated session. Store checkout remains Cash on Delivery only; shipping charges and coupon discounts are recalculated by the server, and coupon redemption is committed with order creation. Orders retain their shipping and coupon snapshots if later configuration changes. Admin order cancellation restores stock and releases coupon usage transactionally. COD payment collection can be marked pending or paid from Order Management; cancelled orders remain refunded.

Authenticated Admin routes added for Phase 6:

- `GET/POST /api/v1/admin/products/{productId}/variants`
- `PATCH/DELETE /api/v1/admin/products/{productId}/variants/{variantId}`
- `GET /api/v1/admin/inventory`
- `GET /api/v1/admin/inventory/{product|variant}/{itemId}`
- `GET /api/v1/admin/inventory/movements`
- `POST /api/v1/admin/inventory/adjustments`

Variant stock and low-stock thresholds are changed through Inventory Management; variant attribute edits cannot bypass the movement ledger. New opening stock is recorded when a product or variant is created with a non-zero quantity.

## cPanel deployment

Keep `.env`, `config/`, `src/`, `bin/`, and `database/` outside the web document root. A practical layout is a private backend directory in the account home directory with its `public/` directory configured as the API subdomain's document root. The public URL then remains `/api/v1/...`; `public/.htaccess` rewrites requests to the front controller. If the cPanel account cannot point a subdomain at that directory, place only the public entry files under the API document root and configure their bootstrap include to the private application directory.

Set environment variables in the hosting control panel where supported, or keep the `.env` file outside the document root with restrictive filesystem permissions. Configure `CORS_ALLOWED_ORIGINS` as a comma-separated list of exact origins (scheme, host, and optional port; no paths or wildcards), for example:

```text
CORS_ALLOWED_ORIGINS=https://kidonest.example,https://admin.kidonest.example
```

The API allows credentialed requests only from those configured origins. CORS is not authentication. Use a least-privilege database account and TLS in production.

## Response contract

Success responses use `{"data": ...}`. Errors use `{"error":{"code":"...","message":"..."}}`; internal exception details and credentials are not returned to clients.

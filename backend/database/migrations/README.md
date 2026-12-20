# Migration files

The Admin authentication migration creates the authentication tables. The product catalogue migration creates `products` and `product_images`. The Phase 6 migration adds inventory and variant records. The shipping/order migration creates delivery configuration, cart, order, and status-history tables without inserting sample delivery zones. The customer/coupon migration backfills customers from existing orders and adds coupon redemption tables and order snapshots. Back up existing data and test forward-only migrations against an isolated database before applying them to a live store. The CLI runner also creates the `schema_migrations` tracking table when needed.

Add a migration as `YYYYMMDDHHMMSS_lowercase_description.php`. Each file must return a callable that accepts `PDO` and applies one forward-only change. The runner does not offer a reset or destructive rollback operation.

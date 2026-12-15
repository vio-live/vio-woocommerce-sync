# Tests

Integration tests for the Vio configuration data layer. They boot the real
WordPress (with WooCommerce and this plugin active) and assert against the
database — no separate WP test library is required.

## Run

From an environment where PHPUnit and `wp-load.php` are reachable (the
WordPress / CLI container), in the plugin directory:

```sh
phpunit
```

`tests/bootstrap.php` loads WordPress from `/var/www/html/wp-load.php` by
default; override with `WP_LOAD_PATH=/path/to/wp-load.php`.

In the local docker dev env:

```sh
docker compose -f ~/.wp-env/<project>/docker-compose.yml \
  --project-directory ~/.wp-env/<project> \
  exec -T cli sh -c 'cd /var/www/html/wp-content/plugins/vio-woocommerce-sync && phpunit'
```

The dev env mounts the plugin under its repo folder name (`vio-woocommerce-sync`),
not the wp.org slug.

## Coverage

| Subject | What is asserted |
| --- | --- |
| `Store_Status::stats()` | four int buckets; `synced + sent + not_synced == total`; total matches the published product count |
| `Store_Status::health_payload()` | response shape; `environment` is `production`/`staging`; `connected` is bool |
| `Store_Status::pending_product_ids()` | eligibility (published, unsynced, de-duplicated) and the `limit` cap |
| `Store_Status::save_options()` | persistence; an invalid environment is ignored, never switching the API target |
| `Logger::recent()` | result is capped and ordered newest-first |
| `Product_Mapper::to_dto()` price | variable product = cheapest variation (amount + that variation's compareAt); simple product unchanged |
| `Product_Mapper::diff()` price | an empty amount is never sent; a product at 0 in Vio gets the variation price on the next update |
| `Click_Tracker` (Vio Red) | `vio_click` shape (ADR-0058 regex, no trailing newline); cookie `<id>.<ts>` round trip; newest of the server and JS cookies wins (tie: server); browser-request matrix (front, Store API, admin-ajax with a shop Referer yes; REST API keys, cron, CLI, wp-admin, the Action Scheduler queue, admin-ajax without a Referer no); consent (Consent API, filter, provisional default); the cookie is set from `?vio_click` with HttpOnly, SameSite=Lax, Secure on SSL and 30 days, and both cookies are dropped without consent; filterable name and lifetime; JS settings; classic and block checkout write `_vio_click` / `_vio_click_at`, and they appear in `get_endpoint_data('/wc/v3/orders/ID')` (the webhook payload); the `woocommerce_new_order` safety net only tags browser requests and never replaces; an order created inside `do_action( 'action_scheduler_run_queue', 'Async Request' )` (the async runner: admin-ajax, no Referer, a shopper's cookies) or in an admin-ajax loopback without a Referer gets no `_vio_click`; `vio-app` orders are never tagged; off by default and no hooks unless on and connected; the switch and the diagnostics line; `order_webhook_active()`; the `viosync_save_red` AJAX route (capability and nonce); the version matches in the three places; with a stand-in WP Consent API (separate process) nothing is stored without marketing consent. Cookies are recorded through the `viosync_click_cookie` filter, outbound HTTP is refused and no webhook is queued |
| `Products_Table` auto-sync | a variation saved from the admin (parent → variation → parent) syncs once with the final price; a variation saved alone syncs its parent; several saves in one request sync once; a product trashed in the same request is not updated. Vio calls are intercepted |

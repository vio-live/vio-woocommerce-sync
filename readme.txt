=== Vio Sync for WooCommerce ===
Contributors: violive
Tags: woocommerce, sync, products, inventory, ecommerce
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync your WooCommerce products to the Vio platform — inventory, prices, variants and images — and receive your store's orders back in Vio.

== Description ==

Vio Sync for WooCommerce connects your WooCommerce store with [Vio](https://www.vio.live/) and keeps your catalogue in sync, so you can sell your WooCommerce products through Vio.

* Export products — individually or in bulk — to Vio.
* Sync prices, stock, variants, attributes and images.
* Automatically update a product in Vio whenever you save it in WooCommerce.
* Delete products from Vio straight from the product list.
* Receive your store's orders in Vio (order webhooks).
* Optional **Vio Red** attribution: credit the orders that come from Vio partner links (off by default).
* Production and staging environments.
* Compatible with HPOS (High-Performance Order Storage).

A free **Vio account and API key are required** — this plugin is the connector between your WooCommerce store and the Vio platform.

= External service =

This plugin relies on **Vio**, a third-party commerce platform, to synchronise your catalogue and orders. It is required for the plugin to work. **No data is sent until you connect your store** with your Vio API key.

What is sent to Vio, and when:

* **On connect:** your store URL and the WooCommerce REST credentials created for Vio (so Vio can link products and deliver order webhooks). Your API key is sent with every request to authenticate the store.
* **When you sync a product:** its title, description, prices, currency, stock, SKU, barcode, attributes/options, variants, image URLs and — optionally — weight and dimensions, together with the product's WordPress id.
* **When an order is placed or updated:** WooCommerce sends the order payload to Vio (order webhooks).
* **On disconnect:** the plugin asks Vio to remove the store's connection and, if you choose, to delete the products it had synced.
* **Vio Red (only if you turn it on):** the Vio click identifier and the time of the visit, saved on the order as `_vio_click` and `_vio_click_at`, travel to Vio inside the order webhooks. See **Vio Red** below.

The service is operated by Vio. Please review their terms before connecting:

* Website: https://www.vio.live/
* Terms of Service: https://www.vio.live/terms
* Privacy Policy: https://www.vio.live/privacy

= Vio Red =

Vio Red is Vio's affiliate network: publishers link to your products and Vio credits them the sales those links bring. It is **off by default**; turn it on in **Vio > Configuration > Vio Red**. It only works while the store is connected to Vio.

When it is on:

* **Cookie.** A visitor who arrives through a Vio Red link lands with a `vio_click` parameter in the URL. The store then sets a first-party cookie, `viosync_click`, with the Vio click identifier and the time of the visit (`<click id>.<unix time>`). It lasts 30 days and is HttpOnly, SameSite=Lax and Secure on HTTPS. The response that sets it is marked as not cacheable.
* **Cached pages.** If the landing page comes from a page cache, a small script writes the same value in a second cookie, `viosync_click_js`. At checkout the most recent of the two is used.
* **Order.** At checkout (classic and block checkout, and orders created by payment gateways during the visitor's session) the click identifier and the visit time are saved on the order as `_vio_click` and `_vio_click_at`. They reach Vio in the order webhooks, and Vio decides whether the sale counts.
* **What is not used.** The plugin adds no name, email, address, IP address or browser data to the cookie or to the order. Orders created by Vio itself, by the WooCommerce REST API, by cron, by scheduled actions (for example subscription renewals) or from wp-admin are never tagged.
* **Consent.** If your site uses the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/), the cookie is only set once the visitor consents to marketing cookies, and is removed if that consent is withdrawn. Without the WP Consent API the plugin sets it; make sure your cookie banner and privacy policy cover it. Developers can decide per visitor with the `viosync_red_tracking_allowed` filter.
* **Privacy policy.** The plugin suggests a paragraph for your privacy policy under **Settings > Privacy**.

Filters: `viosync_click_cookie_name` (cookie name), `viosync_click_cookie_days` (lifetime), `viosync_click_cookie` (the cookie right before it is set) and `viosync_red_tracking_allowed` (consent).

== Installation ==

1. Install and activate the plugin (WooCommerce is required).
2. In your WordPress admin, open the **Vio** menu.
3. On the **Connection / Settings** screen, paste your **Vio API key**, choose the **environment** and **currency**, and click **Connect**.
4. Use **Vio Sync** (the bulk action on the product list, or **Sync all** on the Vio screen) to export your products.

The environment can also be forced from `wp-config.php`:

`define( 'VIOSYNC_ENV', 'staging' );`

== Frequently Asked Questions ==

= Do I need a Vio account? =

Yes. The plugin is a connector — you need a Vio account and an API key, which you paste in the Vio settings screen.

= What data is sent to Vio? =

Your product data (title, prices, stock, variants, images, etc.), your store URL and WooCommerce REST credentials at connect time, and your orders via webhooks. See the **External service** section above for the full list.

= Can I test against a staging environment first? =

Yes — pick **Staging** in the environment selector (or set `VIOSYNC_ENV` in `wp-config.php`).

= Does the plugin set cookies? =

Only if you turn on **Vio Red**, and only for visitors who arrive through a Vio Red link: the first-party cookies `viosync_click` and `viosync_click_js`, for 30 days. See the **Vio Red** section above.

= Is it compatible with HPOS? =

Yes, the plugin declares High-Performance Order Storage compatibility.

= What happens when I disconnect? =

The plugin removes the Vio API key, the REST keys and the order webhooks from your store, and asks Vio to remove the connection. You can optionally also delete the synced products from Vio.

== Screenshots ==

1. The Vio configuration screen — connection status, settings and sync overview.
2. The product list with the Vio "Synced" status column and bulk actions (Sync, Unsync, Delete from Vio).
3. Bulk-syncing products to Vio with live progress.

== Changelog ==

= 1.1.0 =
* New: Vio Red attribution, off by default. When it is on, a visit that comes from a Vio Red link is kept in a first-party cookie for 30 days and saved on the order (`_vio_click`, `_vio_click_at`), so Vio can credit the sale to the publisher. Works with the classic and the block checkout, follows the WP Consent API and adds a suggested text to the privacy policy guide.
* New: the diagnostics line shows whether Vio Red is on and whether the order.created webhook is active.

= 1.0.2 =
* Fix: editing a variation from the product screen (Variations panel or the Update button) now syncs its final data to Vio. Before, the change was not sent, or the previous change was sent instead.
* Changed: auto-sync runs once per request, after WooCommerce has finished saving the product and its variations.

= 1.0.1 =
* Fix: variable products now sync the price of their cheapest active variation (with its compare-at price when on sale) instead of an empty parent price that Vio stored as 0.
* Fix: a price update never sends an empty amount.

= 1.0.0 =
* Initial release: modular WooCommerce → Vio connector with product, variant and image sync, order webhooks, production/staging environments and HPOS support.

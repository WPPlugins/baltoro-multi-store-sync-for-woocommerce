=== Baltoro Multi-Store Sync for WooCommerce ===
Contributors: baltorotech
Tags: woocommerce, inventory sync, multi-store, order sync, product sync
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Sync inventory, products and orders across multiple WooCommerce stores, with no limit on stores.

== Description ==

Baltoro Multi-Store Sync for WooCommerce connects separate WooCommerce stores (on the same server or on different hosts) so they share one catalogue and one stock count.

One store is the **Primary** (the hub and source of truth). Every other store is a **Secondary**.

* **Product sync (Primary → Secondaries):** when you create or update a product on the Primary, it is created or updated on every Secondary, matched by SKU. Name, description, prices, attributes, variations, categories, tags and images are copied.
* **Inventory sync (Primary → Secondaries):** whenever stock changes on the Primary, the new quantity is sent to every Secondary.
* **Order sync (Secondary → Primary):** orders placed on a Secondary are copied to the Primary, which reduces stock there. The new stock level then flows back out to every store, so a sale on any store updates stock everywhere.
* **Order status sync (Primary → Secondary):** when you change the status of a copied order on the Primary (for example to Completed), the original order on the Secondary is updated too.
* **Dashboard widget:** connection status, queue health and 7-day sync activity on the WordPress dashboard.
* **Sync logs** show what was sent, what was skipped (for example a product without a SKU) and what failed and why. Log rows are kept for 7 days.
* **Failed-jobs queue:** jobs that still fail after their automatic retries are kept for 90 days, with the payload and the error. Retry a job with one click once the cause is fixed, or delete it.
* **Background processing:** all sync work runs through WooCommerce's Action Scheduler, with automatic retries, so your checkout is never slowed down.
* **Signed requests:** every request between stores is signed with HMAC-SHA256 using a secret unique to each pair of stores, with protection against replayed requests.
* **No limits:** connect as many stores as you like. Nothing in this plugin is locked, time-limited or needs a licence.

= How stock works =

Change stock on the Primary. Sales on any store reach every store automatically. Manual stock changes made directly on a Secondary stay on that Secondary and are overwritten by the next update from the Primary.

= Requirements =

* WooCommerce 8.0 or later on every store.
* Every store must be reachable from the others over HTTPS (the WordPress REST API must be enabled).
* SKUs: products are matched between stores by SKU, so every synced product and variation needs a unique SKU.

= Baltoro MultiSync Pro =

This plugin is complete on its own. For merchants who run their stores as different storefronts, a separate paid add-on, **Baltoro MultiSync Pro**, adds:

* **Different product details per store,** managed from the Primary: title, regular and sale price, description, short description, URL slug, categories, tags, images, SEO title and description, and variation prices.
* **Choose which stores get each product,** for example wholesale-only or region-only items.
* **Global Inventory:** the stock of every SKU on every store in one table, with a mismatches filter and Force Sync.
* **Reports:** SKU audit with a one-click SKU generator, and a report of products missing on each store.
* **Two-way stock sync:** stock edits made on a Secondary reach the Primary and every other store, plus a scheduled check that corrects drift.
* **Bulk retry** of failed jobs, **sync history for up to a year** with the full data of each sync, and a **priority sync queue**.

Pro is licensed per store. See [Baltoro MultiSync Pro](https://checkout.freemius.com/plugin/25958/plan/42879/) or **Baltoro MultiSync → Upgrade to Pro** in your dashboard. Pro is installed next to this plugin; it does not replace it.

== External services ==

This plugin does not contact any service operated by the plugin author or by third parties.

It only communicates with the other WooCommerce stores that **you** connect to it, using their WordPress REST API:

* **What is sent:** product data (name, SKU, description, prices, attributes, categories, tags, image URLs), stock quantities, and order data (line items, totals, billing and shipping address, payment method name, order status) for orders placed on a Secondary store.
* **When:** whenever a product, stock level or order changes, and when you use the "Test connection" buttons or pairing.
* **Where:** only to the store URLs you added on the Connections screen. Product images are downloaded by a Secondary store from the Primary store's own media URLs.

Because order data includes customer names and addresses, make sure your privacy policy covers sharing order data between your own stores. The plugin adds suggested text to **Settings → Privacy → Policy Guide**.

== Installation ==

1. Install and activate Baltoro MultiSync and WooCommerce on every store.
2. On the store that will be the hub, go to **Baltoro MultiSync → Settings** and choose **Primary**.
3. On the Primary, open **Baltoro MultiSync → Connections** and click **Create connection key**. Copy the connection key (valid for 15 minutes, single use).
4. On each other store, go to **Baltoro MultiSync → Settings**, choose **Secondary**, paste the connection key and click **Connect**.
5. Use **Test connection** to confirm both directions work. Products and stock sync from now on.

== Frequently Asked Questions ==

= Do the stores need to be on the same server? =

No. Stores can be on different hosts and in different countries, as long as each one can reach the others over HTTPS.

= Is there a limit on how many stores I can connect? =

No. The free plugin supports any number of Secondary stores.

= Does it work with WordPress Multisite? =

It is designed for separate WooCommerce installations. Each site in a Multisite network can be configured as its own store, but there is no network-wide setup screen.

= What happens if a store is offline? =

The sync job is retried automatically with increasing delays. After three failed retries it is moved to the failed-jobs queue (Baltoro MultiSync → Dead Letter Queue), where you can see the error and retry the job once the store is back.

= Why was my product not synced? =

Products are matched between stores by SKU, so a product without a SKU is not sent. Since 1.1.0 the plugin says so: a notice appears after you save the product, the product edit screen shows a warning, and Sync Logs lists the product as skipped.

= What happened to Global Inventory and Reports? =

In version 1.1.0 per-store product titles and prices, the Global Inventory screen, the Reports (SKU audit and mismatch report), bulk retry of failed jobs and sync log history beyond 7 days moved to the separate Baltoro MultiSync Pro add-on. They were removed from this plugin, not locked: everything that remains here works fully with no limits. Product, stock, order and order-status sync (every store gets the same product details), the dashboard widget, sync logs and the failed-jobs queue (now with a Retry button) all stay free.

= Will it slow down checkout? =

No. Sync requests are sent in the background by Action Scheduler, not during checkout.

= Does it work with High-Performance Order Storage (HPOS)? =

Yes.

== Screenshots ==

1. Network Dashboard: connected stores, queue health, failed jobs and recent sync activity.
2. Connections: the Secondary stores paired with this Primary, and the one-time connection key.
3. Settings on a Secondary store, connected to its Primary.
4. Sync Logs: every sync event with its target store, status and details.

== Upgrade Notice ==

= 1.1.2 =
A cleaner, easier-to-read design for every Baltoro MultiSync screen.

= 1.1.1 =
Fixes product sync jobs that kept retrying after a WooCommerce CSV import.

= 1.1.0 =
Per-store titles and prices, Global Inventory, Reports, bulk retry and log history beyond 7 days moved to the Pro add-on. Saved per-store titles and prices are kept and used again once Pro is installed. Product, stock and order sync are unchanged and stay free.

== Changelog ==

= 1.1.2 =
* Changed: new design for every Baltoro MultiSync screen, with darker, easier-to-read text, clearer status labels and empty states.
* Changed: the Dead Letter Queue is now called Failed Jobs.
* Changed: the Upgrade to Pro page and the Pro section on the Settings page describe the current Pro add-on.

= 1.1.1 =
* Fixed: during a WooCommerce CSV import, a row can be saved as a simple product for a moment and then turned into a variation, grouped or external product. Sync jobs queued in that moment failed and kept retrying. They are now skipped when the product is no longer a simple or variable product with a SKU.

= 1.1.0 =
* Changed: per-store product titles and prices (the Multi-Site Overrides box), the Global Inventory screen, the Reports (SKU audit and mismatch report), bulk retry of failed jobs and sync log history beyond 7 days have moved to the separate Baltoro MultiSync Pro add-on and are no longer part of this plugin. Sync logs are now kept for 7 days (was 30); older entries are removed by the next daily clean-up.
* New: Retry button on each failed job in the Dead Letter Queue.
* New: product tags are synced to Secondary stores.
* New: a product without a SKU is no longer skipped silently. You get a notice after saving it, a warning on the product edit screen, and a "Skipped" entry in Sync Logs.
* New: an "Upgrade to Pro" page and link describing the Pro add-on, and one dismissible notice a week after activation. Nothing is locked and nothing is sent anywhere.
* Developers: new hooks baltmu_dispatch_sites, baltmu_product_received, baltmu_dlq_bulk_actions, baltmu_dlq_bulk_action and baltmu_dlq_retryable_hooks.

= 1.0.1 =
* Fix: Global Inventory counted products instead of listed rows, so "N items" and paging were wrong when products had no SKU or had variations. The count and pages now match the rows shown, also with "Mismatches Only".
* Fix: SKU Audit showed at most 500 when more products were missing a SKU. It now shows the real total.
* Fix: a stock change on a variation without its own SKU was sent with the parent product's SKU, which could set stock on the parent product in secondary stores. Stock changes on products without a SKU are no longer sent (they could only fail and retry).

= 1.0.0 =
* Initial release.

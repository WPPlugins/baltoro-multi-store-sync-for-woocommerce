=== Baltoro Multi-Store Sync for WooCommerce ===
Contributors: baltorotech
Tags: woocommerce, inventory sync, multi-store, order sync, product sync
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Sync inventory, products and orders across multiple WooCommerce stores, with no limit on stores.

== Description ==

Baltoro Multi-Store Sync for WooCommerce connects separate WooCommerce stores (on the same server or on different hosts) so they share one catalogue and one stock count.

One store is the **Primary** (the hub and source of truth). Every other store is a **Secondary**.

* **Product sync (Primary → Secondaries):** when you create or update a product on the Primary, it is created or updated on every Secondary, matched by SKU. Name, description, prices, attributes, variations, categories and images are copied.
* **Inventory sync (Primary → Secondaries):** whenever stock changes on the Primary, the new quantity is sent to every Secondary.
* **Order sync (Secondary → Primary):** orders placed on a Secondary are copied to the Primary, which reduces stock there. The new stock level then flows back out to every store, so a sale on any store updates stock everywhere.
* **Order status sync (Primary → Secondary):** when you change the status of a copied order on the Primary (for example to Completed), the original order on the Secondary is updated too.
* **Per-store product overrides:** on the Primary's product edit screen you can set a different title or regular price for each Secondary store. Everything else still syncs from the Primary.
* **Reports:** a SKU audit that lists products and variations without a SKU (with a one-click generator that assigns BALTMU-{ID} SKUs), and a mismatch report that compares the Primary's SKUs with a Secondary's SKUs.
* **Global Inventory screen:** one table with each product's stock on the Primary and on every Secondary, with a "Mismatches only" filter and a "Force Sync" button per product.
* **Dashboard widget:** connection status, queue health and 7-day sync activity on the WordPress dashboard.
* **Sync logs** show what was sent and what failed and why. Old log rows are removed automatically after 30 days.
* **Dead-letter queue:** jobs that still fail after their retries are kept in a failed-jobs queue (for 90 days), where you can see the payload and the error and delete entries once dealt with.
* **Background processing:** all sync work runs through WooCommerce's Action Scheduler, with automatic retries, so your checkout is never slowed down.
* **Signed requests:** every request between stores is signed with HMAC-SHA256 using a secret unique to each pair of stores, with protection against replayed requests.

= How stock works =

Change stock on the Primary. Sales on any store reach every store automatically. Manual stock changes made directly on a Secondary stay on that Secondary and are overwritten by the next update from the Primary.

= Requirements =

* WooCommerce 8.0 or later on every store.
* Every store must be reachable from the others over HTTPS (the WordPress REST API must be enabled).
* SKUs: products are matched between stores by SKU, so every synced product and variation needs a unique SKU.

= Pro add-on =

Baltoro MultiSync is free and fully functional on its own, with no limit on the number of connected stores. A separate, paid add-on, Baltoro MultiSync Pro, adds: two-way inventory reconciliation (stock changes made on a Secondary are pushed to the Primary), priority sync queueing, and detailed payload logs.

Everything listed above, including per-store product overrides, Reports, the Global Inventory screen, the dashboard widget, sync logs and the dead-letter queue, is part of this free plugin.

== External services ==

This plugin does not contact any service operated by the plugin author or by third parties.

It only communicates with the other WooCommerce stores that **you** connect to it, using their WordPress REST API:

* **What is sent:** product data (name, SKU, description, prices, attributes, categories, image URLs), stock quantities, and order data (line items, totals, billing and shipping address, payment method name, order status) for orders placed on a Secondary store.
* **When:** whenever a product, stock level or order changes, and when you use the "Test connection" buttons, pairing, the Reports mismatch report or the Global Inventory screen (which reads stock levels from each Secondary and caches them for 5 minutes).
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

The sync job is retried automatically with increasing delays. After three failed retries it is moved to the dead-letter (failed-jobs) queue, where you can see the error.

= Will it slow down checkout? =

No. Sync requests are sent in the background by Action Scheduler, not during checkout.

= Does it work with High-Performance Order Storage (HPOS)? =

Yes.

== Screenshots ==

1. Global Inventory: stock on the Primary and every Secondary in one table, with mismatches flagged and a Force Sync button per product.
2. Network Dashboard: connected stores, queue health, failed jobs and recent sync activity.
3. Connections: the Secondary stores paired with this Primary, and the one-time connection key.
4. Settings on a Secondary store, connected to its Primary.
5. Reports: SKU audit with a one-click SKU generator, plus a Primary/Secondary mismatch report.
6. Sync Logs: every sync event with its target store, status and details.

== Changelog ==

= 1.0.1 =
* Fix: Global Inventory counted products instead of listed rows, so "N items" and paging were wrong when products had no SKU or had variations. The count and pages now match the rows shown, also with "Mismatches Only".
* Fix: SKU Audit showed at most 500 when more products were missing a SKU. It now shows the real total.
* Fix: a stock change on a variation without its own SKU was sent with the parent product's SKU, which could set stock on the parent product in secondary stores. Stock changes on products without a SKU are no longer sent (they could only fail and retry).

= 1.0.0 =
* Initial release.

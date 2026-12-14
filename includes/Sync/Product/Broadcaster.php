<?php

namespace Baltmu\Sync\Product;

if (!defined('ABSPATH')) {
    exit;
}

use Baltmu\Jobs\ProductBroadcastJob;

/**
 * Runs on the Primary node. Listens for product saves and dispatches one
 * ProductBroadcastJob per active secondary site.
 */
class Broadcaster
{
    /**
     * Product IDs already dispatched during this request (de-duplication).
     *
     * @var array<int,bool>
     */
    private static $dispatched = array();

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Primary node
        if ('primary' !== get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        add_action('woocommerce_new_product', array($this, 'on_product_saved'), 20, 1);
        add_action('woocommerce_update_product', array($this, 'on_product_saved'), 20, 1);

        // Variation saves broadcast the parent product (variations travel inside it).
        add_action('woocommerce_new_product_variation', array($this, 'on_variation_saved'), 20, 1);
        add_action('woocommerce_update_product_variation', array($this, 'on_variation_saved'), 20, 1);

        // Tell the admin when a product could not be sent because it has no SKU.
        add_action('admin_notices', array($this, 'missing_sku_notice'));

        // Register the job hook so Action Scheduler can run it.
        $job = new ProductBroadcastJob();
        $job->init();
    }

    /**
     * Triggered when a product is created or updated.
     *
     * @param int $product_id
     */
    public function on_product_saved($product_id)
    {
        $this->maybe_dispatch(absint($product_id));
    }

    /**
     * Triggered when a variation is created or updated: dispatch for its parent.
     *
     * @param int $variation_id
     */
    public function on_variation_saved($variation_id)
    {
        $parent_id = wp_get_post_parent_id(absint($variation_id));
        if ($parent_id) {
            $this->maybe_dispatch(absint($parent_id));
        }
    }

    /**
     * Public helper to manually queue a product broadcast (bypasses per-request de-duplication).
     *
     * @param int $product_id
     * @return int Number of jobs dispatched.
     */
    public function broadcast_product($product_id)
    {
        unset(self::$dispatched[absint($product_id)]);
        return $this->maybe_dispatch(absint($product_id));
    }

    /**
     * Dispatch one job per secondary for a product, once per request.
     *
     * @param int $product_id
     * @return int Number of jobs dispatched.
     */
    private function maybe_dispatch($product_id)
    {
        if (!$product_id || isset(self::$dispatched[$product_id])) {
            return 0;
        }

        // Loop prevention (set by receivers / imports).
        if (apply_filters('baltmu_skip_product_broadcast', false, $product_id)) {
            return 0;
        }

        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($product_id) || wp_is_post_autosave($product_id)) {
            return 0;
        }

        $product = wc_get_product($product_id);
        if (!$product || $product->is_type('variation')) {
            return 0;
        }

        // Auto-drafts and trashed products are not synced.
        if (in_array($product->get_status(), array('auto-draft', 'trash'), true)) {
            return 0;
        }

        // Secondary receivers only accept simple and variable products.
        if (!$product->is_type(array('simple', 'variable'))) {
            return 0;
        }

        // SKU is the matching key on the secondaries. Say so instead of skipping silently.
        if ('' === (string) $product->get_sku()) {
            self::$dispatched[$product_id] = true;
            $this->report_missing_sku($product);
            return 0;
        }

        self::$dispatched[$product_id] = true;

        $job = new ProductBroadcastJob();
        return $job->dispatch_to_secondaries(array('product_id' => $product_id));
    }

    /**
     * Records that a product was not sent because it has no SKU: a Sync Logs entry, and a
     * notice for the admin who saved it.
     *
     * @param \WC_Product $product Product.
     */
    private function report_missing_sku($product)
    {
        $message = sprintf(
            /* translators: 1: product name, 2: product ID */
            __('"%1$s" (ID %2$d) was not sent to other stores because it has no SKU. Products are matched between stores by SKU.', 'baltoro-multi-store-sync-for-woocommerce'),
            $product->get_name(),
            $product->get_id()
        );

        \Baltmu\Jobs\SyncJob::log_sync_event(0, 'product_broadcast', 'skipped', $message);

        $user_id = get_current_user_id();
        if ($user_id) {
            set_transient('baltmu_missing_sku_' . $user_id, (int) $product->get_id(), 10 * MINUTE_IN_SECONDS);
        }
    }

    /**
     * Shows the "no SKU" notice on the next admin screen after the save.
     */
    public function missing_sku_notice()
    {
        $user_id = get_current_user_id();
        if (!$user_id || !current_user_can('edit_products')) {
            return;
        }

        $key        = 'baltmu_missing_sku_' . $user_id;
        $product_id = (int) get_transient($key);
        if (!$product_id) {
            return;
        }
        delete_transient($key);

        $product = wc_get_product($product_id);
        if (!$product || '' !== (string) $product->get_sku()) {
            return;
        }

        echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__('Baltoro MultiSync:', 'baltoro-multi-store-sync-for-woocommerce') . '</strong> '
            . esc_html(sprintf(
                /* translators: %s: product name */
                __('"%s" was not sent to your other stores because it has no SKU. Add a SKU in Product data > Inventory and update the product.', 'baltoro-multi-store-sync-for-woocommerce'),
                $product->get_name()
            ))
            . '</p></div>';
    }
}

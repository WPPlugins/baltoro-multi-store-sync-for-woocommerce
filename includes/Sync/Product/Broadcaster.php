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

        // SKU is the matching key on the secondaries.
        if ('' === (string) $product->get_sku()) {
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

        self::$dispatched[$product_id] = true;

        $job = new ProductBroadcastJob();
        return $job->dispatch_to_secondaries(array('product_id' => $product_id));
    }
}

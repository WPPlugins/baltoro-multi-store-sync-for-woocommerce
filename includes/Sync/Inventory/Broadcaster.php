<?php

namespace Baltmu\Sync\Inventory;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use Baltmu\Jobs\InventoryBroadcastJob;

/**
 * Listens for stock changes on the Primary node and dispatches
 * the background broadcast job.
 */
class Broadcaster
{

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Primary node
        if ('primary' !== get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        // Hook into standard WooCommerce stock updates
        add_action('woocommerce_product_set_stock', array($this, 'on_stock_updated'), 10, 1);
        add_action('woocommerce_variation_set_stock', array($this, 'on_stock_updated'), 10, 1);

        // Initialize the job so Action Scheduler knows about its hook
        $job = new InventoryBroadcastJob();
        $job->init();
    }

    /**
     * Triggered when a product or variation's stock quantity is updated.
     *
     * @param \WC_Product $product
     */
    public function on_stock_updated($product)
    {
        // Skip if loop prevention is active
        if (apply_filters('baltmu_skip_inventory_broadcast', false)) {
            return;
        }

        // Skip if this product isn't strictly managing stock
        if (!$product->get_manage_stock()) {
            return;
        }

        // SKU is the matching key on the secondaries: without one the job can only fail and retry.
        // 'edit' context: a variation without its own SKU must not borrow its parent's SKU, or the
        // secondary would write the variation's stock onto the parent product.
        $sku = (string) $product->get_sku('edit');
        if ('' === $sku) {
            return;
        }

        $job = new InventoryBroadcastJob();
        
        /**
         * Filters the Action Scheduler priority of an inventory sync job (lower runs sooner).
         *
         * @param int         $priority Default 10.
         * @param \WC_Product $product  The product whose stock changed.
         */
        $priority = (int) apply_filters('baltmu_inventory_job_priority', 10, $product);

        // One job per active secondary, so retries/DLQ are per target site.
        $job->dispatch_to_secondaries(
            array(
                'product_id' => $product->get_id(),
                'sku' => $sku,
                'quantity' => $product->get_stock_quantity(),
            ),
            'baltmu_sync',
            $priority
        );
    }

    /**
     * Public helper to manually trigger a broadcast for a specific product ID.
     * Used by the Global Inventory Audit screen.
     * 
     * @param int $product_id
     */
    public function broadcast_product_inventory($product_id)
    {
        $product = wc_get_product($product_id);
        if ($product) {
            $this->on_stock_updated($product);
        }
    }
}

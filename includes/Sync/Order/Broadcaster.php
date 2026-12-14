<?php

namespace Baltmu\Sync\Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use Baltmu\Jobs\OrderBroadcastJob;

/**
 * Listens for new or updated orders on the Secondary node and
 * dispatches them up to the Primary hub.
 */
class Broadcaster
{

    /**
     * Order IDs already dispatched during this request (checkout and the
     * status changes it triggers would otherwise queue duplicate jobs).
     *
     * @var array<int,bool>
     */
    private static $dispatched = array();

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Secondary node
        if ('secondary' !== get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        // Hook into order creation/status updates
        add_action('woocommerce_checkout_order_processed', array($this, 'on_order_processed'), 10, 3);
        add_action('woocommerce_order_status_changed', array($this, 'on_order_status_changed'), 10, 4);
        // Block (Store API) checkout.
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'on_store_api_order_processed'), 10, 1);

        // Register the job hook signature
        $job = new OrderBroadcastJob();
        $job->init();
    }

    /**
     * Dispatch when order is processed in checkout.
     */
    public function on_order_processed($order_id, $posted_data, $order)
    {
        $this->dispatch_job($order_id);
    }

    /**
     * Dispatch when an order is placed through the block (Store API) checkout.
     *
     * @param \WC_Order $order
     */
    public function on_store_api_order_processed($order)
    {
        if (is_a($order, 'WC_Order')) {
            $this->dispatch_job($order->get_id());
        }
    }

    /**
     * Dispatch when order status changes (e.g. progressing to Processing/Completed).
     */
    public function on_order_status_changed($order_id, $old_status, $new_status, $order)
    {
        $this->dispatch_job($order_id);
    }

    private function dispatch_job($order_id)
    {
        $order_id = absint($order_id);
        if (!$order_id || isset(self::$dispatched[$order_id])) {
            return;
        }

        // Loop prevention: status changes pushed down from the Primary hub.
        if (apply_filters('baltmu_skip_order_broadcast', false, $order_id)) {
            return;
        }

        self::$dispatched[$order_id] = true;

        $job = new OrderBroadcastJob();

        /**
         * Filters the Action Scheduler priority of an order sync job (lower runs sooner).
         *
         * @param int $priority Default 10.
         * @param int $order_id The order being synced.
         */
        $priority = (int) apply_filters('baltmu_order_job_priority', 10, $order_id);

        $job->dispatch(
            array('order_id' => $order_id),
            'baltmu_sync',
            $priority
        );
    }
}

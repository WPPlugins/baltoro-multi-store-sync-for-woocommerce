<?php

namespace Baltmu\Sync\Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use Baltmu\Jobs\OrderStatusBroadcastJob;

/**
 * Listens for order status updates on the Primary hub and
 * dispatches them down to the origin Secondary node.
 */
class StatusBroadcaster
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

        add_action('woocommerce_order_status_changed', array($this, 'on_order_status_changed'), 10, 4);

        // Register the job hook signature
        $job = new OrderStatusBroadcastJob();
        $job->init();
    }

    /**
     * Dispatch when an order's status changes on the Hub.
     */
    public function on_order_status_changed($order_id, $old_status, $new_status, $order)
    {
        // Loop prevention: set while importing / updating orders received from a secondary.
        if (apply_filters('baltmu_skip_order_status_broadcast', false, $order_id)) {
            return;
        }

        if (!is_a($order, 'WC_Order')) {
            $order = wc_get_order($order_id);
            if (!$order) {
                return;
            }
        }

        $origin_site = $order->get_meta('_baltmu_origin_site');
        $origin_order_id = $order->get_meta('_baltmu_origin_order_id');

        // If this order didn't originate from a secondary site, we do nothing.
        if (empty($origin_site) || empty($origin_order_id)) {
            return;
        }

        $this->dispatch_job($order_id, $new_status, $origin_site, $origin_order_id);
    }

    private function dispatch_job($order_id, $new_status, $origin_site, $origin_order_id)
    {
        $job = new OrderStatusBroadcastJob();

        /**
         * Filters the Action Scheduler priority of an order-status sync job (lower runs sooner).
         *
         * @param int    $priority   Default 10.
         * @param int    $order_id   The Hub order whose status changed.
         * @param string $new_status The new order status.
         */
        $priority = (int) apply_filters('baltmu_order_status_job_priority', 10, $order_id, $new_status);

        $job->dispatch(
            array(
                'order_id' => $order_id,
                'new_status' => $new_status,
                'origin_site' => $origin_site,
                'origin_order_id' => $origin_order_id
            ),
            'baltmu_sync',
            $priority
        );
    }
}

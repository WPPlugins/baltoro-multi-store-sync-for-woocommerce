<?php

namespace Baltmu\Sync\Order;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Runs on the Secondary node. Applies order status changes pushed down
 * from the Primary hub to the order that originated on this store.
 */
class StatusReceiver
{
    /**
     * Normalize and validate an order status against wc_get_order_statuses().
     *
     * Accepts the status with or without the "wc-" prefix.
     *
     * @param mixed $status
     * @return string Status without the "wc-" prefix, or empty string if invalid.
     */
    public static function sanitize_order_status($status)
    {
        if (!is_scalar($status)) {
            return '';
        }

        $status = sanitize_key((string) $status);
        if ('' === $status) {
            return '';
        }
        if (0 === strpos($status, 'wc-')) {
            $status = substr($status, 3);
        }

        $valid = array_keys(wc_get_order_statuses()); // e.g. 'wc-processing'
        return in_array('wc-' . $status, $valid, true) ? $status : '';
    }

    /**
     * Callback for the POST /baltmu/v1/sync/order_status endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function endpoint_sync_order_status(\WP_REST_Request $request)
    {
        if ('secondary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return new \WP_Error('baltmu_wrong_node_type', __('Order status updates are only accepted by secondary stores.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        $payload = $request->get_json_params();
        if (!is_array($payload)) {
            $payload = array();
        }

        $order_id   = isset($payload['origin_order_id']) ? absint($payload['origin_order_id']) : 0;
        $new_status = self::sanitize_order_status(isset($payload['new_status']) ? $payload['new_status'] : '');

        if (!$order_id) {
            return new \WP_Error('baltmu_invalid_order_status_payload', __('Missing origin_order_id.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }
        if ('' === $new_status) {
            return new \WP_Error('baltmu_invalid_order_status', __('Invalid order status.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        $order = wc_get_order($order_id);
        // Only orders this store actually sent up to the Primary may be updated from there.
        if (!$order || !is_a($order, 'WC_Order') || '1' !== (string) $order->get_meta('_baltmu_sent_to_primary')) {
            return new \WP_Error('baltmu_order_not_found', __('Order not found on this store.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 404));
        }

        if ($order->get_status() === $new_status) {
            return new \WP_REST_Response(array(
                'status'   => 'success',
                'message'  => __('Order already has this status', 'baltoro-multi-store-sync-for-woocommerce'),
                'order_id' => $order_id,
            ), 200);
        }

        // Do not send this change straight back up to the Primary hub.
        add_filter('baltmu_skip_order_broadcast', '__return_true');
        try {
            $order->update_status($new_status, __('Status updated from Primary hub', 'baltoro-multi-store-sync-for-woocommerce'));
        } catch (\Exception $e) {
            return new \WP_Error('baltmu_order_status_failed', esc_html($e->getMessage()), array('status' => 500));
        } finally {
            remove_filter('baltmu_skip_order_broadcast', '__return_true');
        }

        \Baltmu\Jobs\SyncJob::log_sync_event(
            0,
            'order_status_received',
            'success',
            /* translators: 1: Order ID, 2: New order status */
            sprintf(__('Order #%1$d status set to %2$s by Primary hub', 'baltoro-multi-store-sync-for-woocommerce'), $order_id, $new_status),
            0,
            $payload
        );

        return new \WP_REST_Response(array(
            'status'     => 'success',
            'message'    => __('Order status updated', 'baltoro-multi-store-sync-for-woocommerce'),
            'order_id'   => $order_id,
            'new_status' => $new_status,
        ), 200);
    }
}

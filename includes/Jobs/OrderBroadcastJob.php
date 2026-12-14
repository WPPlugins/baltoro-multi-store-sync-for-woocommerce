<?php

namespace Baltmu\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Pushes a newly created local Order up to the Primary hub.
 */
class OrderBroadcastJob extends SyncJob
{

    const HOOK_NAME = 'baltmu_order_broadcast';

    protected function get_hook_name()
    {
        return self::HOOK_NAME;
    }

    /**
     * Process the background job.
     *
     * @param array $args Expected to contain 'order_id'.
     */
    public function process_job($args)
    {
        if (empty($args['order_id'])) {
            return; // Invalid payload
        }

        $primary = $this->get_primary_site();
        if (!$primary) {
            return; // No primary configured, nothing to do
        }

        $order_id = absint($args['order_id']);
        $order = wc_get_order($order_id);

        if (!$order) {
            return;
        }

        // Serialize the order into payload expected by Primary
        $payload = array(
            'origin_site' => get_option('baltmu_site_id'),
            'origin_order_id' => $order_id,
            'status' => $order->get_status(),
            'currency' => $order->get_currency(),
            'total' => $order->get_total(),
            'customer_id' => $order->get_customer_id(),
            'billing' => $order->get_address('billing'),
            'shipping' => $order->get_address('shipping'),
            'payment_method' => $order->get_payment_method(),
            'line_items' => array(),
        );

        foreach ($order->get_items() as $item) {
            if (!is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }
            $product = $item->get_product();
            $payload['line_items'][] = array(
                'sku' => $product ? $product->get_sku() : '',
                'name' => $item->get_name(),
                'product_id' => $item->get_product_id(),
                'variation_id' => $item->get_variation_id(),
                'quantity' => $item->get_quantity(),
                'subtotal' => $item->get_subtotal(),
                'total' => $item->get_total(),
            );
        }

        $response = $this->send_secure_request($primary, '/baltmu/v1/sync/order', $payload);

        if (is_wp_error($response)) {
            $error_msg = $response->get_error_message();
            $this->log_sync_event(0, 'order_broadcast', 'failed', $error_msg, 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Error: Failed to push order {$order_id} to Primary. " . $error_msg);
            }
            throw new \Exception(esc_html("Order sync failed for order {$order_id}"));
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        if (defined('WP_DEBUG') && WP_DEBUG) {
            wc_get_logger()->error("Baltoro OrderBroadcast Response [Code $status_code]: " . sanitize_text_field(mb_substr(wp_strip_all_tags($body), 0, 500)));
        }

        if ($status_code !== 200) {
            $this->log_sync_event(0, 'order_broadcast', 'failed', "HTTP {$status_code}: " . sanitize_text_field(mb_substr(wp_strip_all_tags($body), 0, 200)), 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Error: Primary returned {$status_code} for order {$order_id}");
            }
            throw new \Exception(esc_html("Order sync returned {$status_code}"));
        }

        // Remember that this order was sent up, so the Primary may later update its status
        // (see Sync\Order\StatusReceiver). HPOS-safe: stored through the order object.
        if ('1' !== (string) $order->get_meta('_baltmu_sent_to_primary')) {
            $order->update_meta_data('_baltmu_sent_to_primary', 1);
            $order->save();
        }

        $this->log_sync_event(0, 'order_broadcast', 'success', sprintf(/* translators: %s: order ID */ __('Successfully synced Order %s to Hub', 'baltoro-multi-store-sync-for-woocommerce'), $order_id), 0, $payload);
    }

    /**
     * Retrieves the single designated Primary node for this Secondary.
     */
    protected function get_primary_site()
    {
        $primary = new \stdClass();
        $primary->url = \Baltmu\Utils\Cache::get_option('baltmu_primary_url', '');
        $primary->api_key = \Baltmu\Utils\Cache::get_option('baltmu_primary_site_id', '');
        $primary->api_secret = \Baltmu\Utils\Cache::get_option('baltmu_primary_api_secret', '');

        if (empty($primary->url) || empty($primary->api_key) || empty($primary->api_secret)) {
            return null;
        }

        return $primary;
    }
}

<?php

namespace Baltmu\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Pushes Order Status updates from the Primary Hub back down to the origin Secondary Node.
 */
class OrderStatusBroadcastJob extends SyncJob
{

    const HOOK_NAME = 'baltmu_order_status_broadcast';

    protected function get_hook_name()
    {
        return self::HOOK_NAME;
    }

    /**
     * Process the background job.
     *
     * @param array $args Expected to contain 'order_id', 'new_status', 'origin_site', 'origin_order_id'.
     */
    public function process_job($args)
    {
        if (empty($args['order_id']) || empty($args['new_status']) || empty($args['origin_site']) || empty($args['origin_order_id'])) {
            return; // Invalid payload
        }

        global $wpdb;
        $table = $wpdb->prefix . 'baltmu_sites';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $site = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE api_key = %s AND status = 'active' AND site_type = 'secondary' LIMIT 1", $table, sanitize_text_field($args['origin_site'])));

        if (!$site) {
            return; // Origin site not found or deleted
        }

        $payload = array(
            'origin_order_id' => absint($args['origin_order_id']),
            'new_status' => sanitize_text_field($args['new_status'])
        );

        $response = $this->send_secure_request($site, '/baltmu/v1/sync/order_status', $payload);

        if (is_wp_error($response)) {
            $error_msg = $response->get_error_message();
            $this->log_sync_event($site->id, 'order_status_broadcast', 'failed', $error_msg, 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Error: Failed to push order status update to Site {$site->id}. " . $error_msg);
            }
            throw new \Exception(esc_html("Order status sync failed for site {$site->id}"));
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $body = wp_remote_retrieve_body($response);
            $this->log_sync_event($site->id, 'order_status_broadcast', 'failed', "HTTP {$status_code}: " . sanitize_text_field(mb_substr(wp_strip_all_tags($body), 0, 200)), 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Error: Secondary Site {$site->id} returned {$status_code} during order status sync.");
            }
            throw new \Exception(esc_html("Order status sync returned {$status_code} for site {$site->id}"));
        }

        $this->log_sync_event($site->id, 'order_status_broadcast', 'success', sprintf(/* translators: 1: order ID, 2: order status */ __('Successfully synced Order %1$s status to %2$s', 'baltoro-multi-store-sync-for-woocommerce'), $args['order_id'], $args['new_status']), 0, $payload);
    }
}

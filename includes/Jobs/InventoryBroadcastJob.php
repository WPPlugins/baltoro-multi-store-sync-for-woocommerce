<?php

namespace Baltmu\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Sends an inventory update to ONE secondary site.
 *
 * Broadcasters dispatch one job per active secondary (args include `site_id`),
 * so a failure for one site only retries / dead-letters that site.
 */
class InventoryBroadcastJob extends SyncJob
{

    const HOOK_NAME = 'baltmu_inventory_broadcast';

    protected function get_hook_name()
    {
        return self::HOOK_NAME;
    }

    /**
     * Process the background job.
     *
     * @param array $args Expected to contain 'site_id', 'product_id', 'sku', and 'quantity'.
     * @throws \Exception When the target site fails, to trigger a retry for that site only.
     */
    public function process_job($args)
    {
        if (empty($args['product_id']) || !isset($args['quantity'])) {
            return; // Invalid job payload
        }

        // Jobs queued before per-site dispatch existed have no site_id: fan them out.
        if (empty($args['site_id'])) {
            $this->dispatch_to_secondaries($args);
            return;
        }

        $site = $this->get_site_by_id($args['site_id']);
        if (!$site) {
            return; // Site removed or deactivated since the job was queued.
        }

        if (!$this->is_site_targeted($site, $args)) {
            return; // This product is no longer sent to this store.
        }

        $payload = array(
            'product_id' => absint($args['product_id']),
            'sku' => isset($args['sku']) ? sanitize_text_field($args['sku']) : '',
            'quantity' => (float) $args['quantity'],
        );

        $response = $this->send_secure_request($site, '/baltmu/v1/sync/inventory', $payload);

        if (is_wp_error($response)) {
            $error_msg = $response->get_error_message();
            $this->log_sync_event($site->id, 'inventory_broadcast', 'failed', $error_msg, 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Build Warning: Failed to broadcast inventory to Site ID {$site->id}. Error: " . $error_msg);
            }
            throw new \Exception(esc_html("Inventory sync failed for site {$site->id}"));
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);

        // The SKU simply does not exist on this secondary: retrying will not help.
        if (404 === $status_code) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($body) && isset($body['code']) && 'baltmu_product_not_found' === $body['code']) {
                $this->log_sync_event($site->id, 'inventory_broadcast', 'failed', sprintf(/* translators: 1: SKU, 2: site ID */ __('SKU %1$s not found on site %2$s', 'baltoro-multi-store-sync-for-woocommerce'), $payload['sku'], $site->id), 0, $payload);
                return;
            }
        }

        if ($status_code !== 200) {
            $this->log_sync_event($site->id, 'inventory_broadcast', 'failed', "HTTP {$status_code}", 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Build Warning: Secondary Site ID {$site->id} returned {$status_code}");
            }
            throw new \Exception(esc_html("Inventory sync returned {$status_code} for site {$site->id}"));
        }

        $this->log_sync_event($site->id, 'inventory_broadcast', 'success', sprintf(/* translators: %s: product ID */ __('Successfully synced Inventory for Product %s', 'baltoro-multi-store-sync-for-woocommerce'), $payload['product_id']), 0, $payload);
    }
}

<?php

namespace Baltmu\Reports;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use Baltmu\Jobs\SyncJob;

/**
 * Handles the SKU Mismatch report on the Primary node.
 * Inherits from SyncJob briefly to access the `send_secure_request` method,
 * since we need to authenticate outward to the Secondary API.
 */
class MismatchReport extends SyncJob
{

    // We are not actually using Action Scheduler for the report generation itself
    // because admins expect it instantly in the UI. So this hook name is purely a placeholder.
    protected function get_hook_name()
    {
        return 'baltmu_temp_mismatch';
    }

    public function process_job($args)
    {
        // Not utilized.
    }

    /**
     * Retrieve all Primary SKUs natively from the database.
     *
     * @return array
     */
    public function get_primary_skus()
    {
        $cache_key = 'baltmu_primary_skus_list';
        $skus = get_transient($cache_key);
        
        if (false !== $skus) {
            return $skus;
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $skus = $wpdb->get_col($wpdb->prepare("
			SELECT pm.meta_value as sku 
			FROM %i p
			INNER JOIN %i pm ON (p.ID = pm.post_id)
			WHERE p.post_type IN ('product', 'product_variation')
			AND p.post_status IN ('publish', 'private')
			AND pm.meta_key = '_sku'
			AND pm.meta_value != ''
		", $wpdb->posts, $wpdb->postmeta));

        set_transient($cache_key, $skus, 10 * MINUTE_IN_SECONDS);
        return $skus;
    }

    /**
     * Run the mismatch report against a specific Site ID.
     *
     * @param int $site_id
     * @return array|\WP_Error
     */
    public function run_report($site_id)
    {
        $site = wp_cache_get('baltmu_site_' . $site_id, \Baltmu\Security\Authenticator::CACHE_GROUP);
        
        if (!$site) {
             global $wpdb;
             $table = $wpdb->prefix . 'baltmu_sites';
             // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
             $site = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d AND status = 'active'", $table, $site_id));
             if ($site) {
                 wp_cache_set('baltmu_site_' . $site_id, $site, \Baltmu\Security\Authenticator::CACHE_GROUP, 600);
             }
        }

        if (!$site) {
            return new \WP_Error('baltmu_mismatch_error', __('Invalid or inactive Site ID selected.', 'baltoro-multi-store-sync-for-woocommerce'));
        }

        // 1. Fetch Primary list
        $primary_skus = $this->get_primary_skus();

        // 2. Fetch Secondary list
        // Using a GET request here without payload since the API just reads state
        $response = $this->send_secure_request($site, '/baltmu/v1/sync/skus', array());

        if (is_wp_error($response)) {
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        if (200 !== $status) {
            /* translators: %d: HTTP status code */
            return new \WP_Error('baltmu_mismatch_error', sprintf(__('Secondary node returned error code: %d', 'baltoro-multi-store-sync-for-woocommerce'), $status));
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data) || !isset($data['skus']) || !is_array($data['skus'])) {
            return new \WP_Error('baltmu_mismatch_error', __('Secondary node returned malformed data.', 'baltoro-multi-store-sync-for-woocommerce'));
        }

        // Remote data: keep only scalar SKUs, sanitized.
        $secondary_skus = array();
        foreach ($data['skus'] as $sku) {
            if (!is_scalar($sku)) {
                continue;
            }
            $sku = sanitize_text_field((string) $sku);
            if ('' !== $sku) {
                $secondary_skus[] = $sku;
            }
        }
        $secondary_skus = array_values(array_unique($secondary_skus));
        $primary_skus   = array_map('strval', (array) $primary_skus);

        // 3. Compare Lists
        $matched = array_intersect($primary_skus, $secondary_skus);
        $primary_only = array_diff($primary_skus, $secondary_skus);
        $secondary_only = array_diff($secondary_skus, $primary_skus);

        return array(
            'site' => $site,
            'primary_total' => count($primary_skus),
            'remote_total' => count($secondary_skus),
            'matched' => array_values($matched),
            'primary_only' => array_values($primary_only),
            'secondary_only' => array_values($secondary_only)
        );
    }
}

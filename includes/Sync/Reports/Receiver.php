<?php

namespace Baltmu\Sync\Reports;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Exposes lightweight API endpoints on the Secondary nodes strictly
 * for data-integrity reports on the Primary node.
 */
class Receiver
{

    /**
     * Register hooks.
     */
    public function init()
    {
        // No hooks to register directly, endpoint is handled by Router
    }

    /**
     * Callback for GET /baltmu/v1/sync/skus
     * 
     * Returns a slim JSON array of all SKUs residing in this Secondary's database.
     * 
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function endpoint_get_skus(\WP_REST_Request $request)
    {
        // Only run on Secondary node
        if ('secondary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return new \WP_Error('baltmu_invalid_node', __('This endpoint is only valid on Secondary nodes.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $results = $wpdb->get_col($wpdb->prepare(
            "SELECT pm.meta_value as sku FROM %i p INNER JOIN %i pm ON (p.ID = pm.post_id) WHERE p.post_type IN ('product', 'product_variation') AND p.post_status IN ('publish', 'private') AND pm.meta_key = '_sku' AND pm.meta_value != ''",
            $wpdb->posts,
            $wpdb->postmeta
        ));

        return new \WP_REST_Response(array(
            'status' => 'success',
            'count' => count($results),
            'skus' => $results,
        ), 200);
    }
}

<?php

namespace Baltmu\Sync\Inventory;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Runs on the Secondary node. Consumes incoming REST API calls
 * to update the local inventory quantity.
 */
class Receiver
{

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Secondary node
        if ('secondary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }
    }

    /**
     * Callback for the POST /baltmu/v1/sync/inventory endpoint.
     * 
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function endpoint_sync_inventory(\WP_REST_Request $request)
    {
        $payload = $request->get_json_params();

        if (empty($payload['sku']) || !isset($payload['quantity'])) {
            return new \WP_Error('baltmu_invalid_payload', __('Missing SKU or quantity', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        $sku = sanitize_text_field($payload['sku']);
        $quantity = (float) $payload['quantity'];

        $product_id = wc_get_product_id_by_sku($sku);

        if (!$product_id) {
            return new \WP_Error('baltmu_product_not_found', __('Product with the given SKU does not exist on this node', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 404));
        }

        $product = wc_get_product($product_id);

        if (!$product) {
            return new \WP_Error('baltmu_product_load_failed', __('Failed to load product object', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 500));
        }

        // Force update the stock meta bypassing the standard hooks that might trigger recursive loops
        update_post_meta($product_id, '_manage_stock', 'yes');
        wc_update_product_stock($product, $quantity, 'set');

        return new \WP_REST_Response(
            array(
                'status' => 'success',
                'message' => __('Inventory updated successfully', 'baltoro-multi-store-sync-for-woocommerce'),
                'data' => array(
                    'sku' => $sku,
                    'quantity' => $quantity,
                ),
            ),
        );
    }

    /**
     * Default / maximum page sizes for the bulk-status endpoint.
     */
    const BULK_DEFAULT_PER_PAGE = 200;
    const BULK_MAX_PER_PAGE = 500;

    /**
     * Callback for the GET /baltmu/v1/sync/inventory/bulk-status endpoint.
     *
     * Query params: `page` (1-based, default 1) and `per_page` (default 200, max 500).
     * The request is signed over an empty body (query params are not signed).
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function endpoint_get_bulk_inventory(\WP_REST_Request $request)
    {
        $page = absint($request->get_param('page'));
        if ($page < 1) {
            $page = 1;
        }

        $per_page = absint($request->get_param('per_page'));
        if ($per_page < 1) {
            $per_page = self::BULK_DEFAULT_PER_PAGE;
        }
        $per_page = min($per_page, self::BULK_MAX_PER_PAGE);

        $results = wc_get_products(array(
            'limit'    => $per_page,
            'page'     => $page,
            'paginate' => true,
            'status'   => 'publish',
            'type'     => array('simple', 'variation'),
            'orderby'  => 'ID',
            'order'    => 'ASC',
        ));

        $inventory = array();
        foreach ($results->products as $product) {
            // Own SKU only: a variation without one would otherwise report its parent's SKU.
            $sku = $product->get_sku('edit');
            if (!empty($sku)) {
                $inventory[$sku] = $product->get_stock_quantity();
            }
        }

        return new \WP_REST_Response(
            array(
                'status'      => 'success',
                'inventory'   => $inventory,
                'page'        => $page,
                'per_page'    => $per_page,
                'total'       => (int) $results->total,
                'total_pages' => (int) $results->max_num_pages,
            ),
            200
        );
    }
}

<?php

namespace Baltmu\Reports;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Handles SKU auditing on the Primary node.
 * Products without SKUs cannot be reliably synced to Secondary nodes.
 */
class SkuAudit
{

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        // AJAX handler for auto-generating missing SKUs
        add_action('wp_ajax_baltmu_generate_skus', array($this, 'ajax_generate_missing_skus'));
    }

    /**
     * Query the database for products/variations that do not have a SKU assigned.
     *
     * @return array Array of objects containing post_id, post_title, post_type.
     */
    public static function get_missing_skus()
    {
        global $wpdb;

        // WooCommerce stores SKU in postmeta under '_sku'. 
        // We want all published products/variations where _sku does not exist or is empty.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_results($wpdb->prepare("
			SELECT p.ID as post_id, p.post_title, p.post_type 
			FROM %i p
			LEFT JOIN %i pm ON (p.ID = pm.post_id AND pm.meta_key = '_sku')
			WHERE p.post_type IN ('product', 'product_variation')
			AND p.post_status IN ('publish', 'private')
			AND (pm.meta_value IS NULL OR pm.meta_value = '')
			ORDER BY p.ID DESC
			LIMIT 500
		", $wpdb->posts, $wpdb->postmeta));
    }

    /**
     * Counts all published products/variations without a SKU (get_missing_skus() lists at most 500).
     *
     * @return int
     */
    public static function count_missing_skus()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var($wpdb->prepare("
			SELECT COUNT(p.ID)
			FROM %i p
			LEFT JOIN %i pm ON (p.ID = pm.post_id AND pm.meta_key = '_sku')
			WHERE p.post_type IN ('product', 'product_variation')
			AND p.post_status IN ('publish', 'private')
			AND (pm.meta_value IS NULL OR pm.meta_value = '')
		", $wpdb->posts, $wpdb->postmeta));
    }

    /**
     * AJAX endpoint to automatically generate SKUs for products missing them.
     */
    public function ajax_generate_missing_skus()
    {
        // Security checks: nonce, then capability.
        check_ajax_referer('baltmu_admin_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => esc_html__('Permission denied.', 'baltoro-multi-store-sync-for-woocommerce')), 403);
        }

        $missing = self::get_missing_skus();
        $updated_count = 0;

        foreach ($missing as $item) {
            $product = wc_get_product($item->post_id);
            if ($product) {
                // Generate a standard patterned SKU using the ID
                $new_sku = 'BALTMU-' . $item->post_id;

                // Ensure it's globally unique in this database just in case
                if (!wc_get_product_id_by_sku($new_sku)) {
                    $product->set_sku($new_sku);
                    $product->save();
                    $updated_count++;
                }
            }
        }

        wp_send_json_success(array(
            'message' => esc_html(
                sprintf(
                    /* translators: %d: Number of products */
                    _n('Successfully generated SKUs for %d product.', 'Successfully generated SKUs for %d products.', $updated_count, 'baltoro-multi-store-sync-for-woocommerce'),
                    $updated_count
                )
            )
        ));
    }
}

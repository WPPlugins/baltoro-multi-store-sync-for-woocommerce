<?php

namespace Baltmu\Sync\Product;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Handles saving and retrieving per-secondary product overrides
 * on the Primary node.
 */
class OverrideManager
{

    /**
     * Retrieve overrides for a specific product and secondary site.
     *
     * @param int $product_id
     * @param int $site_id
     * @return array
     */
    public static function get_override($product_id, $site_id)
    {
        $cache_key = "baltmu_override_{$product_id}_{$site_id}";
        $cached = wp_cache_get($cache_key, \Baltmu\Security\Authenticator::CACHE_GROUP);
        
        if (false !== $cached) {
            return $cached;
        }

        global $wpdb;

        $table = $wpdb->prefix . 'baltmu_product_overrides';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT override_data FROM %i WHERE product_id = %d AND site_id = %d",
            $table,
            $product_id,
            $site_id
        ));

        $data = array();
        if ($row && !empty($row->override_data)) {
            $data = json_decode($row->override_data, true) ?: array();
        }

        wp_cache_set($cache_key, $data, \Baltmu\Security\Authenticator::CACHE_GROUP, 300);
        return $data;
    }

    /**
     * Save overrides for a specific product and secondary site.
     *
     * @param int   $product_id
     * @param int   $site_id
     * @param array $override_data Key value pairs of fields to override (e.g. ['name' => 'Custom Title'])
     * @return int|false The number of rows inserted/updated, or false on error.
     */
    public static function save_override($product_id, $site_id, $override_data)
    {
        global $wpdb;

        $table = $wpdb->prefix . 'baltmu_product_overrides';
        
        // Invalidate cache
        $cache_key = "baltmu_override_{$product_id}_{$site_id}";
        wp_cache_delete($cache_key, \Baltmu\Security\Authenticator::CACHE_GROUP);

        // Clean up empty values to revert to primary's default
        $cleaned_data = array_filter($override_data, function ($val) {
            return $val !== '' && $val !== null;
        });

        // If everything is empty, delete the record.
        if (empty($cleaned_data)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return $wpdb->delete($table, array(
                'product_id' => $product_id,
                'site_id' => $site_id
            ), array('%d', '%d'));
        }

        $json = wp_json_encode($cleaned_data);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->replace(
            $table,
            array(
                'product_id' => $product_id,
                'site_id' => $site_id,
                'override_data' => $json,
            ),
            array('%d', '%d', '%s')
        );
    }
}

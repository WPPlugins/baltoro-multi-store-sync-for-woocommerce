<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Handles injecting custom Baltoro MultiSync origin meta data into the WooCommerce Admin Order UI.
 */
class OrderUI
{
    /**
     * Register hooks.
     */
    public function init()
    {
        // Only display on the Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        // Admin Order List Columns (HPOS support)
        add_filter('manage_woocommerce_page_wc-orders_columns', array($this, 'add_order_origin_column'), 10, 1);
        add_action('manage_woocommerce_page_wc-orders_custom_column', array($this, 'render_order_origin_column'), 10, 2);

        // Legacy Custom Post Type fallback (for older WC versions before HPOS)
        add_filter('manage_edit-shop_order_columns', array($this, 'add_order_origin_column'), 10, 1);
        add_action('manage_shop_order_posts_custom_column', array($this, 'render_legacy_order_origin_column'), 10, 2);

        // Order Details Edit Screen (HPOS & Legacy Native)
        add_action('woocommerce_admin_order_data_after_order_details', array($this, 'add_origin_to_order_details'), 10, 1);
    }

    /**
     * Helper to get the origin details formatted elegantly.
     */
    private function get_origin_info($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return false;
        }

        $origin_site_key = $order->get_meta('_baltmu_origin_site');
        $origin_order_id = $order->get_meta('_baltmu_origin_order_id');

        if (empty($origin_site_key) || empty($origin_order_id)) {
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'baltmu_sites';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $site = $wpdb->get_row($wpdb->prepare("SELECT nickname, url FROM %i WHERE api_key = %s", $table, $origin_site_key));

        $site_name = $origin_site_key; // fallback to key UUID if site was maliciously deleted
        if ($site) {
            $site_name = !empty($site->nickname) ? $site->nickname : $site->url;
        }

        return array(
            'site' => $site_name,
            'order_id' => $origin_order_id
        );
    }

    public function add_order_origin_column($columns)
    {
        $new_columns = array();
        foreach ($columns as $key => $name) {
            $new_columns[$key] = $name;
            if ('order_date' === $key) { // Inject right before the date column
                $new_columns['baltmu_origin'] = __('Baltoro Origin', 'baltoro-multi-store-sync-for-woocommerce');
            }
        }

        // Fallback if order_date column doesn't exist explicitly
        if (!isset($new_columns['baltmu_origin'])) {
            $new_columns['baltmu_origin'] = __('Baltoro Origin', 'baltoro-multi-store-sync-for-woocommerce');
        }

        return $new_columns;
    }

    public function render_order_origin_column($column, $order)
    {
        if ('baltmu_origin' === $column) {
            $order_id = is_numeric($order) ? $order : $order->get_id();
            $info = $this->get_origin_info($order_id);
            if ($info) {
                echo '<strong>' . esc_html($info['site']) . '</strong><br>';
                /* translators: %s: Remote order ID */
                echo '<small style="color:#777;">' . esc_html(sprintf(__('Remote Order #%s', 'baltoro-multi-store-sync-for-woocommerce'), $info['order_id'])) . '</small>';
            } else {
                echo '<span style="color:#a8a8a8;">— (' . esc_html__('Hub Native', 'baltoro-multi-store-sync-for-woocommerce') . ')</span>';
            }
        }
    }

    public function render_legacy_order_origin_column($column, $post_id)
    {
        $this->render_order_origin_column($column, $post_id);
    }

    public function add_origin_to_order_details($order)
    {
        $info = $this->get_origin_info($order->get_id());
        if ($info) {
            echo '<br class="clear" />';
            echo '<h3>' . esc_html__('Baltoro Multisite Sync Origin', 'baltoro-multi-store-sync-for-woocommerce') . '</h3>';
            echo '<p><strong>' . esc_html__('Sourced From:', 'baltoro-multi-store-sync-for-woocommerce') . '</strong> ' . esc_html($info['site']) . '<br>';
            echo '<strong>' . esc_html__('Remote Order ID:', 'baltoro-multi-store-sync-for-woocommerce') . '</strong> #' . esc_html($info['order_id']) . '</p>';
        }
    }
}

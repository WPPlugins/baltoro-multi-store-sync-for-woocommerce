<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Custom WP_List_Table for Global Inventory.
 */
class GlobalInventoryTable extends \WP_List_Table
{
    protected $network_inventory = array();

    public function __construct()
    {
        parent::__construct(array(
            'singular' => __('Inventory Item', 'baltoro-multi-store-sync-for-woocommerce'),
            'plural'   => __('Inventory Items', 'baltoro-multi-store-sync-for-woocommerce'),
            'ajax'     => false
        ));

        $this->network_inventory = \Baltmu\Reports\InventoryData::get_network_inventory();
    }

    public function get_columns()
    {
        $columns = array(
            'product' => __('Product Name', 'baltoro-multi-store-sync-for-woocommerce'),
            'status'  => __('Status', 'baltoro-multi-store-sync-for-woocommerce'),
            'action'  => __('Actions', 'baltoro-multi-store-sync-for-woocommerce'),
            'local'   => __('Primary Node', 'baltoro-multi-store-sync-for-woocommerce'),
        );

        foreach ($this->network_inventory as $url => $data) {
            $id = 'site_' . md5($url);
            $label = !empty($data['nickname']) ? $data['nickname'] : $url;
            $columns[$id] = esc_html($label);
        }

        return $columns;
    }

    protected function column_default($item, $column_name)
    {
        if (strpos($column_name, 'site_') === 0) {
            $found_url = '';
            foreach ($this->network_inventory as $url => $data) {
                if ('site_' . md5($url) === $column_name) {
                    $found_url = $url;
                    break;
                }
            }

            if ($found_url && isset($this->network_inventory[$found_url]['inventory'][$item['sku']])) {
                // Remote data: always escape.
                return esc_html($this->network_inventory[$found_url]['inventory'][$item['sku']]);
            }
            return '—';
        }
        return '';
    }

    protected function column_product($item)
    {
        $name = esc_html($item['name']);
        if (!empty($item['variation_desc'])) {
            $name .= ' <span style="color: #646970;">— ' . esc_html($item['variation_desc']) . '</span>';
        }

        return sprintf(
            '<strong><a href="%s">%s</a></strong><br><small>%s <code>%s</code></small>',
            esc_url(get_edit_post_link($item['parent_id'] ?: $item['id'])),
            $name,
            esc_html__('SKU:', 'baltoro-multi-store-sync-for-woocommerce'),
            esc_html($item['sku'])
        );
    }

    protected function column_status($item)
    {
        $mismatch = false;
        foreach ($this->network_inventory as $url => $data) {
            $remote_qty = isset($data['inventory'][$item['sku']]) ? $data['inventory'][$item['sku']] : null;
            if ($remote_qty !== $item['local_qty']) {
                $mismatch = true;
                break;
            }
        }

        if ($mismatch) {
            return '<span class="dashicons dashicons-warning" style="color: #dc3232;"></span> <span style="color: #dc3232;">' . esc_html__('Mismatch', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
        }
        return '<span class="dashicons dashicons-yes" style="color: #46b450;"></span> ' . esc_html__('In Sync', 'baltoro-multi-store-sync-for-woocommerce');
    }

    protected function column_action($item)
    {
        return sprintf(
            '<button type="button" class="button button-secondary baltmu-force-sync" data-id="%d">%s</button>',
            absint($item['id']),
            esc_html__('Force Sync', 'baltoro-multi-store-sync-for-woocommerce')
        );
    }

    protected function column_local($item)
    {
        return '<strong>' . esc_html($item['local_qty']) . '</strong>';
    }

    public function get_views()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $current_status = isset($_GET['mismatch_only']) ? 'mismatch' : 'all';
        $views = array();

        $all_url = remove_query_arg('mismatch_only');
        $mismatch_url = add_query_arg('mismatch_only', '1');

        $views['all'] = sprintf(
            '<a href="%s" class="%s">%s</a>',
            esc_url($all_url),
            $current_status === 'all' ? 'current' : '',
            esc_html__('All Products', 'baltoro-multi-store-sync-for-woocommerce')
        );

        $views['mismatch'] = sprintf(
            '<a href="%s" class="%s">%s</a>',
            esc_url($mismatch_url),
            $current_status === 'mismatch' ? 'current' : '',
            esc_html__('Mismatches Only', 'baltoro-multi-store-sync-for-woocommerce')
        );

        return $views;
    }

    public function prepare_items()
    {
        $per_page     = $this->get_items_per_page('baltmu_inventory_per_page', 20);
        $current_page = $this->get_pagenum();

        // One row per SKU: simple products and the variations of variable products.
        // Counting and paging are done on these rows, so "N items" matches what the table lists
        // (products without a SKU are not listed and are not counted).
        $rows = self::get_sku_rows();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['mismatch_only'])) {
            $rows = array_values(array_filter($rows, function ($row) {
                $item = $this->build_item($row);
                return $item && $this->should_include($item);
            }));
        }

        $total_items = count($rows);
        $total_pages = (int) ceil($total_items / $per_page);
        if ($total_pages > 0 && $current_page > $total_pages) {
            $current_page = $total_pages;
        }

        $data = array();
        foreach (array_slice($rows, ($current_page - 1) * $per_page, $per_page) as $row) {
            $item = $this->build_item($row);
            if ($item) {
                $data[] = $item;
            }
        }

        $this->items = $data;

        $this->set_pagination_args(array(
            'total_items' => $total_items,
            'per_page'    => $per_page,
            'total_pages' => $total_pages,
        ));

        $this->_column_headers = array($this->get_columns(), array(), array());
    }

    /**
     * Lists the inventory rows (IDs only): published simple products with a SKU, and the
     * published/private variations with a SKU of published variable products. Ordered like
     * the screen shows them: by parent product ID, then variation order.
     *
     * @return array List of ['id' => int, 'parent_id' => int].
     */
    public static function get_sku_rows()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IDs only; read on each screen load so counts are always current.
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT id, parent_id FROM (
                SELECT p.ID AS id, 0 AS parent_id, p.ID AS sort_parent, 0 AS sort_order
                FROM %i p
                INNER JOIN %i sku ON (sku.post_id = p.ID AND sku.meta_key = '_sku' AND sku.meta_value <> '')
                INNER JOIN %i tr ON (tr.object_id = p.ID)
                INNER JOIN %i tt ON (tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type')
                INNER JOIN %i t ON (t.term_id = tt.term_id AND t.slug = 'simple')
                WHERE p.post_type = 'product' AND p.post_status = 'publish'
                UNION ALL
                SELECT v.ID AS id, v.post_parent AS parent_id, v.post_parent AS sort_parent, v.menu_order AS sort_order
                FROM %i v
                INNER JOIN %i p ON (p.ID = v.post_parent AND p.post_type = 'product' AND p.post_status = 'publish')
                INNER JOIN %i sku ON (sku.post_id = v.ID AND sku.meta_key = '_sku' AND sku.meta_value <> '')
                INNER JOIN %i tr ON (tr.object_id = p.ID)
                INNER JOIN %i tt ON (tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type')
                INNER JOIN %i t ON (t.term_id = tt.term_id AND t.slug = 'variable')
                WHERE v.post_type = 'product_variation' AND v.post_status IN ('publish', 'private')
            ) AS rows_list
            ORDER BY sort_parent ASC, sort_order ASC, id ASC",
            $wpdb->posts,
            $wpdb->postmeta,
            $wpdb->term_relationships,
            $wpdb->term_taxonomy,
            $wpdb->terms,
            $wpdb->posts,
            $wpdb->posts,
            $wpdb->postmeta,
            $wpdb->term_relationships,
            $wpdb->term_taxonomy,
            $wpdb->terms
        ), ARRAY_A);

        $rows = array();
        foreach ((array) $results as $r) {
            $rows[] = array(
                'id'        => (int) $r['id'],
                'parent_id' => (int) $r['parent_id'],
            );
        }
        return $rows;
    }

    /**
     * Builds the display data for one row.
     *
     * @param array $row ['id' => int, 'parent_id' => int]
     * @return array|null
     */
    protected function build_item($row)
    {
        $product = wc_get_product($row['id']);
        if (!$product) {
            return null;
        }

        $sku = $product->get_sku();
        if ('' === (string) $sku) {
            return null;
        }

        $is_variation = $row['parent_id'] > 0;
        $parent       = $is_variation ? wc_get_product($row['parent_id']) : null;

        return array(
            'id'             => $product->get_id(),
            'parent_id'      => $row['parent_id'],
            'name'           => $parent ? $parent->get_name() : $product->get_name(),
            'variation_desc' => ($product instanceof \WC_Product_Variation) ? wc_get_formatted_variation($product, true) : '',
            'sku'            => $sku,
            'local_qty'      => $product->get_stock_quantity(),
        );
    }

    /**
     * Helper to check if item should be included based on filters.
     */
    protected function should_include($item)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['mismatch_only'])) {
            $is_mismatch = false;
            foreach ($this->network_inventory as $url => $net_data) {
                $remote_qty = isset($net_data['inventory'][$item['sku']]) ? $net_data['inventory'][$item['sku']] : null;
                if ($remote_qty !== $item['local_qty']) {
                    $is_mismatch = true;
                    break;
                }
            }
            return $is_mismatch;
        }
        return true;
    }
}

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
        $per_page = $this->get_items_per_page('baltmu_inventory_per_page', 20);
        $current_page = $this->get_pagenum();

        // Fetch all publish simple and variable products
        // Page through parent products instead of loading the whole catalogue at once.
        $query = wc_get_products(array(
            'limit'    => $per_page,
            'page'     => $current_page,
            'paginate' => true,
            'status'   => 'publish',
            'type'     => array('simple', 'variable'),
            'orderby'  => 'ID',
            'order'    => 'ASC',
        ));
        $products = $query->products;

        $data = array();
        foreach ($products as $p) {
            
            if ('variable' === $p->get_type()) {
                // Unpack variations for variable products
                $variation_ids = $p->get_children();
                foreach ($variation_ids as $v_id) {
                    $v = wc_get_product($v_id);
                    if (!$v) continue;

                    $sku = $v->get_sku();
                    if (empty($sku)) continue;

                    $local_qty = $v->get_stock_quantity();
                    $item = array(
                        'id'             => $v->get_id(),
                        'parent_id'      => $p->get_id(),
                        'name'           => $p->get_name(),
                        'variation_desc' => ($v instanceof \WC_Product_Variation) ? wc_get_formatted_variation($v, true) : '',
                        'sku'            => $sku,
                        'local_qty'      => $local_qty,
                    );

                    if ($this->should_include($item)) {
                        $data[] = $item;
                    }
                }
            } else {
                // Simple product
                $sku = $p->get_sku();
                if (empty($sku)) continue;

                $local_qty = $p->get_stock_quantity();
                $item = array(
                    'id'             => $p->get_id(),
                    'parent_id'      => 0,
                    'name'           => $p->get_name(),
                    'variation_desc' => '',
                    'sku'            => $sku,
                    'local_qty'      => $local_qty,
                );

                if ($this->should_include($item)) {
                    $data[] = $item;
                }
            }
        }

        // Rows are already limited to this page of parent products (variations are expanded per parent).
        $this->items = $data;

        $this->set_pagination_args(array(
            'total_items' => (int) $query->total,
            'per_page'    => $per_page,
            'total_pages' => (int) $query->max_num_pages,
        ));

        $this->_column_headers = array($this->get_columns(), array(), array());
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

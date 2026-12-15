<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders the Data Table for Synchronization Logs.
 */
class SyncLogsTable extends \WP_List_Table
{

    public function __construct()
    {
        parent::__construct(array(
            'singular' => __('Sync Log', 'baltoro-multi-store-sync-for-woocommerce'),
            'plural' => __('Sync Logs', 'baltoro-multi-store-sync-for-woocommerce'),
            'ajax' => false
        ));
    }

    public function get_columns()
    {
        return array(
            'cb' => '<input type="checkbox" />',
            'created_at' => __('Date', 'baltoro-multi-store-sync-for-woocommerce'),
            'event_type' => __('Event Type', 'baltoro-multi-store-sync-for-woocommerce'),
            'target_site_id' => __('Target Site', 'baltoro-multi-store-sync-for-woocommerce'),
            'status' => __('Status', 'baltoro-multi-store-sync-for-woocommerce'),
            'error_message' => __('Details', 'baltoro-multi-store-sync-for-woocommerce'),
        );
    }

    public function get_sortable_columns()
    {
        return array(
            'created_at' => array('created_at', true),
            'status' => array('status', false),
        );
    }

    protected function column_default($item, $column_name)
    {
        switch ($column_name) {
            case 'created_at':
            case 'event_type':
            case 'target_site_id':
            case 'status':
            case 'error_message':
                return isset($item[$column_name]) ? esc_html($item[$column_name]) : '';
            default:
                return '';
        }
    }

    protected function column_target_site_id($item)
    {
        $node_type = \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary');
        
        if (!empty($item['nickname'])) {
            return '<strong>' . esc_html($item['nickname']) . '</strong>';
        } elseif (!empty($item['url'])) {
            return '<code>' . esc_html($item['url']) . '</code>';
        } elseif ('secondary' === $node_type && (empty($item['target_site_id']) || $item['target_site_id'] == 0)) {
            // On a secondary node, if targeted site is 0, it's the Primary Hub
            $primary_nickname = \Baltmu\Utils\Cache::get_option('baltmu_primary_nickname');
            return '<strong>' . ($primary_nickname ? esc_html($primary_nickname) : esc_html__('Primary Hub', 'baltoro-multi-store-sync-for-woocommerce')) . '</strong>';
        } elseif (empty($item['target_site_id'])) {
            return '&mdash;';
        } else {
            return '<code>' . esc_html(sprintf(/* translators: %s: site ID */ __('ID: %s', 'baltoro-multi-store-sync-for-woocommerce'), $item['target_site_id'])) . '</code>';
        }
    }

    protected function column_cb($item)
    {
        return sprintf(
            '<input type="checkbox" name="log[]" value="%d" />',
            absint($item['id'])
        );
    }

    protected function column_status($item)
    {
        if ('success' === $item['status']) {
            return UI::pill_html('success', __('Success', 'baltoro-multi-store-sync-for-woocommerce'));
        }
        if ('skipped' === $item['status']) {
            return UI::pill_html('warning', __('Skipped', 'baltoro-multi-store-sync-for-woocommerce'));
        }
        return UI::pill_html('danger', ucfirst((string) $item['status']));
    }

    protected function column_event_type($item)
    {
        return '<strong>' . esc_html(UI::event_label(isset($item['event_type']) ? $item['event_type'] : '')) . '</strong>';
    }

    protected function column_created_at($item)
    {
        return '<span class="baltmu-muted">' . esc_html(isset($item['created_at']) ? $item['created_at'] : '') . '</span>';
    }

    public function no_items()
    {
        echo '<span class="baltmu-muted">' . esc_html__('No sync events yet. Product, stock and order syncs appear here as soon as they run.', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
    }

    public function prepare_items()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'baltmu_sync_logs';
        $table_sites = $wpdb->prefix . 'baltmu_sites';

        $per_page = 20;
        $columns = $this->get_columns();
        $hidden = array();
        $sortable = $this->get_sortable_columns();

        $this->_column_headers = array($columns, $hidden, $sortable);

        // Process bulk actions
        $this->process_bulk_action();

        $where = '';
        
        // Nonce verification for sorting and pagination is done implicitly by WP_List_Table,
        // but for strict security standards, we unslash and sanitize correctly.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $orderby = ( ! empty( $_REQUEST['orderby'] ) ) ? sanitize_text_field( wp_unslash( $_REQUEST['orderby'] ) ) : 'created_at';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $order   = ( ! empty( $_REQUEST['order'] ) ) ? strtoupper( sanitize_text_field( wp_unslash( $_REQUEST['order'] ) ) ) : 'DESC';
        
        $allowed_orderby = array('created_at', 'status');
        if (!in_array($orderby, $allowed_orderby)) {
            $orderby = 'created_at';
        }

        $order = ('ASC' === $order) ? 'ASC' : 'DESC';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total_items = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", $table_name));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $current_page = ( isset( $_REQUEST['paged'] ) ) ? max( 1, intval( $_REQUEST['paged'] ) ) : 1;
        $offset = ($current_page - 1) * $per_page;

        // Two complete prepared queries; the sort direction is a literal in each.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, admin list screen.
        $this->items = ('ASC' === $order)
            ? $wpdb->get_results($wpdb->prepare('SELECT l.*, s.nickname, s.url FROM %i l LEFT JOIN %i s ON l.target_site_id = s.id ORDER BY l.%i ASC LIMIT %d OFFSET %d', $table_name, $table_sites, $orderby, $per_page, $offset), ARRAY_A)
            : $wpdb->get_results($wpdb->prepare('SELECT l.*, s.nickname, s.url FROM %i l LEFT JOIN %i s ON l.target_site_id = s.id ORDER BY l.%i DESC LIMIT %d OFFSET %d', $table_name, $table_sites, $orderby, $per_page, $offset), ARRAY_A);
        // phpcs:enable

        $this->set_pagination_args(array(
            'total_items' => $total_items,
            'per_page' => $per_page,
            'total_pages' => ceil($total_items / $per_page)
        ));
    }

    public function get_bulk_actions()
    {
        return array(
            'delete' => __('Delete', 'baltoro-multi-store-sync-for-woocommerce')
        );
    }

    public function process_bulk_action()
    {
        if ('delete' === $this->current_action()) {
            check_admin_referer('bulk-' . $this->_args['plural']);

            if (!current_user_can('manage_woocommerce')) {
                wp_die(esc_html__('You do not have permission to do this.', 'baltoro-multi-store-sync-for-woocommerce'), 403);
            }

            if (!empty($_POST['log']) && is_array($_POST['log'])) {
                global $wpdb;
                $table_name = $wpdb->prefix . 'baltmu_sync_logs';
                $log_ids = array_map('absint', wp_unslash($_POST['log']));

                foreach ($log_ids as $id) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->delete($table_name, array('id' => $id), array('%d'));
                }
            }
        }
    }
}

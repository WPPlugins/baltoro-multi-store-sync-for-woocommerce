<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders the Data Table for the Dead Letter Queue.
 */
class DeadLetterQueueTable extends \WP_List_Table
{
    /**
     * Result messages from bulk actions handled by add-ons.
     *
     * @var string[]
     */
    private $messages = array();

    /**
     * Result messages to show above the table.
     *
     * @return string[]
     */
    public function get_messages()
    {
        return $this->messages;
    }

    public function __construct()
    {
        parent::__construct(array(
            'singular' => __('Dead Letter', 'baltoro-multi-store-sync-for-woocommerce'),
            'plural' => __('Dead Letters', 'baltoro-multi-store-sync-for-woocommerce'),
            'ajax' => false
        ));
    }

    public function get_columns()
    {
        return array(
            'cb' => '<input type="checkbox" />',
            'failed_at' => __('Date Failed', 'baltoro-multi-store-sync-for-woocommerce'),
            'queue_name' => __('Job Type', 'baltoro-multi-store-sync-for-woocommerce'),
            'failure_reason' => __('Failure Reason & Logs', 'baltoro-multi-store-sync-for-woocommerce'),
            'payload' => __('JSON Payload', 'baltoro-multi-store-sync-for-woocommerce'),
        );
    }

    public function get_sortable_columns()
    {
        return array(
            'failed_at' => array('failed_at', true),
            'queue_name' => array('queue_name', false),
        );
    }

    protected function column_default($item, $column_name)
    {
        switch ($column_name) {
            case 'failed_at':
            case 'failure_reason':
                return isset($item[$column_name]) ? esc_html($item[$column_name]) : '';
            case 'payload':
                return '<textarea readonly rows="3" class="baltmu-payload">' . esc_textarea(isset($item['payload']) ? $item['payload'] : '') . '</textarea>';
            default:
                return '';
        }
    }

    protected function column_queue_name($item)
    {
        $name = isset($item['queue_name']) ? (string) $item['queue_name'] : '';
        return '<strong>' . esc_html(UI::event_label(preg_replace('/^baltmu_/', '', $name))) . '</strong>';
    }

    public function no_items()
    {
        echo '<span class="baltmu-muted">' . esc_html__('No failed jobs. Everything that failed was delivered on a later retry.', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
    }

    protected function column_cb($item)
    {
        return sprintf(
            '<input type="checkbox" name="dlq[]" value="%d" />',
            absint($item['id'])
        );
    }

    protected function column_failed_at($item)
    {
        $out = isset($item['failed_at']) ? esc_html($item['failed_at']) : '';
        if (in_array((string) $item['queue_name'], DeadLetterQueue::retryable_hooks(), true)) {
            $out .= $this->row_actions(array(
                'retry' => sprintf('<a href="%s">%s</a>', esc_url(DeadLetterQueue::retry_url($item['id'])), esc_html__('Retry', 'baltoro-multi-store-sync-for-woocommerce')),
            ));
        }
        return $out;
    }

    protected function column_failure_reason($item)
    {
        return '<div class="baltmu-error">' . esc_html($item['failure_reason']) . '</div>';
    }

    public function prepare_items()
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'baltmu_dead_letter';

        $per_page = 20;
        $columns = $this->get_columns();
        $hidden = array();
        $sortable = $this->get_sortable_columns();

        $this->_column_headers = array($columns, $hidden, $sortable);

        // Process bulk actions
        $this->process_bulk_action();

        // Note: Nonce verification for sorting/pagination is handled by the framework but we sanitize for standards
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $orderby = ( ! empty( $_REQUEST['orderby'] ) ) ? sanitize_text_field( wp_unslash( $_REQUEST['orderby'] ) ) : 'failed_at';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $order   = ( ! empty( $_REQUEST['order'] ) ) ? strtoupper( sanitize_text_field( wp_unslash( $_REQUEST['order'] ) ) ) : 'DESC';

        $allowed_orderby = array('failed_at', 'queue_name');
        if (!in_array($orderby, $allowed_orderby)) {
            $orderby = 'failed_at';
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
            ? $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY %i ASC LIMIT %d OFFSET %d', $table_name, $orderby, $per_page, $offset), ARRAY_A)
            : $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY %i DESC LIMIT %d OFFSET %d', $table_name, $orderby, $per_page, $offset), ARRAY_A);
        // phpcs:enable

        $this->set_pagination_args(array(
            'total_items' => $total_items,
            'per_page' => $per_page,
            'total_pages' => ceil($total_items / $per_page)
        ));
    }

    public function get_bulk_actions()
    {
        $actions = array(
            'delete' => __('Delete Permanently', 'baltoro-multi-store-sync-for-woocommerce')
        );

        /**
         * Filters the bulk actions of the failed-jobs table.
         *
         * Add-ons that add an action handle it with the baltmu_dlq_bulk_action filter.
         *
         * @param array $actions Action key => label.
         */
        return (array) apply_filters('baltmu_dlq_bulk_actions', $actions);
    }

    public function process_bulk_action()
    {
        $action = $this->current_action();
        if (!$action) {
            return;
        }

        if (!array_key_exists($action, $this->get_bulk_actions())) {
            return;
        }

        check_admin_referer('bulk-' . $this->_args['plural']);

        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'baltoro-multi-store-sync-for-woocommerce'), 403);
        }

        $ids = (!empty($_POST['dlq']) && is_array($_POST['dlq'])) ? array_filter(array_map('absint', wp_unslash($_POST['dlq']))) : array();
        if (empty($ids)) {
            return;
        }

        if ('delete' === $action) {
            global $wpdb;
            $table_name = $wpdb->prefix . 'baltmu_dead_letter';
            foreach ($ids as $id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->delete($table_name, array('id' => $id), array('%d'));
            }
            return;
        }

        /**
         * Handles a bulk action an add-on added with baltmu_dlq_bulk_actions.
         *
         * @param string $message Message to show above the table ('' for none).
         * @param string $action  The bulk action key.
         * @param int[]  $ids     Selected dead-letter row IDs.
         */
        $message = apply_filters('baltmu_dlq_bulk_action', '', $action, array_values($ids));
        if (is_string($message) && '' !== $message) {
            $this->messages[] = $message;
        }
    }
}

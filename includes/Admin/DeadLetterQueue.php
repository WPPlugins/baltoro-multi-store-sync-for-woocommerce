<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles the Dead Letter Queue (failed jobs) admin screen.
 */
class DeadLetterQueue
{
    /**
     * admin-post action of the per-row Retry link.
     */
    const RETRY_ACTION = 'baltmu_dlq_retry';

    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('admin_menu', array($this, 'add_dlq_page'));
        add_action('admin_post_' . self::RETRY_ACTION, array($this, 'handle_retry'));
    }

    /**
     * Add the DLQ page under the MultiSync Dashboard.
     */
    public function add_dlq_page()
    {
        // Only display on the Primary node
        if ('primary' !== get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        add_submenu_page(
            'baltmu-dashboard',
            __('Dead Letter Queue', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Dead Letter Queue', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            'baltmu-dlq',
            array($this, 'render_page')
        );
    }

    /**
     * Job hooks that may be queued again from the failed-jobs screen.
     *
     * @return string[]
     */
    public static function retryable_hooks()
    {
        $hooks = array(
            \Baltmu\Jobs\ProductBroadcastJob::HOOK_NAME,
            \Baltmu\Jobs\InventoryBroadcastJob::HOOK_NAME,
            \Baltmu\Jobs\OrderBroadcastJob::HOOK_NAME,
            \Baltmu\Jobs\OrderStatusBroadcastJob::HOOK_NAME,
        );

        /**
         * Filters the job hooks that can be retried from the failed-jobs queue.
         *
         * Add-ons that run their own SyncJob subclasses add their hook here.
         *
         * @param string[] $hooks Action Scheduler hook names.
         */
        return array_values(array_filter(array_map('strval', (array) apply_filters('baltmu_dlq_retryable_hooks', $hooks))));
    }

    /**
     * Queues one failed job again and removes it from the failed-jobs queue.
     *
     * The job starts with a fresh retry count, so it gets the normal retries again. If it
     * still fails it comes back to this queue as a new entry.
     *
     * @param int $id Row ID in the dead-letter table.
     * @return bool True if the job was queued.
     */
    public static function retry($id)
    {
        global $wpdb;

        $id = absint($id);
        if (!$id || !function_exists('as_enqueue_async_action')) {
            return false;
        }

        $table = $wpdb->prefix . \Baltmu\Jobs\SyncJob::DLQ_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, single row.
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, queue_name, payload FROM %i WHERE id = %d', $table, $id), ARRAY_A);
        if (!$row || !in_array((string) $row['queue_name'], self::retryable_hooks(), true)) {
            return false;
        }

        $args = json_decode((string) $row['payload'], true);
        if (!is_array($args)) {
            return false;
        }
        unset($args['_retry_count']);

        if (!as_enqueue_async_action((string) $row['queue_name'], array($args), 'baltmu_sync')) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
        $wpdb->delete($table, array('id' => $id), array('%d'));
        return true;
    }

    /**
     * Retry link handler (one job at a time).
     */
    public function handle_retry()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'baltoro-multi-store-sync-for-woocommerce'), '', array('response' => 403));
        }

        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer(self::RETRY_ACTION . '_' . $id);

        $message = self::retry($id) ? 'retried' : 'retry_failed';

        wp_safe_redirect(add_query_arg(array('page' => 'baltmu-dlq', 'message' => $message), admin_url('admin.php')));
        exit;
    }

    /**
     * URL of the Retry link for one row.
     *
     * @param int $id Row ID.
     * @return string
     */
    public static function retry_url($id)
    {
        $id = absint($id);
        return wp_nonce_url(
            add_query_arg(array('action' => self::RETRY_ACTION, 'id' => $id), admin_url('admin-post.php')),
            self::RETRY_ACTION . '_' . $id
        );
    }

    /**
     * Display the DLQ table.
     */
    public function render_page()
    {
        $table = new \Baltmu\Admin\DeadLetterQueueTable();
        $table->prepare_items();

        echo '<div class="wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html__('Dead Letter Queue', 'baltoro-multi-store-sync-for-woocommerce') . '</h1>';
        echo '<hr class="wp-header-end">';
        echo '<p>' . esc_html__('Sync jobs that still failed after their automatic retries. Fix the cause (for example a store that was offline), then click Retry on a job to send it again.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag after a redirect.
        $message = isset($_GET['message']) ? sanitize_key(wp_unslash($_GET['message'])) : '';
        if ('deleted' === $message) {
            echo '<div class="updated notice is-dismissible"><p>' . esc_html__('Log entries deleted.', 'baltoro-multi-store-sync-for-woocommerce') . '</p></div>';
        } elseif ('retried' === $message) {
            echo '<div class="updated notice is-dismissible"><p>' . esc_html__('The job was queued again. Its result appears in Sync Logs.', 'baltoro-multi-store-sync-for-woocommerce') . '</p></div>';
        } elseif ('retry_failed' === $message) {
            echo '<div class="error notice is-dismissible"><p>' . esc_html__('The job could not be queued again.', 'baltoro-multi-store-sync-for-woocommerce') . '</p></div>';
        }

        foreach ($table->get_messages() as $notice) {
            echo '<div class="updated notice is-dismissible"><p>' . esc_html($notice) . '</p></div>';
        }

        echo '<form method="post">';
        $table->display();
        echo '</form>';

        ProUpgrade::hint(__('Retry many failed jobs at once with Baltoro MultiSync Pro.', 'baltoro-multi-store-sync-for-woocommerce'));
        echo '</div>';
    }
}

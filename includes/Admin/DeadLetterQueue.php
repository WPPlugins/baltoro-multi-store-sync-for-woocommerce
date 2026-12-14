<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles the Dead Letter Queue (DLQ) administrative logic.
 */
class DeadLetterQueue
{
    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('admin_menu', array($this, 'add_dlq_page'));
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
     * Display the DLQ table.
     */
    public function render_page()
    {
        $table = new \Baltmu\Admin\DeadLetterQueueTable();
        $table->prepare_items();

        echo '<div class="wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html__('Dead Letter Queue', 'baltoro-multi-store-sync-for-woocommerce') . '</h1>';
        echo '<hr class="wp-header-end">';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['message']) && 'deleted' === $_GET['message']) {
            echo '<div class="updated notice is-dismissible"><p>' . esc_html__('Log entries deleted.', 'baltoro-multi-store-sync-for-woocommerce') . '</p></div>';
        }

        echo '<form method="post">';
        $table->display();
        echo '</form>';
        echo '</div>';
    }
}

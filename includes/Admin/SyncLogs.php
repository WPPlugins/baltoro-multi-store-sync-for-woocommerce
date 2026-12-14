<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Registers the Sync Logs admin page and renders the table.
 */
class SyncLogs
{

    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('admin_menu', array($this, 'add_logs_page'));
    }

    /**
     * Add the Logs page under WooCommerce.
     */
    public function add_logs_page()
    {
        $node_type = \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary');
        $parent_slug = ('primary' === $node_type) ? 'baltmu-dashboard' : 'baltmu-settings';

        add_submenu_page(
            $parent_slug,
            __('Synchronization Logs', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Sync Logs', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            'baltmu-logs',
            array($this, 'render_logs_page')
        );
    }

    /**
     * Render the logs page.
     */
    public function render_logs_page()
    {
        $table = new SyncLogsTable();
        $table->prepare_items();
        ?>
        <div class="wrap baltmu-logs-page">
            <h1 class="wp-heading-inline">
                <?php esc_html_e('Baltoro Synchronization Logs', 'baltoro-multi-store-sync-for-woocommerce'); ?>
            </h1>
            <p>
                <?php esc_html_e('Historical record of synchronization events across your connected network.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                <?php
                $baltmu_days = max(1, (int) apply_filters('baltmu_log_retention_days', \Baltmu\Jobs\LogPruner::DEFAULT_LOG_DAYS));
                echo esc_html(sprintf(
                    /* translators: %d: number of days */
                    _n('Entries are kept for %d day.', 'Entries are kept for %d days.', $baltmu_days, 'baltoro-multi-store-sync-for-woocommerce'),
                    $baltmu_days
                ));
                ?>
            </p>
            <?php ProUpgrade::hint(__('Keep up to a year of sync history, with the full data of every sync, in Baltoro MultiSync Pro.', 'baltoro-multi-store-sync-for-woocommerce')); ?>

            <form id="baltmu-logs-filter" method="post">
                <input type="hidden" name="page" value="baltmu-logs" />
                <?php
                $table->display();
                ?>
            </form>

        </div>
        <?php
    }
}

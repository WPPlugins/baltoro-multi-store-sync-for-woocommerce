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
        <div class="wrap baltmu-wrap baltmu-logs-page">
            <?php
            $baltmu_days = max(1, (int) apply_filters('baltmu_log_retention_days', \Baltmu\Jobs\LogPruner::DEFAULT_LOG_DAYS));
            UI::header(
                __('Sync logs', 'baltoro-multi-store-sync-for-woocommerce'),
                sprintf(
                    /* translators: %d: number of days */
                    _n('Every sync sent or received by this store. Entries are kept for %d day.', 'Every sync sent or received by this store. Entries are kept for %d days.', $baltmu_days, 'baltoro-multi-store-sync-for-woocommerce'),
                    $baltmu_days
                )
            );
            ?>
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

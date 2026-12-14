<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Renders the primary Dashboard for the Baltoro MultiSync network.
 */
class Dashboard
{

    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('admin_menu', array($this, 'add_dashboard_page'));
    }

    /**
     * Add the Dashboard page under WooCommerce.
     */
    public function add_dashboard_page()
    {
        // Only display on the Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        add_menu_page(
            __('Baltoro Dashboard', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Baltoro MultiSync', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            'baltmu-dashboard',
            array($this, 'render_dashboard'),
            'dashicons-update',
            56
        );

        add_submenu_page(
            'baltmu-dashboard',
            __('Network Dashboard', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Dashboard', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            'baltmu-dashboard',
            array($this, 'render_dashboard')
        );
    }

    /**
     * Render the network dashboard page.
     */
    public function render_dashboard()
    {
        global $wpdb;

        // Try to get cached dashboard data
        $cache_key = 'baltmu_main_dashboard_data';
        $dashboard_data = get_transient($cache_key);

        if (false === $dashboard_data) {
            $table_sites = $wpdb->prefix . 'baltmu_sites';
            $table_dlq = $wpdb->prefix . 'baltmu_dead_letter';
            $table_logs = $wpdb->prefix . 'baltmu_sync_logs';
            $table_sites_join = $wpdb->prefix . 'baltmu_sites';

            // 1. Get Node Stats
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $active_sites = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i WHERE status = 'active'", $table_sites));

            // 2. Get Queue Stats
            $pending_actions = 0;
            $failed_actions = 0;
            if (class_exists('ActionScheduler_DBStore')) {
                $table_actions = $wpdb->prefix . 'actionscheduler_actions';
                $wpdb->hide_errors();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $pending_actions = $wpdb->get_var($wpdb->prepare("SELECT COUNT(action_id) FROM %i WHERE status = %s AND hook LIKE %s", $table_actions, 'pending', 'baltmu_%'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $failed_actions = $wpdb->get_var($wpdb->prepare("SELECT COUNT(action_id) FROM %i WHERE status = %s AND hook LIKE %s", $table_actions, 'failed', 'baltmu_%'));
                $wpdb->show_errors();
            }

            // 3. Get DLQ Stats
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $dlq_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", $table_dlq));

            // 4. Get Recent Sync Logs
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $recent_logs = $wpdb->get_results($wpdb->prepare(
                "SELECT l.*, s.nickname, s.url FROM %i l LEFT JOIN %i s ON l.target_site_id = s.id ORDER BY l.created_at DESC LIMIT 5",
                $table_logs,
                $table_sites_join
            ));

            $dashboard_data = array(
                'active_sites'    => $active_sites,
                'pending_actions' => $pending_actions,
                'failed_actions'  => $failed_actions,
                'dlq_count'       => $dlq_count,
                'recent_logs'     => $recent_logs
            );

            // Cache for 60 seconds
            set_transient($cache_key, $dashboard_data, 60);
        }

        $dashboard_data  = is_array($dashboard_data) ? $dashboard_data : array();
        $active_sites    = isset($dashboard_data['active_sites']) ? (int) $dashboard_data['active_sites'] : 0;
        $pending_actions = isset($dashboard_data['pending_actions']) ? (int) $dashboard_data['pending_actions'] : 0;
        $failed_actions  = isset($dashboard_data['failed_actions']) ? (int) $dashboard_data['failed_actions'] : 0;
        $dlq_count       = isset($dashboard_data['dlq_count']) ? (int) $dashboard_data['dlq_count'] : 0;
        $recent_logs     = (isset($dashboard_data['recent_logs']) && is_array($dashboard_data['recent_logs'])) ? $dashboard_data['recent_logs'] : array();

        ?>
        <div class="wrap">
            <h1>
                <?php esc_html_e('Baltoro MultiSync Network Dashboard', 'baltoro-multi-store-sync-for-woocommerce'); ?> <span
                    style="font-size: 16px; font-weight: normal; color: #646970; vertical-align: middle;">v<?php echo esc_html(BALTMU_VERSION); ?></span>
            </h1>
            <p class="description">
                <?php esc_html_e('Overview of your Baltoro MultiSync operations.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
            </p>

            <div style="display: flex; gap: 20px; margin-top: 20px;">
                <!-- Stat Block 1 -->
                <div
                    style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; box-shadow: 0 1px 1px rgba(0,0,0,.04); min-width: 250px;">
                    <h3 style="margin-top:0;">
                        <?php esc_html_e('Active Nodes', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </h3>
                    <p style="font-size: 36px; margin: 0; font-weight: 600; color: #2271b1;">
                        <?php echo esc_html($active_sites ?: 0); ?>
                    </p>
                    <p style="margin-bottom:0;"><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-sites')); ?>">
                            <?php esc_html_e('Manage Connections', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </a></p>
                </div>

                <!-- Stat Block 2 -->
                <div
                    style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; box-shadow: 0 1px 1px rgba(0,0,0,.04); min-width: 250px;">
                    <h3 style="margin-top:0;">
                        <?php esc_html_e('Queue Health', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </h3>
                    <p style="font-size: 36px; margin: 0; font-weight: 600; color: #d63638;">
                        <?php echo esc_html($failed_actions ?: 0); ?> <span
                            style="font-size: 16px; font-weight: normal; color: #50575e;">
                            <?php esc_html_e('failed jobs', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </span>
                    </p>
                    <p style="margin-bottom:0; color: #646970;">
                        <?php echo esc_html($pending_actions ?: 0); ?>
                        <?php esc_html_e('background jobs pending delivery.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </p>
                </div>

                <!-- Stat Block 3 -->
                <div
                    style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; box-shadow: 0 1px 1px rgba(0,0,0,.04); min-width: 250px;">
                    <h3 style="margin-top:0;">
                        <?php esc_html_e('Dead Letter Queue', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </h3>
                    <p style="font-size: 36px; margin: 0; font-weight: 600; color: #8a2424;">
                        <?php echo esc_html($dlq_count ?: 0); ?> <span
                            style="font-size: 16px; font-weight: normal; color: #50575e;">
                            <?php esc_html_e('permanently failed payloads', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </span>
                    </p>
                    <p style="margin-bottom:0;"><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-dlq')); ?>">
                            <?php esc_html_e('Review Dropped Payloads', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </a></p>
                </div>

                <!-- Stat Block 4: Support -->
                <div
                    style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; box-shadow: 0 1px 1px rgba(0,0,0,.04); min-width: 250px;">
                    <h3 style="margin-top:0;">
                        <?php esc_html_e('Support', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </h3>
                    <p style="font-size: 14px; margin: 0; color: #50575e; line-height: 1.4;">
                        <?php esc_html_e('Need assistance or want to report an issue? We are here to help.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </p>
                    <p style="margin-bottom:0; margin-top: 15px;"><a href="<?php echo esc_url( 'https://wordpress.org/support/plugin/baltoro-multi-store-sync-for-woocommerce/' ); ?>" target="_blank"
                            class="button">
                            <?php esc_html_e('Contact Support', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </a></p>
                </div>
            </div>

            <hr style="margin: 30px 0;">

            <h2>
                <?php esc_html_e('Recent Activity Logs', 'baltoro-multi-store-sync-for-woocommerce'); ?>
            </h2>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>
                            <?php esc_html_e('Date', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </th>
                        <th>
                            <?php esc_html_e('Event', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </th>
                        <th>
                            <?php esc_html_e('Target Site', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </th>
                        <th>
                            <?php esc_html_e('Status', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recent_logs)): ?>
                        <tr>
                            <td colspan="4">
                                <?php esc_html_e('No recent sync events logged.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($recent_logs as $log): ?>
                            <tr>
                                <td>
                                    <?php echo esc_html($log->created_at); ?>
                                </td>
                                <td><strong>
                                        <?php echo esc_html($log->event_type); ?>
                                    </strong></td>
                                <td>
                                    <?php
                                    if (!empty($log->nickname)) {
                                        echo '<strong>' . esc_html($log->nickname) . '</strong>';
                                    } elseif (!empty($log->url)) {
                                        echo '<code>' . esc_html($log->url) . '</code>';
                                    } else {
                                        echo '<code>' . esc_html(sprintf(/* translators: %s: site ID */ __('ID: %s', 'baltoro-multi-store-sync-for-woocommerce'), $log->target_site_id)) . '</code>';
                                    }
                                    ?>
                                </td>
                                <td>
                                    <?php if ('success' === $log->status): ?>
                                        <span style="color: green;">
                                            <?php esc_html_e('Success', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color: red;">
                                            <?php echo esc_html($log->status); ?>
                                        </span>
                                        <br><small>
                                            <?php echo esc_html($log->error_message); ?>
                                        </small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-logs')); ?>" class="button">
                    <?php esc_html_e('View All Logs', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </a></p>
        </div>
        <?php
    }
}

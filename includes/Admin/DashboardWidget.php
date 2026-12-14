<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Registers and renders the baltoro-multisync Status dashboard widget.
 */
class DashboardWidget
{

    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('wp_dashboard_setup', array($this, 'register_widget'));
    }

    /**
     * Register the dashboard widget.
     */
    public function register_widget()
    {
        // Only show to users who can manage WooCommerce
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        wp_add_dashboard_widget(
            'baltmu_status_widget',
            __('Baltoro MultiSync Status', 'baltoro-multi-store-sync-for-woocommerce'),
            array($this, 'render_widget')
        );
    }

    /**
     * Render the widget content.
     */
    public function render_widget()
    {
        global $wpdb;

        $node_type = get_option('baltmu_node_type', 'secondary');
        $is_primary = 'primary' === $node_type;

        // Try to get cached metrics from transients
        $cache_key = 'baltmu_dashboard_metrics_' . ($is_primary ? 'primary' : 'secondary');
        $metrics = get_transient($cache_key);

        if (false === $metrics) {
            $table_sites = $wpdb->prefix . 'baltmu_sites';
            $table_logs = $wpdb->prefix . 'baltmu_sync_logs';
            $yesterday = gmdate('Y-m-d H:i:s', strtotime('-24 hours'));
            $seven_days_ago = gmdate('Y-m-d 00:00:00', strtotime('-6 days'));

            // 1. Connection Stats
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $active_connections = $is_primary ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i WHERE status = 'active'", $table_sites)) : 0;

            // 2. Queue Health
            $pending_jobs = 0;
            $failed_jobs = 0;
            if (class_exists('ActionScheduler_DBStore')) {
                $table_actions = $wpdb->prefix . 'actionscheduler_actions';
                $wpdb->hide_errors();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $pending_jobs = $wpdb->get_var($wpdb->prepare("SELECT COUNT(action_id) FROM %i WHERE status = %s AND hook LIKE %s", $table_actions, 'pending', 'baltmu_%'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $failed_jobs = $wpdb->get_var($wpdb->prepare("SELECT COUNT(action_id) FROM %i WHERE status = %s AND hook LIKE %s", $table_actions, 'failed', 'baltmu_%'));
                $wpdb->show_errors();
            }

            // 3. Activity Metrics (Last 24 Hours)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $total_24h = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i WHERE status = 'success' AND created_at >= %s", $table_logs, $yesterday));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $orders_24h = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i WHERE status = 'success' AND event_type = %s AND created_at >= %s", $table_logs, 'order_received', $yesterday));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $modifications_24h = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i WHERE status = 'success' AND (event_type = 'inventory_broadcast' OR event_type = 'product_broadcast') AND created_at >= %s", $table_logs, $yesterday));

            // 4. 7-Day Trend Data
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $daily_stats = $wpdb->get_results($wpdb->prepare(
                "SELECT DATE(created_at) as log_date, COUNT(id) as total, SUM(CASE WHEN event_type = 'order_received' THEN 1 ELSE 0 END) as orders, SUM(CASE WHEN (event_type = 'inventory_broadcast' OR event_type = 'product_broadcast') THEN 1 ELSE 0 END) as mods
                 FROM %i WHERE status = 'success' AND created_at >= %s GROUP BY log_date ORDER BY log_date ASC",
                $table_logs,
                $seven_days_ago
            ), OBJECT_K);

            $metrics = array(
                'active_connections' => $active_connections,
                'pending_jobs' => $pending_jobs,
                'failed_jobs' => $failed_jobs,
                'total_24h' => $total_24h,
                'orders_24h' => $orders_24h,
                'modifications_24h' => $modifications_24h,
                'daily_stats' => $daily_stats
            );

            // Cache for 5 minutes
            set_transient($cache_key, $metrics, 5 * MINUTE_IN_SECONDS);
        }

        $active_connections = $metrics['active_connections'];
        $pending_jobs       = $metrics['pending_jobs'];
        $failed_jobs        = $metrics['failed_jobs'];
        $total_24h          = $metrics['total_24h'];
        $orders_24h         = $metrics['orders_24h'];
        $modifications_24h  = $metrics['modifications_24h'];
        $daily_stats        = $metrics['daily_stats'];

        // Fill in gaps for the last 7 days
        $datasets = array(
            'total' => array(),
            'orders' => array(),
            'mods' => array()
        );
        for ($i = 6; $i >= 0; $i--) {
            $date = gmdate('Y-m-d', strtotime("-$i days"));
            $datasets['total'][] = isset($daily_stats[$date]) ? (int) $daily_stats[$date]->total : 0;
            $datasets['orders'][] = isset($daily_stats[$date]) ? (int) $daily_stats[$date]->orders : 0;
            $datasets['mods'][] = isset($daily_stats[$date]) ? (int) $daily_stats[$date]->mods : 0;
        }

        ?>
        <div class="baltmu-widget-content">
            <div style="margin-bottom: 15px;">
                <span class="dashicons dashicons-networking" style="color: #2271b1; margin-right: 5px;"></span>
                <strong><?php esc_html_e('Node Identity:', 'baltoro-multi-store-sync-for-woocommerce'); ?></strong>
                <span class="tag" style="background: #f0f0f1; padding: 2px 8px; border-radius: 3px; font-weight: 500;">
                    <?php echo $is_primary ? esc_html__('Primary Hub', 'baltoro-multi-store-sync-for-woocommerce') : esc_html__('Secondary Node', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </span>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 15px;">
                <div style="background: #f6f7f7; padding: 10px; border-radius: 4px; border: 1px solid #dcdcde; overflow: hidden;">
                    <?php if ($is_primary) : ?>
                        <div style="font-size: 11px; color: #646970; text-transform: uppercase;"><?php esc_html_e('Connections', 'baltoro-multi-store-sync-for-woocommerce'); ?></div>
                        <div style="font-size: 20px; font-weight: 600; color: #1d2327;"><?php echo esc_html($active_connections); ?></div>
                    <?php else : 
                        $primary_name = \Baltmu\Utils\Cache::get_option('baltmu_primary_nickname');
                        if (empty($primary_name)) {
                            $primary_url = \Baltmu\Utils\Cache::get_option('baltmu_primary_url');
                            if ($primary_url) {
                                $primary_name = wp_parse_url($primary_url, PHP_URL_HOST);
                            }
                        }
                    ?>
                        <div style="font-size: 11px; color: #646970; text-transform: uppercase;"><?php esc_html_e('Primary Hub', 'baltoro-multi-store-sync-for-woocommerce'); ?></div>
                        <div style="font-size: 15px; font-weight: 600; color: #1d2327; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?php echo esc_attr($primary_name); ?>">
                            <?php echo $primary_name ? esc_html($primary_name) : esc_html__('Disconnected', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div style="background: #f6f7f7; padding: 10px; border-radius: 4px; border: 1px solid #dcdcde;">
                    <div style="font-size: 11px; color: #646970; text-transform: uppercase;"><?php esc_html_e('Health', 'baltoro-multi-store-sync-for-woocommerce'); ?></div>
                    <div style="font-size: 20px; font-weight: 600; color: <?php echo $failed_jobs > 0 ? '#d63638' : '#00a32a'; ?>;">
                        <?php echo $failed_jobs > 0 ? esc_html($failed_jobs) . ' ' . esc_html__('Errors', 'baltoro-multi-store-sync-for-woocommerce') : esc_html__('Healthy', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </div>
                </div>
            </div>

            <!-- 7-Day Activity Graph -->
            <div style="margin-bottom: 15px;">
                <h4 style="margin: 0 0 10px 0; font-size: 13px; color: #1d2327;"><?php esc_html_e('7-Day Network Trends', 'baltoro-multi-store-sync-for-woocommerce'); ?></h4>
                <div style="background: #fbfbfb; border: 1px solid #dcdcde; border-radius: 4px; padding: 15px 10px 5px 10px; height: 80px; position: relative;">
                    <?php $this->render_multi_sparkline($datasets); ?>
                    <div style="display: flex; justify-content: space-between; font-size: 10px; color: #646970; margin-top: 5px;">
                        <span><?php echo esc_html(gmdate('M d', strtotime('-6 days'))); ?></span>
                        <div style="display: flex; gap: 8px;">
                            <span style="display: flex; align-items: center; gap: 2px;"><i style="width: 8px; height: 8px; background: #2271b1; display: inline-block; border-radius: 50%;"></i> <?php esc_html_e('Events', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                            <span style="display: flex; align-items: center; gap: 2px;"><i style="width: 8px; height: 8px; background: #00a32a; display: inline-block; border-radius: 50%;"></i> <?php esc_html_e('Orders', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                            <span style="display: flex; align-items: center; gap: 2px;"><i style="width: 8px; height: 8px; background: #f56e28; display: inline-block; border-radius: 50%;"></i> <?php esc_html_e('Updates', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                        </div>
                        <span><?php echo esc_html(gmdate('M d')); ?></span>
                    </div>
                </div>
            </div>

            <div style="border-top: 1px solid #dcdcde; padding-top: 15px; margin-bottom: 15px;">
                <h4 style="margin: 0 0 10px 0; font-size: 13px; color: #1d2327;"><?php esc_html_e('24h Network Summary', 'baltoro-multi-store-sync-for-woocommerce'); ?></h4>
                <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
                    <span style="color: #646970;"><?php esc_html_e('Total Sync Events:', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                    <span style="font-weight: 600;"><?php echo esc_html($total_24h ?: 0); ?></span>
                </div>
                <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
                    <span style="color: #646970;"><?php esc_html_e('Network Orders:', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                    <span style="font-weight: 600;"><?php echo esc_html($orders_24h ?: 0); ?></span>
                </div>
                <div style="display: flex; justify-content: space-between;">
                    <span style="color: #646970;"><?php esc_html_e('Product Updates:', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                    <span style="font-weight: 600;"><?php echo esc_html($modifications_24h ?: 0); ?></span>
                </div>
            </div>

            <div style="background: #f0f6fc; padding: 10px; border-radius: 4px; font-size: 12px;">
                <?php if ($is_primary) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-dashboard')); ?>" style="text-decoration: none;">
                    <span class="dashicons dashicons-dashboard" style="font-size: 16px; margin-right: 2px;"></span> <?php esc_html_e('Open MultiSync Dashboard', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </a>
                <?php else : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-settings')); ?>" style="text-decoration: none;">
                    <span class="dashicons dashicons-admin-settings" style="font-size: 16px; margin-right: 2px;"></span> <?php esc_html_e('Open MultiSync Settings', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </a>
                <?php endif; ?>
                <span style="margin: 0 5px; color: #c3c4c7;">|</span>
                <a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-logs')); ?>" style="text-decoration: none;">
                    <?php esc_html_e('View Logs', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </a>
            </div>
        </div>
        <?php
    }

    /**
     * Render an SVG sparkline with multiple datasets (Total, Orders, Mods).
     */
    private function render_multi_sparkline($datasets)
    {
        $all_values = array_merge($datasets['total'], $datasets['orders'], $datasets['mods']);
        $max = max($all_values) ?: 1;
        $width = 280;
        $height = 60;
        $step = $width / 6;

        $configs = array(
            'total' => array('color' => '#2271b1', 'label' => __('Sync Events', 'baltoro-multi-store-sync-for-woocommerce')),
            'orders' => array('color' => '#00a32a', 'label' => __('Network Orders', 'baltoro-multi-store-sync-for-woocommerce')),
            'mods' => array('color' => '#f56e28', 'label' => __('Product Updates', 'baltoro-multi-store-sync-for-woocommerce')),
        );

        ?>
        <svg width="100%" height="60" viewBox="0 0 <?php echo absint($width); ?> <?php echo absint($height); ?>" preserveAspectRatio="none" style="overflow: visible;">
            <?php foreach ($configs as $key => $conf) : 
                $data = $datasets[$key];
                $points = array();
                $x = 0;
                foreach ($data as $val) {
                    $y = $height - (($val / $max) * $height);
                    $points[] = "$x,$y";
                    $x += $step;
                }
                $polyline = implode(' ', $points);
            ?>
                <polyline points="<?php echo esc_attr($polyline); ?>" fill="none" stroke="<?php echo esc_attr($conf['color']); ?>" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
                <?php 
                $x = 0;
                foreach ($data as $val) : 
                    $y = $height - (($val / $max) * $height);
                ?>
                    <circle cx="<?php echo esc_attr($x); ?>" cy="<?php echo esc_attr($y); ?>" r="2.5" fill="<?php echo esc_attr($conf['color']); ?>" stroke="#fff" stroke-width="1">
                        <title><?php echo esc_attr($conf['label'] . ': ' . $val); ?></title>
                    </circle>
                <?php 
                    $x += $step;
                endforeach; 
                ?>
            <?php endforeach; ?>
        </svg>
        <?php
    }
}

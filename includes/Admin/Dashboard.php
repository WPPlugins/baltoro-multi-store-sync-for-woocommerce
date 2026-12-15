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

        $has_trouble = ($failed_actions > 0 || $dlq_count > 0);
        ?>
        <div class="wrap baltmu-wrap">
            <?php
            UI::header(
                __('Network dashboard', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Products, stock and orders across your connected stores.', 'baltoro-multi-store-sync-for-woocommerce')
            );
            ?>

            <div class="baltmu-card baltmu-card--flush">
                <div class="baltmu-stats">
                    <div class="baltmu-stat">
                        <div class="baltmu-stat__label"><?php esc_html_e('Connected stores', 'baltoro-multi-store-sync-for-woocommerce'); ?></div>
                        <div class="baltmu-stat__value"><?php echo esc_html(number_format_i18n($active_sites)); ?></div>
                        <p class="baltmu-stat__meta"><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-sites')); ?>"><?php esc_html_e('Manage connections', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></p>
                    </div>
                    <div class="baltmu-stat">
                        <div class="baltmu-stat__label">
                            <?php esc_html_e('Background jobs', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                            <?php
                            if ($failed_actions > 0) {
                                /* translators: %s: number of failed background jobs. */
                                UI::pill('danger', sprintf(_n('%s failed', '%s failed', $failed_actions, 'baltoro-multi-store-sync-for-woocommerce'), number_format_i18n($failed_actions)));
                            }
                            ?>
                        </div>
                        <div class="baltmu-stat__value"><?php echo esc_html(number_format_i18n($pending_actions)); ?></div>
                        <p class="baltmu-stat__meta"><?php echo esc_html(_n('Waiting to be sent', 'Waiting to be sent', $pending_actions, 'baltoro-multi-store-sync-for-woocommerce')); ?></p>
                    </div>
                    <div class="baltmu-stat">
                        <div class="baltmu-stat__label"><?php esc_html_e('Failed jobs queue', 'baltoro-multi-store-sync-for-woocommerce'); ?></div>
                        <div class="baltmu-stat__value<?php echo $dlq_count > 0 ? ' is-danger' : ''; ?>"><?php echo esc_html(number_format_i18n($dlq_count)); ?></div>
                        <p class="baltmu-stat__meta">
                            <?php if ($dlq_count > 0) : ?>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-dlq')); ?>"><?php esc_html_e('Review and retry', 'baltoro-multi-store-sync-for-woocommerce'); ?></a>
                            <?php else : ?>
                                <?php esc_html_e('Nothing needs attention', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
            </div>

            <div class="baltmu-grid">
                <div class="baltmu-card baltmu-card--flush">
                    <div class="baltmu-card__head">
                        <div>
                            <h2 class="baltmu-card__title"><?php esc_html_e('Recent activity', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
                            <p class="baltmu-card__desc"><?php esc_html_e('The last five sync events sent or received by this store.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                        </div>
                        <?php if ($has_trouble) : ?>
                            <?php UI::pill('warning', __('Needs attention', 'baltoro-multi-store-sync-for-woocommerce')); ?>
                        <?php elseif ($active_sites > 0) : ?>
                            <?php UI::pill('success', __('Healthy', 'baltoro-multi-store-sync-for-woocommerce')); ?>
                        <?php endif; ?>
                    </div>
                    <table class="wp-list-table widefat fixed">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Event', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                                <th scope="col"><?php esc_html_e('Store', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                                <th scope="col"><?php esc_html_e('Status', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                                <th scope="col"><?php esc_html_e('Date', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recent_logs)) : ?>
                                <tr>
                                    <td colspan="4" class="baltmu-empty">
                                        <strong><?php esc_html_e('No sync activity yet', 'baltoro-multi-store-sync-for-woocommerce'); ?></strong>
                                        <?php esc_html_e('Product, stock and order syncs appear here as soon as they run.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                    </td>
                                </tr>
                            <?php else : ?>
                                <?php foreach ($recent_logs as $log) : ?>
                                    <tr>
                                        <td><strong><?php echo esc_html(UI::event_label($log->event_type)); ?></strong></td>
                                        <td>
                                            <?php
                                            if (!empty($log->nickname)) {
                                                echo esc_html($log->nickname);
                                            } elseif (!empty($log->url)) {
                                                echo esc_html((string) wp_parse_url($log->url, PHP_URL_HOST));
                                            } elseif (!empty($log->target_site_id)) {
                                                /* translators: %s: site ID */
                                                echo esc_html(sprintf(__('Store #%s', 'baltoro-multi-store-sync-for-woocommerce'), $log->target_site_id));
                                            } else {
                                                echo '<span class="baltmu-muted">&mdash;</span>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <?php
                                            if ('success' === $log->status) {
                                                UI::pill('success', __('Success', 'baltoro-multi-store-sync-for-woocommerce'));
                                            } elseif ('skipped' === $log->status) {
                                                UI::pill('warning', __('Skipped', 'baltoro-multi-store-sync-for-woocommerce'));
                                            } else {
                                                UI::pill('danger', ucfirst((string) $log->status));
                                                if (!empty($log->error_message)) {
                                                    echo '<br><small>' . esc_html($log->error_message) . '</small>';
                                                }
                                            }
                                            ?>
                                        </td>
                                        <td class="baltmu-muted"><?php echo esc_html($log->created_at); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    <div class="baltmu-card__foot">
                        <a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-logs')); ?>" class="button"><?php esc_html_e('View all sync logs', 'baltoro-multi-store-sync-for-woocommerce'); ?></a>
                    </div>
                </div>

                <div class="baltmu-stack">
                    <?php if (0 === $active_sites) : ?>
                        <div class="baltmu-card">
                            <h2 class="baltmu-card__title"><?php esc_html_e('Connect your first store', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
                            <p class="baltmu-card__desc"><?php esc_html_e('Create a one-time connection key here, then paste it on the Secondary store. Products and stock start syncing straight away.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                            <p class="baltmu-card__action"><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=baltmu-sites')); ?>"><?php esc_html_e('Create connection key', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></p>
                        </div>
                    <?php endif; ?>

                    <div class="baltmu-card">
                        <h2 class="baltmu-card__title"><?php esc_html_e('Shortcuts', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
                        <ul class="baltmu-links baltmu-links--card">
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-sites')); ?>"><span class="dashicons dashicons-networking" aria-hidden="true"></span><?php esc_html_e('Connections', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></li>
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-logs')); ?>"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e('Sync logs', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></li>
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-dlq')); ?>"><span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e('Failed jobs', 'baltoro-multi-store-sync-for-woocommerce'); ?><?php if ($dlq_count > 0) { echo '<span class="baltmu-links__count">'; UI::pill('danger', number_format_i18n($dlq_count)); echo '</span>'; } ?></a></li>
                            <li><a href="<?php echo esc_url(admin_url('admin.php?page=baltmu-settings')); ?>"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e('Settings', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></li>
                            <li><a href="<?php echo esc_url('https://wordpress.org/support/plugin/baltoro-multi-store-sync-for-woocommerce/'); ?>" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-sos" aria-hidden="true"></span><?php esc_html_e('Get support', 'baltoro-multi-store-sync-for-woocommerce'); ?><span class="screen-reader-text"><?php esc_html_e('(opens in a new tab)', 'baltoro-multi-store-sync-for-woocommerce'); ?></span></a></li>
                        </ul>
                    </div>

                    <?php ProUpgrade::sidebar_card(); ?>
                </div>
            </div>
        </div>
        <?php
    }
}

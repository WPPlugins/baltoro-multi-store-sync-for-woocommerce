<?php
/**
 * Baltoro MultiSync uninstall routine.
 *
 * Runs only when the plugin is deleted from the Plugins screen. Drops the
 * plugin's custom tables and removes every option and transient it created.
 * Order and product meta written by the plugin (e.g. order origin markers)
 * is intentionally left in place, because it is part of the store's records.
 */

if (!defined('ABSPATH')) {
    exit;
}

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Removes the plugin's data from the current site.
 */
function baltmu_uninstall_site()
{
    global $wpdb;

    // Tables created by includes/Database/Activator.php.
    $tables = array(
        'baltmu_sites',
        'baltmu_sync_logs',
        'baltmu_product_overrides',
        'baltmu_dead_letter',
        'baltmu_request_guard',
    );

    foreach ($tables as $table) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table));
    }

    // Options used by the plugin.
    $options = array(
        'baltmu_node_type',
        'baltmu_site_id',
        'baltmu_primary_url',
        'baltmu_primary_site_id',
        'baltmu_primary_api_secret',
        'baltmu_primary_nickname',
        'baltmu_invite_index',
        'baltmu_db_version',
    );

    foreach ($options as $option) {
        delete_option($option);
    }

    // Catch any remaining baltmu_ options and transients (e.g. rate-limit and cache transients).
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('baltmu_') . '%',
            $wpdb->esc_like('_transient_baltmu_') . '%',
            $wpdb->esc_like('_transient_timeout_baltmu_') . '%'
        )
    );

    // Per-user data: the old Global Inventory screen option and the dismissed Pro notice.
    delete_metadata('user', 0, 'baltmu_inventory_per_page', '', true);
    delete_metadata('user', 0, 'baltmu_pro_notice_dismissed', '', true);

    if (function_exists('as_unschedule_all_actions')) {
        // Daily log clean-up, then every other queued sync job of the plugin.
        as_unschedule_all_actions('baltmu_prune_logs', array(), 'baltmu_sync');
        as_unschedule_all_actions('', array(), 'baltmu_sync');
    }
}

if (is_multisite()) {
    $baltmu_site_ids = get_sites(array('fields' => 'ids', 'number' => 0));
    foreach ($baltmu_site_ids as $baltmu_site_id) {
        switch_to_blog($baltmu_site_id);
        baltmu_uninstall_site();
        restore_current_blog();
    }
} else {
    baltmu_uninstall_site();
}

if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
    wp_cache_flush_group('baltoro-multisync');
}

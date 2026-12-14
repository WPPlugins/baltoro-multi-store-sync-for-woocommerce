<?php

/**
 * Plugin Name:       Baltoro Multi-Store Sync for WooCommerce
 * Description:       Sync products, inventory stock levels and orders between multiple independent WooCommerce stores.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * Requires Plugins: woocommerce
 * Author:            BaltoroTech
 * License:           GPL-3.0+
 * Text Domain:       baltoro-multi-store-sync-for-woocommerce
 */

// If this file is called directly, abort.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Currently plugin version.
 */
define('BALTMU_VERSION', '1.0.0');

/**
 * Main plugin file path.
 */
define('BALTMU_PLUGIN_FILE', __FILE__);

/**
 * Main plugin directory path.
 */
define('BALTMU_PLUGIN_DIR', plugin_dir_path(__FILE__));

/**
 * Main plugin directory URL.
 */
define('BALTMU_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * PSR-4 autoloader: Baltmu\Foo\Bar is loaded from includes/Foo/Bar.php.
 */
spl_autoload_register(
    function ($class) {
        $prefix = 'Baltmu\\';
        if (0 !== strncmp($class, $prefix, strlen($prefix))) {
            return;
        }

        $relative = substr($class, strlen($prefix));

        // Only plain namespace segments: no path separators, dots or other characters.
        if ('' === $relative || !preg_match('/^[A-Za-z0-9_]+(\\\\[A-Za-z0-9_]+)*$/', $relative)) {
            return;
        }

        $file = BALTMU_PLUGIN_DIR . 'includes/' . str_replace('\\', '/', $relative) . '.php';
        if (is_readable($file)) {
            require_once $file;
        }
    }
);

/**
 * Declare High-Performance Order Storage (custom_order_tables) compatibility.
 */
add_action('before_woocommerce_init', function () {
    if (class_exists('Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/**
 * The code that runs during plugin activation.
 */
function baltmu_activate()
{
    require_once BALTMU_PLUGIN_DIR . 'includes/Database/Activator.php';
    \Baltmu\Database\Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 *
 * Clears scheduled background work. Data is kept; it is only removed by uninstall.php.
 */
function baltmu_deactivate()
{
    \Baltmu\Jobs\LogPruner::unschedule();

    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('', array(), 'baltmu_sync');
    }
}

register_activation_hook(__FILE__, 'baltmu_activate');
register_deactivation_hook(__FILE__, 'baltmu_deactivate');

/**
 * Begins execution of the plugin.
 */
function baltmu_run()
{
    // Check for WooCommerce dependency
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            if (!current_user_can('activate_plugins')) {
                return;
            }
            echo '<div class="notice notice-error"><p><strong>' . esc_html__('Baltoro MultiSync', 'baltoro-multi-store-sync-for-woocommerce') . '</strong> ' . esc_html__('requires WooCommerce to be installed and active. The plugin has paused execution.', 'baltoro-multi-store-sync-for-woocommerce') . '</p></div>';
        });
        return;
    }
    // Create any table added since the installed version (updates do not re-run activation).
    \Baltmu\Database\Activator::maybe_upgrade();

    $plugin = \Baltmu\Core\Plugin::get_instance();
    $plugin->run();

    /**
     * Fires once Baltoro MultiSync has initialised all of its components.
     *
     * Add-ons should hook here to register their own functionality.
     *
     * @param \Baltmu\Core\Plugin $plugin The core plugin instance.
     */
    do_action('baltmu_loaded', $plugin);
}

/**
 * Suggests privacy policy text (Settings > Privacy > Policy Guide).
 */
function baltmu_add_privacy_policy_content()
{
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }

    $content = '<p>' . esc_html__('This store uses Baltoro MultiSync to keep products, stock levels and orders in sync between several online stores that are run by the same store owner.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>'
        . '<p>' . esc_html__('When you place an order, the order details are copied to the store owner\'s other connected stores so that stock can be managed in one place. This includes your name, billing and shipping addresses, email address, phone number, the products you ordered, order totals, the payment method name and the order status. Payment card details are not shared.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>'
        . '<p>' . esc_html__('This data is only sent to stores operated by the store owner, over the stores\' own web addresses, and is not sent to the plugin author or any other third party.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>';

    wp_add_privacy_policy_content(__('Baltoro MultiSync', 'baltoro-multi-store-sync-for-woocommerce'), wp_kses_post($content));
}
add_action('admin_init', 'baltmu_add_privacy_policy_content');

// Wait until plugins are loaded before launching
add_action('plugins_loaded', 'baltmu_run');

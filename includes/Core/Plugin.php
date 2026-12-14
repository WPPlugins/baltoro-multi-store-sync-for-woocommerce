<?php

namespace Baltmu\Core;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 */
class Plugin
{

    /**
     * The single instance of the class.
     *
     * @var Plugin
     */
    protected static $_instance = null;

    /**
     * Main Baltoro MultiSync Plugin Instance.
     *
     * Ensures only one instance of the plugin is loaded or can be loaded.
     *
     * @return Plugin - Main instance.
     */
    public static function get_instance()
    {
        if (is_null(self::$_instance)) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->load_dependencies();
        $this->define_admin_hooks();
        $this->define_public_hooks();
    }

    /**
     * Load the required dependencies for this plugin.
     */
    private function load_dependencies()
    {
        // Classes are loaded by the autoloader in baltoro-multisync.php.
    }

    /**
     * Register all of the hooks related to the admin area functionality.
     */
    private function define_admin_hooks()
    {
        // Phase 7: UI Additions
        // Dashboard MUST be initialized first to register the top-level 'Baltoro MultiSync' menu,
        // otherwise submenus will default to 404 physical file routes.
        $dashboard = new \Baltmu\Admin\Dashboard();
        $dashboard->init();

        $settings = new \Baltmu\Admin\Settings();
        $settings->init();

        $sites = new \Baltmu\Admin\Sites();
        $sites->init();

        $sync_logs = new \Baltmu\Admin\SyncLogs();
        $sync_logs->init();

        $product_metabox = new \Baltmu\Admin\ProductMetabox();
        $product_metabox->init();

        $order_ui = new \Baltmu\Admin\OrderUI();
        $order_ui->init();

        // Phase 8: UI Additions
        $reports_page = new \Baltmu\Admin\ReportsPage();
        $reports_page->init();

        // Phase 9: DLQ UI
        $dlq_page = new \Baltmu\Admin\DeadLetterQueue();
        $dlq_page->init();

        // Phase 10: Inventory Audit
        $inventory_audit = new \Baltmu\Admin\InventoryAudit();
        $inventory_audit->init();

        // Dashboard Widget
        $widget = new \Baltmu\Admin\DashboardWidget();
        $widget->init();
    }

    /**
     * Register all of the hooks related to the public-facing functionality
     * and background/sync processes.
     */
    private function define_public_hooks()
    {
        $api_router = new \Baltmu\API\Router();
        $api_router->init();

        // Phase 3: Inventory
        $inventory_broadcaster = new \Baltmu\Sync\Inventory\Broadcaster();
        $inventory_broadcaster->init();

        $inventory_receiver = new \Baltmu\Sync\Inventory\Receiver();
        $inventory_receiver->init();

        // Phase 4: Order
        $order_broadcaster = new \Baltmu\Sync\Order\Broadcaster();
        $order_broadcaster->init();

        $order_receiver = new \Baltmu\Sync\Order\Receiver();
        $order_receiver->init();

        $order_status_broadcaster = new \Baltmu\Sync\Order\StatusBroadcaster();
        $order_status_broadcaster->init();

        // Phase 5: Product
        $product_broadcaster = new \Baltmu\Sync\Product\Broadcaster();
        $product_broadcaster->init();

        $product_receiver = new \Baltmu\Sync\Product\Receiver();
        $product_receiver->init();

        // Phase 8: Reports Public Hooks (AJAX + Sec. Receiver)
        $sku_audit = new \Baltmu\Reports\SkuAudit();
        $sku_audit->init();

        $reports_receiver = new \Baltmu\Sync\Reports\Receiver();
        $reports_receiver->init();

        // Daily clean-up of old log and failed-job rows.
        $log_pruner = new \Baltmu\Jobs\LogPruner();
        $log_pruner->init();
    }

    /**
     * Execute the plugin.
     */
    public function run()
    {
        // Triggers the execution of the defined hooks/components.
    }
}



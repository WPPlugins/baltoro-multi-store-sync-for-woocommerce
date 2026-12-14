<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles the Global Inventory Audit screen.
 */
class InventoryAudit
{
    /**
     * @var GlobalInventoryTable
     */
    protected $list_table;

    /**
     * Admin page hook suffix.
     *
     * @var string
     */
    protected $hook_suffix = '';

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        add_action('admin_menu', array($this, 'add_audit_page'));
        add_filter('set-screen-option', array($this, 'save_screen_option'), 10, 3);
        add_action('wp_ajax_baltmu_force_sync_inventory', array($this, 'ajax_force_sync'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('admin_post_baltmu_refresh_inventory', array($this, 'handle_refresh'));
    }

    /**
     * Clears the cached network inventory and returns to the Global Inventory screen.
     */
    public function handle_refresh()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'baltoro-multi-store-sync-for-woocommerce'), '', array('response' => 403));
        }
        check_admin_referer('baltmu_refresh_inventory');

        \Baltmu\Reports\InventoryData::clear_cache();

        wp_safe_redirect(admin_url('admin.php?page=baltmu-inventory-audit'));
        exit;
    }

    /**
     * Enqueue the page script on the Global Inventory screen only.
     *
     * @param string $hook_suffix Current admin page hook.
     */
    public function enqueue_assets($hook_suffix)
    {
        if (empty($this->hook_suffix) || $hook_suffix !== $this->hook_suffix) {
            return;
        }

        wp_enqueue_script('baltmu-inventory-audit', BALTMU_PLUGIN_URL . 'assets/js/inventory-audit.js', array('jquery'), BALTMU_VERSION, true);
        wp_localize_script('baltmu-inventory-audit', 'baltmuAudit', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('baltmu_audit_nonce'),
            'i18n'    => array(
                'syncing'   => __('Syncing...', 'baltoro-multi-store-sync-for-woocommerce'),
                'scheduled' => __('Scheduled', 'baltoro-multi-store-sync-for-woocommerce'),
                'failed'    => __('Failed', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
        ));
    }

    /**
     * Add the menu page.
     */
    public function add_audit_page()
    {
        $hook = add_submenu_page(
            'baltmu-dashboard',
            __('Global Inventory', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Global Inventory', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            'baltmu-inventory-audit',
            array($this, 'render_page')
        );

        $this->hook_suffix = (string) $hook;
        add_action("load-$hook", array($this, 'add_screen_options'));
    }

    /**
     * Register screen options for pagination.
     */
    public function add_screen_options()
    {
        add_screen_option('per_page', array(
            'label'   => __('Items Per Page', 'baltoro-multi-store-sync-for-woocommerce'),
            'default' => 20,
            'option'  => 'baltmu_inventory_per_page'
        ));

        $this->list_table = new GlobalInventoryTable();
    }

    /**
     * Save the per-page screen option.
     */
    public function save_screen_option($status, $option, $value)
    {
        if ('baltmu_inventory_per_page' === $option) {
            return $value;
        }
        return $status;
    }

    /**
     * Render the table.
     */
    public function render_page()
    {
        $this->list_table->prepare_items();
        
        echo '<div class="wrap baltmu-inventory-audit">';
        echo '<h1 class="wp-heading-inline">' . esc_html__('Global Inventory Audit', 'baltoro-multi-store-sync-for-woocommerce') . '</h1>';
        echo '<div style="margin-top: 10px; font-weight: 500; color: #646970;">' . esc_html__('Primary Hub is the Source of Truth', 'baltoro-multi-store-sync-for-woocommerce') . '</div>';
        $refresh_url = wp_nonce_url(admin_url('admin-post.php?action=baltmu_refresh_inventory'), 'baltmu_refresh_inventory');
        echo ' <a href="' . esc_url($refresh_url) . '" class="page-title-action">' . esc_html__('Refresh', 'baltoro-multi-store-sync-for-woocommerce') . '</a>';
        echo '<hr class="wp-header-end">';

        $fetched_at = \Baltmu\Reports\InventoryData::get_last_fetched();
        if ($fetched_at) {
            echo '<p class="description">' . esc_html(
                sprintf(
                    /* translators: %s: human-readable time difference, e.g. "3 mins". */
                    __('Stock levels from Secondary stores were fetched %s ago and are cached for 5 minutes. Click Refresh to fetch them again.', 'baltoro-multi-store-sync-for-woocommerce'),
                    human_time_diff($fetched_at, time())
                )
            ) . '</p>';
        }

        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="baltmu-inventory-audit" />';
        $this->list_table->views();
        $this->list_table->display();
        echo '</form>';
        echo '</div>';
        
    }

    /**
     * AJAX Force Sync handler.
     */
    public function ajax_force_sync()
    {
        check_ajax_referer('baltmu_audit_nonce');
        
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'baltoro-multi-store-sync-for-woocommerce')), 403);
        }

        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        if (!$id) {
            wp_send_json_error(array('message' => __('Invalid product ID.', 'baltoro-multi-store-sync-for-woocommerce')), 400);
        }

        $broadcaster = new \Baltmu\Sync\Inventory\Broadcaster();
        $broadcaster->broadcast_product_inventory($id);

        wp_send_json_success(array('message' => __('Sync scheduled.', 'baltoro-multi-store-sync-for-woocommerce')));
    }
}

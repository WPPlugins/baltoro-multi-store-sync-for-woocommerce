<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use Baltmu\Reports\SkuAudit;
use Baltmu\Reports\MismatchReport;

/**
 * Registers the Reports admin page and renders the UI.
 */
class ReportsPage
{

    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('admin_menu', array($this, 'add_reports_page'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
    }

    /**
     * Admin page hook suffix for the Reports screen.
     *
     * @var string
     */
    protected $hook_suffix = '';

    public function enqueue_scripts($hook)
    {
        if (empty($this->hook_suffix) || $hook !== $this->hook_suffix) {
            return;
        }

        wp_enqueue_script('baltmu-reports', BALTMU_PLUGIN_URL . 'assets/js/reports.js', array('jquery'), BALTMU_VERSION, true);
        wp_localize_script('baltmu-reports', 'baltmuReports', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('baltmu_admin_nonce'),
            'i18n'    => array(
                'confirm'    => __('Are you sure you want to generate SKUs for all missing products?', 'baltoro-multi-store-sync-for-woocommerce'),
                'generating' => __('Generating...', 'baltoro-multi-store-sync-for-woocommerce'),
                'error'      => __('Error: ', 'baltoro-multi-store-sync-for-woocommerce'),
                'button'     => __('Generate Missing SKUs', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
        ));
    }

    /**
     * Add the Reports page under WooCommerce.
     */
    public function add_reports_page()
    {
        // Only display on the Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        $this->hook_suffix = (string) add_submenu_page(
            'baltmu-dashboard',
            __('Baltoro Reports', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Reports', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            'baltmu-reports',
            array($this, 'render_reports_page')
        );
    }

    /**
     * Render the reports page.
     */
    public function render_reports_page()
    {
        global $wpdb;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $active_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'audit';
        $missing_skus  = SkuAudit::get_missing_skus();
        $missing_total = empty($missing_skus) ? 0 : SkuAudit::count_missing_skus();

        // Fetch secondary sites for mismatch dropdown
        $table_sites = $wpdb->prefix . 'baltmu_sites';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $sites = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'active' AND site_type = 'secondary' ORDER BY id ASC", $table_sites ) );

        ?>
        <div class="wrap">
            <h1>
                <?php esc_html_e('Baltoro MultiSync Reports', 'baltoro-multi-store-sync-for-woocommerce'); ?>
            </h1>
            <p>
                <?php esc_html_e('Tools to ensure data integrity and track synchronization health.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
            </p>

            <h2 class="nav-tab-wrapper">
                <a href="?page=baltmu-reports&tab=audit"
                    class="nav-tab <?php echo $active_tab == 'audit' ? 'nav-tab-active' : ''; ?>">
                    <?php esc_html_e('SKU Audit', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </a>
                <a href="?page=baltmu-reports&tab=mismatch"
                    class="nav-tab <?php echo $active_tab == 'mismatch' ? 'nav-tab-active' : ''; ?>">
                    <?php esc_html_e('Product Mismatch', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                </a>
            </h2>

            <div style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; margin-top: 15px;">
                <?php if ('audit' === $active_tab): ?>

                    <h3>
                        <?php esc_html_e('Missing SKU Audit', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </h3>
                    <p>
                        <?php esc_html_e('Baltoro relies on Product SKUs to match data across remote networks. Any products missing SKUs cannot be reliably synchronized.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </p>

                    <?php if (empty($missing_skus)): ?>
                        <div class="notice notice-success inline">
                            <p>
                                <?php esc_html_e('All published products and variations have SKUs assigned. You are in good health!', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="notice notice-error inline">
                            <p>
                                <?php 
                                echo esc_html(sprintf(
                                    /* translators: %s: The number of products missing SKUs */
                                    _n('Found %s published product/variation missing a SKU.', 'Found %s published products/variations missing a SKU.', $missing_total, 'baltoro-multi-store-sync-for-woocommerce'),
                                    number_format_i18n($missing_total)
                                ));
                                if ($missing_total > count($missing_skus)) {
                                    echo ' ' . esc_html(sprintf(
                                        /* translators: %s: The number of rows shown in the table */
                                        __('The table below shows the first %s. Auto-generate fixes them in batches of that size; run it again for the rest.', 'baltoro-multi-store-sync-for-woocommerce'),
                                        number_format_i18n(count($missing_skus))
                                    ));
                                }
                                ?>
                            </p>
                        </div>
                        <p><button type="button" class="button button-primary" id="baltmu-generate-skus-btn">
                                <?php esc_html_e('Auto-Generate Missing SKUs (BALTMU-{ID})', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                            </button> <span id="baltmu-generate-skus-result" style="margin-left:8px;"></span></p>

                        <table class="wp-list-table widefat fixed striped" style="margin-top: 20px;">
                            <thead>
                                <tr>
                                    <th>
                                        <?php esc_html_e('Post ID', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                    </th>
                                    <th>
                                        <?php esc_html_e('Type', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                    </th>
                                    <th>
                                        <?php esc_html_e('Product Title', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                    </th>
                                    <th>
                                        <?php esc_html_e('Action', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($missing_skus as $sku): ?>
                                    <tr>
                                        <td>
                                            <?php echo esc_html($sku->post_id); ?>
                                        </td>
                                        <td>
                                            <?php echo esc_html($sku->post_type); ?>
                                        </td>
                                        <td>
                                            <?php echo esc_html($sku->post_title); ?>
                                        </td>
                                        <td><a href="<?php echo esc_url(get_edit_post_link($sku->post_id)); ?>" target="_blank">
                                                <?php esc_html_e('Edit Manually', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                            </a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                <?php elseif ('mismatch' === $active_tab): ?>

                    <h3>
                        <?php esc_html_e('Product Mismatch Report', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </h3>
                    <p>
                        <?php esc_html_e('Compare the local Primary catalog against a remote Secondary catalog to find missing or orphaned products.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    </p>

                    <form method="post" action="">
                        <?php wp_nonce_field('baltmu_run_mismatch', 'baltmu_mismatch_nonce'); ?>
                        <?php
                            $selected_site = '';
                            if (isset($_POST['baltmu_target_site'])) {
                                // phpcs:ignore WordPress.Security.NonceVerification.Missing
                                $selected_site = sanitize_text_field(wp_unslash($_POST['baltmu_target_site']));
                            }
                        ?>
                        <select name="baltmu_target_site">
                            <option value="">
                                <?php esc_html_e('-- Select Secondary Node --', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                            </option>
                            <?php foreach ($sites as $site): ?>
                                <option value="<?php echo esc_attr($site->id); ?>" <?php selected($selected_site, $site->id); ?>>
                                    <?php echo esc_html($site->url); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="button button-primary" name="baltmu_run_mismatch_report">
                            <?php esc_html_e('Run Comparison', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                        </button>
                    </form>

                    <?php
                    if (isset($_POST['baltmu_run_mismatch_report'], $_POST['baltmu_target_site'], $_POST['baltmu_mismatch_nonce'])) {
                        if (current_user_can('manage_woocommerce') && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['baltmu_mismatch_nonce'])), 'baltmu_run_mismatch')) {
                            $site_id = absint($_POST['baltmu_target_site']);
                            $report = new MismatchReport();
                            $results = $report->run_report($site_id);

                            if (is_wp_error($results)) {
                                echo '<div class="notice notice-error inline"><p>' . esc_html($results->get_error_message()) . '</p></div>';
                            } else {
                                ?>
                                <hr style="margin: 30px 0;">
                                <h4>
                                    <?php 
                                    /* translators: %s: The store URL */
                                    echo esc_html(sprintf(__('Report Results for %s', 'baltoro-multi-store-sync-for-woocommerce'), $results['site']->url)); 
                                    ?>
                                </h4>

                                <div style="display: flex; gap: 20px; text-align: center;">
                                    <div style="flex: 1; padding: 15px; background: #f0f0f1;">
                                        <strong>
                                            <?php esc_html_e('Primary Catalog', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                        </strong><br>
                                        <span style="font-size: 24px; color: #2271b1;">
                                            <?php
                                            /* translators: %s: number of SKUs */
                                            echo esc_html(sprintf(_n('%s SKU', '%s SKUs', (int) $results['primary_total'], 'baltoro-multi-store-sync-for-woocommerce'), number_format_i18n((int) $results['primary_total'])));
                                            ?>
                                        </span>
                                    </div>
                                    <div style="flex: 1; padding: 15px; background: #e5f5fa;">
                                        <strong>
                                            <?php esc_html_e('Matches (In Sync)', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                        </strong><br>
                                        <span style="font-size: 24px; color: #008a20;">
                                            <?php
                                            /* translators: %s: number of SKUs */
                                            echo esc_html(sprintf(_n('%s SKU', '%s SKUs', (int) count($results['matched']), 'baltoro-multi-store-sync-for-woocommerce'), number_format_i18n((int) count($results['matched']))));
                                            ?>
                                        </span>
                                    </div>
                                    <div style="flex: 1; padding: 15px; background: #f0f0f1;">
                                        <strong>
                                            <?php esc_html_e('Remote Catalog', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                        </strong><br>
                                        <span style="font-size: 24px; color: #d63638;">
                                            <?php
                                            /* translators: %s: number of SKUs */
                                            echo esc_html(sprintf(_n('%s SKU', '%s SKUs', (int) $results['remote_total'], 'baltoro-multi-store-sync-for-woocommerce'), number_format_i18n((int) $results['remote_total'])));
                                            ?>
                                        </span>
                                    </div>
                                </div>

                                <div style="display: flex; gap: 20px; margin-top: 20px;">
                                    <div style="flex: 1;">
                                        <h4 style="color: #2271b1;">
                                            <?php esc_html_e('Missing on Secondary (Primary Only)', 'baltoro-multi-store-sync-for-woocommerce'); ?> (
                                            <?php echo esc_html(number_format_i18n(count($results['primary_only']))); ?>)
                                        </h4>
                                        <textarea readonly
                                            style="width:100%; height: 200px;"><?php echo esc_textarea(implode("\n", $results['primary_only'])); ?></textarea>
                                        <p class="description">
                                            <?php esc_html_e('These products are on your main store but have not been synced to the remote node.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                        </p>
                                    </div>
                                    <div style="flex: 1;">
                                        <h4 style="color: #d63638;">
                                            <?php esc_html_e('Missing on Primary (Secondary Only)', 'baltoro-multi-store-sync-for-woocommerce'); ?> (
                                            <?php echo esc_html(number_format_i18n(count($results['secondary_only']))); ?>)
                                        </h4>
                                        <textarea readonly
                                            style="width:100%; height: 200px;"><?php echo esc_textarea(implode("\n", $results['secondary_only'])); ?></textarea>
                                        <p class="description">
                                            <?php esc_html_e('These products exist ONLY on the remote node and might need manual deletion or reverse syncing.', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                        </p>
                                    </div>
                                </div>
                                <?php
                            }
                        }
                    }
                    ?>

                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}

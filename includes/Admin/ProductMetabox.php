<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use Baltmu\Sync\Product\OverrideManager;

/**
 * Injects a custom metabox into the WooCommerce Product Edit screen.
 * Allows Primary node administrators to configure custom Titles and Prices
 * for each connected secondary site.
 */
class ProductMetabox
{

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only display on the Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }

        add_action('add_meta_boxes', array($this, 'add_override_metabox'));
        // Hook late so WooCommerce saves its data first, then we process our overrides
        add_action('save_post_product', array($this, 'save_overrides'), 20, 2);
    }

    /**
     * Register the metabox on the product post type.
     */
    public function add_override_metabox()
    {
        add_meta_box(
            'baltmu-product-overrides',
            __('Multi-Site Overrides', 'baltoro-multi-store-sync-for-woocommerce'),
            array($this, 'render_metabox'),
            'product',
            'normal',
            'high'
        );
    }

    /**
     * Render the metabox HTML.
     *
     * @param \WP_Post $post
     */
    public function render_metabox($post)
    {
        global $wpdb;

        // Add a nonce field so we can check for it later.
        wp_nonce_field('baltmu_override_save_data', 'baltmu_override_meta_box_nonce');

        // Fetch all active secondary sites (Cached)
        $cache_key = 'baltmu_active_secondary_sites';
        $sites = wp_cache_get($cache_key, \Baltmu\Security\Authenticator::CACHE_GROUP);

        if (false === $sites) {
            $table_sites = $wpdb->prefix . 'baltmu_sites';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $sites = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status = 'active' AND site_type = 'secondary' ORDER BY id ASC", $table_sites));
            wp_cache_set($cache_key, $sites, \Baltmu\Security\Authenticator::CACHE_GROUP, 300);
        }

        if (empty($sites)) {
            echo '<p>' . esc_html__('No active Secondary Stores connected. Connect a store to enable per-site product customizations.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>';
            return;
        }

        echo '<p>' . esc_html__('Configure custom titles or prices that will be sent specifically to individual secondary stores.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>';
        echo '<p class="description">' . esc_html__('Leave a field blank to allow it to inherit the default value from this primary product during the next background sync.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>';

        // Simple list UI for now (could be tabbed in a React/Vue interface later)
        foreach ($sites as $site) {
            $overrides = OverrideManager::get_override($post->ID, $site->id);

            $custom_name = isset($overrides['name']) ? $overrides['name'] : '';
            $custom_price = isset($overrides['regular_price']) ? $overrides['regular_price'] : '';

            ?>
            <div style="background: #f9f9f9; border: 1px solid #ddd; padding: 15px; margin-bottom: 15px;">
                <h4 style="margin-top: 0; margin-bottom: 10px; border-bottom: 1px solid #ddd; padding-bottom: 5px;">
                    <?php 
                    // translators: %1$d: Site ID, %2$s: Site URL
                    echo esc_html(sprintf(__('Site #%1$d: %2$s', 'baltoro-multi-store-sync-for-woocommerce'), $site->id, $site->url)); 
                    ?>
                </h4>
                <table class="form-table">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="baltmu_override_name_<?php echo esc_attr($site->id); ?>">
                                     <?php esc_html_e('Override Title', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                </label></th>
                            <td>
                                <input type="text" id="baltmu_override_name_<?php echo esc_attr($site->id); ?>"
                                    name="baltmu_overrides[<?php echo esc_attr($site->id); ?>][name]"
                                    value="<?php echo esc_attr($custom_name); ?>" class="regular-text"
                                    placeholder="<?php esc_attr_e('Inherit Default', 'baltoro-multi-store-sync-for-woocommerce'); ?>" />
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="baltmu_override_price_<?php echo esc_attr($site->id); ?>">
                                     <?php esc_html_e('Override Regular Price', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                </label></th>
                            <td>
                                <input type="text" id="baltmu_override_price_<?php echo esc_attr($site->id); ?>"
                                    name="baltmu_overrides[<?php echo esc_attr($site->id); ?>][regular_price]"
                                    value="<?php echo esc_attr($custom_price); ?>" class="regular-text wc_input_price"
                                    placeholder="<?php esc_attr_e('Inherit Default', 'baltoro-multi-store-sync-for-woocommerce'); ?>" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <?php
        }
    }

    /**
     * Save the metabox data when the Product is saved.
     *
     * @param int      $post_id
     * @param \WP_Post $post
     */
    public function save_overrides($post_id, $post)
    {
        // Verify nonce
        if (!isset($_POST['baltmu_override_meta_box_nonce'])) {
            return;
        }

        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['baltmu_override_meta_box_nonce'])), 'baltmu_override_save_data')) {
            return;
        }

        // Prevent autosave overrides
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Check permissions
        if (!current_user_can('edit_product', $post_id)) {
            return;
        }

        if (!isset($_POST['baltmu_overrides']) || !is_array($_POST['baltmu_overrides'])) {
            return;
        }

        $submitted_overrides = map_deep(wp_unslash($_POST['baltmu_overrides']), 'sanitize_text_field');


        // Iterate through submitted sites and save
        foreach ($submitted_overrides as $site_id => $overrides) {
            $site_id = absint($site_id);

            $clean_data = array();

            if (!empty($overrides['name'])) {
                $clean_data['name'] = sanitize_text_field($overrides['name']);
            }

            if (!empty($overrides['regular_price'])) {
                $clean_data['regular_price'] = wc_format_decimal(sanitize_text_field($overrides['regular_price']));
            }

            // Pass to the OverrideManager
            OverrideManager::save_override($post_id, $site_id, $clean_data);
        }
    }
}

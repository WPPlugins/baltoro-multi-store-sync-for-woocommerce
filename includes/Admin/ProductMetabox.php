<?php

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Small "Baltoro MultiSync" box on the Primary's product edit screen.
 *
 * Warns when the product has no SKU (so it cannot be synced) and, when the Pro add-on is not
 * active, says where per-store titles, prices and other details can be set. Registered only
 * when it has something to show.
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

        add_action('add_meta_boxes_product', array($this, 'add_metabox'));
    }

    /**
     * Register the box when there is something to say.
     *
     * @param \WP_Post $post Product post.
     */
    public function add_metabox($post)
    {
        if (!$this->missing_sku($post) && ProUpgrade::is_pro_active()) {
            return;
        }

        add_meta_box(
            'baltmu-product-sync',
            __('Baltoro MultiSync', 'baltoro-multi-store-sync-for-woocommerce'),
            array($this, 'render_metabox'),
            'product',
            'side',
            'default'
        );
    }

    /**
     * Whether a saved product has no SKU.
     *
     * @param \WP_Post $post Product post.
     * @return bool
     */
    private function missing_sku($post)
    {
        if ('auto-draft' === $post->post_status) {
            return false;
        }
        $product = wc_get_product($post->ID);
        return $product && '' === (string) $product->get_sku();
    }

    /**
     * Render the box.
     *
     * @param \WP_Post $post Product post.
     */
    public function render_metabox($post)
    {
        if ($this->missing_sku($post)) {
            echo '<p><strong>' . esc_html__('Not synced: this product has no SKU.', 'baltoro-multi-store-sync-for-woocommerce') . '</strong> ' . esc_html__('Products are matched between stores by SKU. Add one in Product data > Inventory.', 'baltoro-multi-store-sync-for-woocommerce') . '</p>';
        }

        ProUpgrade::hint(__('Give this product its own title, price, description, images, categories, tags and SEO on each store, or keep it off some stores, with Baltoro MultiSync Pro.', 'baltoro-multi-store-sync-for-woocommerce'));
    }
}

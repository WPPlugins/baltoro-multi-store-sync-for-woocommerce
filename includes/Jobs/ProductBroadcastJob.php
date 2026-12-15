<?php

namespace Baltmu\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Pushes a Product (with its variations) from the Hub to ONE Secondary node.
 *
 * The Product Broadcaster dispatches one job per active secondary (args include
 * `site_id`), so retries and the dead-letter queue apply per target site.
 */
class ProductBroadcastJob extends SyncJob
{

    const HOOK_NAME = 'baltmu_product_broadcast';

    protected function get_hook_name()
    {
        return self::HOOK_NAME;
    }

    /**
     * Process the background job for ONE target site.
     *
     * @param array $args Expected to contain 'product_id' and 'site_id'.
     * @throws \Exception When the target site fails, to trigger a retry for that site only.
     */
    public function process_job($args)
    {
        if (empty($args['product_id'])) {
            return;
        }

        $product_id = absint($args['product_id']);
        $product = wc_get_product($product_id);

        if (!$product) {
            return;
        }

        // Re-check at run time: the product may have changed since the job was queued
        // (for example, the CSV importer saves a row as simple, then turns it into a variation).
        if (!$product->is_type(array('simple', 'variable')) || '' === (string) $product->get_sku()) {
            return;
        }

        // Jobs queued before per-site dispatch existed have no site_id: fan them out.
        if (empty($args['site_id'])) {
            $this->dispatch_to_secondaries($args);
            return;
        }

        $site = $this->get_site_by_id($args['site_id']);
        if (!$site) {
            return; // Site removed or deactivated since the job was queued.
        }

        if (!$this->is_site_targeted($site, $args)) {
            return; // This product is no longer sent to this store.
        }

        // Prepare flat product payload for Receiver compatibility
        $payload = array(
            'primary_product_id' => $product_id,
            'name'               => $product->get_name(),
            'sku'                => $product->get_sku(),
            'type'               => $product->get_type(),
            'slug'               => $product->get_slug(),
            'status'             => $product->get_status(),
            'catalog_visibility' => $product->get_catalog_visibility(),
            'description'        => $product->get_description(),
            'short_description'  => $product->get_short_description(),
            'regular_price'      => $product->get_regular_price(),
            'sale_price'         => $product->get_sale_price(),
            'manage_stock'       => $product->get_manage_stock(),
            'stock_quantity'     => $product->get_stock_quantity(),
            'stock_status'       => $product->get_stock_status(),
            'weight'             => $product->get_weight(),
            'length'             => $product->get_length(),
            'width'              => $product->get_width(),
            'height'             => $product->get_height(),
            'attributes'         => $this->get_serialized_attributes($product),
            'categories'         => $this->get_category_names($product_id),
            'tags'               => $this->get_tag_names($product_id),
            'images'             => $this->get_serialized_images($product),
        );

        // Include variations if it is a variable product
        if ($product->is_type('variable')) {
            $variations = array();
            foreach ($product->get_children() as $var_id) {
                $variation = wc_get_product($var_id);
                if ($variation) {
                    $variations[] = array(
                        'primary_variation_id' => $variation->get_id(),
                        'sku'            => $variation->get_sku(),
                        'regular_price'  => $variation->get_regular_price(),
                        'sale_price'     => $variation->get_sale_price(),
                        'manage_stock'   => $variation->get_manage_stock(),
                        'stock_quantity' => $variation->get_stock_quantity(),
                        'stock_status'   => $variation->get_stock_status(),
                        'weight'         => $variation->get_weight(),
                        'length'         => $variation->get_length(),
                        'width'          => $variation->get_width(),
                        'height'         => $variation->get_height(),
                        'status'         => $variation->get_status(),
                        'attributes'     => $this->get_serialized_variation_attributes($variation),
                    );
                }
            }
            $payload['variations'] = $variations;
        }

        $payload = $this->apply_site_overrides($payload, $product_id, $site->id);

        $response = $this->send_secure_request($site, '/baltmu/v1/sync/product', $payload);

        if (is_wp_error($response)) {
            $error_msg = $response->get_error_message();
            $this->log_sync_event($site->id, 'product_broadcast', 'failed', $error_msg, 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Error: Failed to push product {$product_id} to Site {$site->id}. " . $error_msg);
            }
            throw new \Exception(esc_html("Product sync failed for site {$site->id}"));
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $this->log_sync_event($site->id, 'product_broadcast', 'failed', "HTTP {$status_code}", 0, $payload);
            if (defined('WP_DEBUG') && WP_DEBUG) {
                wc_get_logger()->error("Baltoro Error: Secondary Site {$site->id} returned {$status_code} during product sync.");
            }
            throw new \Exception(esc_html("Product sync returned {$status_code} for site {$site->id}"));
        }

        $this->log_sync_event($site->id, 'product_broadcast', 'success', sprintf(/* translators: 1: product ID, 2: site ID */ __('Successfully synced Product %1$s to Site %2$s', 'baltoro-multi-store-sync-for-woocommerce'), $product_id, $site->id), 0, $payload);
    }

    /**
     * Lets add-ons change the payload for one target store.
     *
     * @param array $payload    Base payload.
     * @param int   $product_id Primary product ID.
     * @param int   $site_id    Target site ID.
     * @return array
     */
    private function apply_site_overrides($payload, $product_id, $site_id)
    {
        /**
         * Filter the product payload for a single target site.
         *
         * @param array $payload    Payload about to be sent.
         * @param int   $product_id Primary product ID.
         * @param int   $site_id    Target site ID.
         * @param array $override   Always empty since 1.1.0 (per-store details moved to Pro); kept for compatibility.
         */
        $filtered = apply_filters('baltmu_product_payload_for_site', $payload, $product_id, $site_id, array());
        return is_array($filtered) ? $filtered : $payload;
    }

    /**
     * Safely serialize product attributes for transport.
     *
     * Global (taxonomy) attributes are sent as plain "custom" attributes with
     * their label and term names, because term IDs are meaningless on another
     * store. Secondary nodes recreate them as local product attributes.
     */
    private function get_serialized_attributes($product)
    {
        $data = array();
        foreach ($product->get_attributes() as $attr) {
            if (!is_a($attr, 'WC_Product_Attribute')) {
                continue;
            }

            if ($attr->is_taxonomy()) {
                $name    = wc_attribute_label($attr->get_name());
                $options = array();
                foreach ((array) $attr->get_terms() as $term) {
                    if ($term && isset($term->name)) {
                        $options[] = $term->name;
                    }
                }
            } else {
                $name    = $attr->get_name();
                $options = $attr->get_options();
            }

            $data[] = array(
                'name'      => $name,
                'options'   => array_values((array) $options),
                'position'  => $attr->get_position(),
                'visible'   => $attr->get_visible(),
                'variation' => $attr->get_variation(),
            );
        }
        return $data;
    }

    /**
     * Serialize a variation's attributes so they match the custom attributes
     * produced by get_serialized_attributes() on the receiving node.
     *
     * @param \WC_Product_Variation $variation
     * @return array Map of sanitized attribute name => option value.
     */
    private function get_serialized_variation_attributes($variation)
    {
        $data = array();
        foreach ((array) $variation->get_attributes() as $key => $value) {
            $key = (string) $key;
            if (taxonomy_exists($key)) {
                $label = wc_attribute_label($key);
                if ('' !== (string) $value) {
                    $term = get_term_by('slug', $value, $key);
                    if ($term && !is_wp_error($term)) {
                        $value = $term->name;
                    }
                }
                $key = sanitize_title($label);
            }
            $data[$key] = (string) $value;
        }
        return $data;
    }

    /**
     * Get product image URLs.
     */
    private function get_serialized_images($product)
    {
        $image_ids = array_merge(array($product->get_image_id()), $product->get_gallery_image_ids());
        $urls = array();
        foreach (array_filter($image_ids) as $id) {
            $url = wp_get_attachment_url($id);
            if ($url) {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    /**
     * Get product category names.
     *
     * @param int $product_id
     * @return string[]
     */
    private function get_category_names($product_id)
    {
        $names = wp_get_post_terms($product_id, 'product_cat', array('fields' => 'names'));
        return is_wp_error($names) ? array() : array_values($names);
    }

    /**
     * Get product tag names.
     *
     * @param int $product_id
     * @return string[]
     */
    private function get_tag_names($product_id)
    {
        $names = wp_get_post_terms($product_id, 'product_tag', array('fields' => 'names'));
        return is_wp_error($names) ? array() : array_values($names);
    }
}

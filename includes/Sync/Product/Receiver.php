<?php

namespace Baltmu\Sync\Product;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Runs on the Secondary node. Consumes incoming REST API calls from Primary nodes
 * to import and mirror remote products.
 */
class Receiver
{

    /**
     * Product types accepted from the Primary.
     */
    const ALLOWED_TYPES = array('simple', 'variable');

    /**
     * Product / variation statuses accepted from the Primary.
     */
    const ALLOWED_STATUSES = array('publish', 'draft', 'private', 'pending');

    /**
     * Maximum number of images processed per product.
     */
    const MAX_IMAGES = 20;

    /**
     * Non-fatal problems collected while syncing (returned in the response).
     *
     * @var string[]
     */
    private $warnings = array();

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Secondary node
        if ('secondary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }
    }

    /**
     * Callback for the POST /baltmu/v1/sync/product endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function endpoint_sync_product(\WP_REST_Request $request)
    {
        $payload = $request->get_json_params();

        if (!is_array($payload)) {
            return new \WP_Error('baltmu_invalid_product_payload', __('Invalid product payload.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        // Support both flat and nested payloads for robustness
        if (isset($payload['product_data']) && is_array($payload['product_data'])) {
            $payload = array_merge($payload, $payload['product_data']);
            unset($payload['product_data']);
        }

        // Requires SKU to perform matching
        if (empty($payload['sku']) || !is_scalar($payload['sku'])) {
            return new \WP_Error('baltmu_invalid_product_payload', __('Missing SKU.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        $type = isset($payload['type']) ? sanitize_key($payload['type']) : 'simple';
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            return new \WP_Error('baltmu_unsupported_product_type', __('Unsupported product type.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        $this->warnings = array();

        // Only one request at a time may create or update a given SKU, so two parallel
        // deliveries cannot both decide the product is new and create it twice.
        $lock = \Baltmu\Security\RequestGuard::key('product', sanitize_text_field($payload['sku']));
        if (!\Baltmu\Security\RequestGuard::claim($lock, 300)) {
            return new \WP_Error('baltmu_product_in_progress', __('This product is already being updated. It will be retried.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 409));
        }

        // Loop prevention: nothing this request saves may be re-broadcast.
        add_filter('baltmu_skip_product_broadcast', '__return_true');
        add_filter('baltmu_skip_inventory_broadcast', '__return_true');

        try {
            return $this->import_product($payload, $type);
        } catch (\Exception $e) {
            return new \WP_Error('baltmu_product_sync_failed', esc_html($e->getMessage()), array('status' => 500));
        } finally {
            \Baltmu\Security\RequestGuard::release($lock);
            remove_filter('baltmu_skip_product_broadcast', '__return_true');
            remove_filter('baltmu_skip_inventory_broadcast', '__return_true');
        }
    }

    /**
     * Create or update the local product from a sanitized payload.
     *
     * @param array  $payload
     * @param string $type    Whitelisted product type.
     * @return \WP_REST_Response|\WP_Error
     * @throws \Exception On save failures.
     */
    private function import_product(array $payload, $type)
    {
        $sku        = sanitize_text_field($payload['sku']);
        $product_id = wc_get_product_id_by_sku($sku);
        $product    = null;

        if ($product_id) {
            $existing = wc_get_product($product_id);
            if ($existing && $existing->is_type('variation')) {
                return new \WP_Error('baltmu_sku_conflict', __('The SKU belongs to a product variation on this store.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 409));
            }

            if ($existing && $existing->get_type() === $type) {
                $product = $existing;
            } else {
                // Type changed: re-instantiate the same post as the whitelisted class.
                $classname = \WC_Product_Factory::get_product_classname($product_id, $type);
                $product   = new $classname($product_id);
            }
        } else {
            $product = ('variable' === $type) ? new \WC_Product_Variable() : new \WC_Product_Simple();
        }

        // Basic text fields
        if (isset($payload['name'])) {
            $product->set_name(sanitize_text_field($payload['name']));
        }
        if (isset($payload['slug'])) {
            $product->set_slug(sanitize_title($payload['slug']));
        }
        $status = $this->sanitize_status(isset($payload['status']) ? $payload['status'] : '');
        if ($status) {
            $product->set_status($status);
        }
        if (isset($payload['catalog_visibility'])) {
            $visibility = sanitize_key($payload['catalog_visibility']);
            if (array_key_exists($visibility, wc_get_product_visibility_options())) {
                $product->set_catalog_visibility($visibility);
            }
        }
        if (isset($payload['description'])) {
            $product->set_description(wp_kses_post($payload['description']));
        }
        if (isset($payload['short_description'])) {
            $product->set_short_description(wp_kses_post($payload['short_description']));
        }

        // Set SKU strictly just in case we are dealing with a new product
        $product->set_sku($sku);

        // Prices (variable parents derive prices from their variations).
        if ('variable' !== $type) {
            $this->apply_prices($product, $payload);
        }

        $this->apply_stock_and_dimensions($product, $payload);

        // Attributes
        if (isset($payload['attributes']) && is_array($payload['attributes'])) {
            $product->set_attributes($this->build_attributes($payload['attributes']));
        }

        // Categories
        if (isset($payload['categories']) && is_array($payload['categories'])) {
            $category_ids = $this->resolve_category_ids($payload['categories']);
            if (!empty($category_ids)) {
                $product->set_category_ids($category_ids);
            }
        }

        // Tags (by name; created when missing). An empty list clears them, like on the Primary.
        if (isset($payload['tags']) && is_array($payload['tags'])) {
            $product->set_tag_ids($this->resolve_term_ids($payload['tags'], 'product_tag'));
        }

        // Link ID to the Primary Node explicitly so we can track relationship
        if (!empty($payload['primary_product_id'])) {
            $product->update_meta_data('_baltmu_origin_product_id', absint($payload['primary_product_id']));
        }

        $saved_id = $product->save();
        if (!$saved_id) {
            throw new \Exception(esc_html__('Product could not be saved.', 'baltoro-multi-store-sync-for-woocommerce'));
        }

        // Images need a saved product to attach to. Failures never abort the sync.
        if (isset($payload['images']) && is_array($payload['images'])) {
            if ($this->apply_images($product, $payload['images'])) {
                $product->save();
            }
        }

        // Variations
        if ('variable' === $type && isset($payload['variations']) && is_array($payload['variations'])) {
            foreach ($payload['variations'] as $var_data) {
                if (!is_array($var_data)) {
                    continue;
                }
                try {
                    $this->import_variation($saved_id, $var_data);
                } catch (\Exception $e) {
                    $this->warnings[] = $e->getMessage();
                }
            }
            \WC_Product_Variable::sync($saved_id);
        }

        /**
         * Fires on a Secondary after a product from the Primary was created or updated.
         *
         * Add-ons use it to apply extra fields they added to the payload on the Primary.
         * The payload is the raw request data: sanitise anything you read from it.
         *
         * @param \WC_Product $product The saved product.
         * @param array       $payload The received payload.
         */
        do_action('baltmu_product_received', wc_get_product($saved_id), $payload);

        return new \WP_REST_Response(array(
            'status' => 'success',
            'message' => __('Product successfully synchronized', 'baltoro-multi-store-sync-for-woocommerce'),
            'product_id' => $saved_id,
            'sku' => $sku,
            'warnings' => array_map('sanitize_text_field', $this->warnings),
        ), 200);
    }

    /**
     * Create or update one variation of a variable product.
     *
     * Matching order: origin variation ID meta, SKU (only if it already belongs
     * to this parent or is unused), then identical attributes.
     *
     * @param int   $parent_id
     * @param array $var_data
     * @throws \Exception On save failures (e.g. duplicate SKU).
     */
    private function import_variation($parent_id, array $var_data)
    {
        $var_sku       = isset($var_data['sku']) && is_scalar($var_data['sku']) ? sanitize_text_field($var_data['sku']) : '';
        $origin_var_id = isset($var_data['primary_variation_id']) ? absint($var_data['primary_variation_id']) : 0;
        $attributes    = $this->sanitize_variation_attributes(isset($var_data['attributes']) ? $var_data['attributes'] : array());

        $variation_id = 0;
        $children     = get_children(array(
            'post_parent' => $parent_id,
            'post_type'   => 'product_variation',
            'post_status' => 'any',
            'fields'      => 'ids',
            'numberposts' => -1,
        ));

        if ($origin_var_id) {
            foreach ($children as $child_id) {
                if (absint(get_post_meta($child_id, '_baltmu_origin_product_id', true)) === $origin_var_id) {
                    $variation_id = (int) $child_id;
                    break;
                }
            }
        }

        if (!$variation_id && '' !== $var_sku) {
            $sku_id = wc_get_product_id_by_sku($var_sku);
            if ($sku_id && in_array((int) $sku_id, array_map('intval', $children), true)) {
                $variation_id = (int) $sku_id;
            }
        }

        if (!$variation_id && !empty($attributes)) {
            foreach ($children as $child_id) {
                $child = wc_get_product($child_id);
                if ($child && $child->get_attributes() == $attributes) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- order-insensitive array compare.
                    $variation_id = (int) $child_id;
                    break;
                }
            }
        }

        $variation = $variation_id ? new \WC_Product_Variation($variation_id) : new \WC_Product_Variation();
        $variation->set_parent_id($parent_id);

        if ('' !== $var_sku) {
            $variation->set_sku($var_sku);
        }

        $this->apply_prices($variation, $var_data);
        $this->apply_stock_and_dimensions($variation, $var_data);

        if (isset($var_data['status'])) {
            $var_status = sanitize_key($var_data['status']);
            // Variations are either enabled (publish) or disabled (private).
            if (in_array($var_status, array('publish', 'private'), true)) {
                $variation->set_status($var_status);
            }
        }

        $variation->set_attributes($attributes);

        if ($origin_var_id) {
            $variation->update_meta_data('_baltmu_origin_product_id', $origin_var_id);
        }

        $variation->save();
    }

    /**
     * Apply regular/sale prices.
     *
     * @param \WC_Product $product
     * @param array       $data
     */
    private function apply_prices($product, array $data)
    {
        if (isset($data['regular_price']) && is_scalar($data['regular_price'])) {
            $product->set_regular_price(wc_format_decimal($data['regular_price']));
        }
        if (isset($data['sale_price']) && is_scalar($data['sale_price'])) {
            $product->set_sale_price(wc_format_decimal($data['sale_price']));
        }
    }

    /**
     * Apply stock and dimension fields.
     *
     * @param \WC_Product $product
     * @param array       $data
     */
    private function apply_stock_and_dimensions($product, array $data)
    {
        if (isset($data['manage_stock'])) {
            $product->set_manage_stock((bool) $data['manage_stock']);
        }
        // Stock levels of existing items are owned by inventory sync, which runs on every stock change.
        // Only seed them here for items created by this sync, so a delayed product job can't overwrite newer stock.
        $is_new = ! $product->get_id();
        if ($is_new && isset($data['stock_quantity']) && is_numeric($data['stock_quantity'])) {
            $product->set_stock_quantity(wc_stock_amount($data['stock_quantity']));
        }
        if ($is_new && isset($data['stock_status'])) {
            $stock_status = sanitize_key($data['stock_status']);
            if (array_key_exists($stock_status, wc_get_product_stock_status_options())) {
                $product->set_stock_status($stock_status);
            }
        }

        foreach (array('weight', 'length', 'width', 'height') as $field) {
            if (isset($data[$field]) && is_scalar($data[$field])) {
                $product->{"set_{$field}"}(wc_format_decimal($data[$field]));
            }
        }
    }

    /**
     * Whitelist a product status.
     *
     * @param mixed $status
     * @return string Valid status or empty string.
     */
    private function sanitize_status($status)
    {
        $status = is_scalar($status) ? sanitize_key($status) : '';
        return in_array($status, self::ALLOWED_STATUSES, true) ? $status : '';
    }

    /**
     * Build local (custom) product attributes from the payload.
     *
     * @param array $attributes_data
     * @return \WC_Product_Attribute[]
     */
    private function build_attributes(array $attributes_data)
    {
        $attributes = array();
        foreach ($attributes_data as $index => $attr_data) {
            if (!is_array($attr_data) || empty($attr_data['name']) || !is_scalar($attr_data['name'])) {
                continue;
            }

            $attribute = new \WC_Product_Attribute();
            $attribute->set_id(0); // Local attribute; global taxonomy IDs do not travel between stores.
            $attribute->set_name(sanitize_text_field($attr_data['name']));
            $options = array();
            if (isset($attr_data['options']) && is_array($attr_data['options'])) {
                foreach ($attr_data['options'] as $option) {
                    if (is_scalar($option)) {
                        $options[] = sanitize_text_field($option);
                    }
                }
            }
            $attribute->set_options($options);
            $attribute->set_position(isset($attr_data['position']) ? absint($attr_data['position']) : absint($index));
            $attribute->set_visible(!empty($attr_data['visible']));
            $attribute->set_variation(!empty($attr_data['variation']));
            $attributes[] = $attribute;
        }
        return $attributes;
    }

    /**
     * Sanitize a variation attribute map (attribute slug => option).
     *
     * @param mixed $attrs
     * @return array
     */
    private function sanitize_variation_attributes($attrs)
    {
        $clean = array();
        if (!is_array($attrs)) {
            return $clean;
        }
        foreach ($attrs as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $key = sanitize_title((string) $key);
            if ('' !== $key) {
                $clean[$key] = sanitize_text_field($value);
            }
        }
        return $clean;
    }

    /**
     * Find or create product_cat terms by name.
     *
     * @param array $names
     * @return int[]
     */
    private function resolve_category_ids(array $names)
    {
        return $this->resolve_term_ids($names, 'product_cat');
    }

    /**
     * Find or create terms of a product taxonomy by name.
     *
     * @param array  $names
     * @param string $taxonomy product_cat or product_tag.
     * @return int[]
     */
    private function resolve_term_ids(array $names, $taxonomy)
    {
        $ids = array();
        foreach ($names as $name) {
            if (!is_scalar($name)) {
                continue;
            }
            $name = sanitize_text_field($name);
            if ('' === $name) {
                continue;
            }

            $term = term_exists($name, $taxonomy);
            if (!$term) {
                $term = wp_insert_term($name, $taxonomy);
            }

            if (is_wp_error($term)) {
                // A race or slug clash may report the existing term ID.
                $existing = $term->get_error_data('term_exists');
                if ($existing) {
                    $ids[] = absint($existing);
                } else {
                    $this->warnings[] = sprintf('Term "%1$s" (%2$s) could not be created.', $name, $taxonomy);
                }
                continue;
            }

            $ids[] = absint(is_array($term) ? $term['term_id'] : $term);
        }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Sideload product images (first = featured, rest = gallery).
     *
     * An image is only downloaded when no attachment exists yet for its source
     * URL (tracked in attachment meta `_baltmu_source_url`). Failures are
     * collected as warnings and never abort the product sync.
     *
     * @param \WC_Product $product Saved product.
     * @param array       $urls
     * @return bool True if image fields were changed.
     */
    private function apply_images($product, array $urls)
    {
        $attachment_ids = array();
        $had_urls       = false;

        foreach (array_slice($urls, 0, self::MAX_IMAGES) as $url) {
            if (!is_string($url) || '' === $url) {
                continue;
            }
            $had_urls = true;
            $url      = esc_url_raw($url, array('http', 'https'));

            if (!$url || !wp_http_validate_url($url)) {
                $this->warnings[] = 'Skipped invalid image URL.';
                continue;
            }

            $attachment_id = $this->find_attachment_by_source($url);
            if (!$attachment_id) {
                $attachment_id = $this->sideload_image($url, $product->get_id());
            }
            if ($attachment_id) {
                $attachment_ids[] = $attachment_id;
            }
        }

        $attachment_ids = array_values(array_unique($attachment_ids));

        if (empty($attachment_ids)) {
            // Primary has no images: mirror that. If every download failed, keep what we have.
            if (!$had_urls) {
                $product->set_image_id(0);
                $product->set_gallery_image_ids(array());
                return true;
            }
            return false;
        }

        $product->set_image_id(array_shift($attachment_ids));
        $product->set_gallery_image_ids($attachment_ids);
        return true;
    }

    /**
     * Find an attachment previously sideloaded from this source URL.
     *
     * @param string $url
     * @return int Attachment ID or 0.
     */
    private function find_attachment_by_source($url)
    {
        $ids = get_posts(array(
            'post_type'      => 'attachment',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_key'       => '_baltmu_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'     => $url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        ));
        return !empty($ids) ? absint($ids[0]) : 0;
    }

    /**
     * Download an image and add it to the media library.
     *
     * @param string $url
     * @param int    $post_id Parent product ID.
     * @return int Attachment ID or 0 on failure.
     */
    private function sideload_image($url, $post_id)
    {
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $tmp = download_url($url, 30);
        if (is_wp_error($tmp)) {
            $this->warnings[] = 'Image download failed: ' . $tmp->get_error_message();
            return 0;
        }

        $path = wp_parse_url($url, PHP_URL_PATH);
        $name = sanitize_file_name(wp_basename($path ? $path : 'image'));
        if ('' === $name) {
            $name = 'image';
        }

        $file_array = array(
            'name'     => $name,
            'tmp_name' => $tmp,
        );

        $attachment_id = media_handle_sideload($file_array, $post_id);

        if (is_wp_error($attachment_id)) {
            wp_delete_file($tmp);
            $this->warnings[] = 'Image import failed: ' . $attachment_id->get_error_message();
            return 0;
        }

        update_post_meta($attachment_id, '_baltmu_source_url', $url);
        return absint($attachment_id);
    }
}

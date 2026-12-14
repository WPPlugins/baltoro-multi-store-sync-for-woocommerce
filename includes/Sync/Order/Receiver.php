<?php

namespace Baltmu\Sync\Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Runs on the Primary node. Consumes incoming REST API calls from secondary nodes
 * to import and mirror remote orders.
 */
class Receiver
{

    /**
     * Known WooCommerce address fields.
     */
    const ADDRESS_FIELDS = array(
        'first_name',
        'last_name',
        'company',
        'address_1',
        'address_2',
        'city',
        'state',
        'postcode',
        'country',
        'email',
        'phone',
    );

    /**
     * Seconds an order lock is held at most (it is released as soon as the request ends).
     */
    const LOCK_TTL = 300;

    /**
     * Register hooks.
     */
    public function init()
    {
        // Only run on Primary node
        if ('primary' !== \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) {
            return;
        }
    }

    /**
     * Callback for the POST /baltmu/v1/sync/order endpoint.
     * 
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function endpoint_sync_order(\WP_REST_Request $request)
    {
        $payload = $request->get_json_params();
        if (!is_array($payload)) {
            return new \WP_Error('baltmu_invalid_order_payload', __('The order data is not valid JSON.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }

        // The origin store is always the authenticated sender, never a value from the body.
        $origin = \Baltmu\Security\Authenticator::get_request_site_id($request);
        if ('' === $origin || !\Baltmu\Security\Authenticator::is_valid_site_id($origin)) {
            return new \WP_Error('baltmu_unauthorized', __('Request could not be authenticated.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 401));
        }

        if (isset($payload['origin_site']) && '' !== $payload['origin_site']) {
            if (!is_scalar($payload['origin_site']) || !hash_equals($origin, (string) $payload['origin_site'])) {
                return new \WP_Error('baltmu_origin_mismatch', __('The order origin does not match the authenticated store.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 403));
            }
        }

        if (empty($payload['origin_order_id']) || !is_scalar($payload['origin_order_id'])) {
            return new \WP_Error('baltmu_invalid_order_payload', __('Missing origin_order_id.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 400));
        }
        $payload['origin_site'] = $origin;

        // Only one request at a time may handle a given origin order. Without this lock two
        // parallel deliveries (for example a retry while the first is still running) could both
        // miss the "already imported" check below and create the order twice.
        $lock = \Baltmu\Security\RequestGuard::key('order', $origin . '|' . sanitize_text_field((string) $payload['origin_order_id']));
        if (!\Baltmu\Security\RequestGuard::claim($lock, self::LOCK_TTL)) {
            return new \WP_Error('baltmu_order_in_progress', __('This order is already being processed. It will be retried.', 'baltoro-multi-store-sync-for-woocommerce'), array('status' => 409));
        }

        try {
            return $this->process_order($payload, $origin);
        } finally {
            \Baltmu\Security\RequestGuard::release($lock);
        }
    }

    /**
     * Imports a new order, or updates the status of one imported earlier. Runs under the order lock.
     *
     * @param array  $payload Validated payload.
     * @param string $origin  Authenticated sender site ID.
     * @return \WP_REST_Response|\WP_Error
     */
    private function process_order(array $payload, $origin)
    {
        // LAYER 3: Idempotent Orders
        // Check if we have already imported this specific order from this specific node.
        $existing_orders = wc_get_orders(array(
            'meta_key' => '_baltmu_origin_order_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value' => sanitize_text_field($payload['origin_order_id']), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'meta_compare' => '=',
            'limit' => 1,
            'status' => 'any'
        ));

        $incoming_status = $this->sanitize_status(isset($payload['status']) ? $payload['status'] : '');

        // We need to double check the origin_site meta explicitly just to be safe it isn't a collision.
        foreach ($existing_orders as $existing) {
            if ((string) $existing->get_meta('_baltmu_origin_site') === $origin) {
                // Re-send of an order we already have: only the status may move on.
                if ('' !== $incoming_status && $existing->get_status() !== $incoming_status) {
                    // Do not echo this change back down to the secondary it came from.
                    add_filter('baltmu_skip_order_status_broadcast', '__return_true');
                    try {
                        $existing->update_status(
                            $incoming_status,
                            /* translators: %s: Remote site ID */
                            sprintf(__('Status updated from Secondary Node %s', 'baltoro-multi-store-sync-for-woocommerce'), $origin)
                        );
                    } catch (\Exception $e) {
                        return new \WP_Error('baltmu_order_update_failed', esc_html($e->getMessage()), array('status' => 500));
                    } finally {
                        remove_filter('baltmu_skip_order_status_broadcast', '__return_true');
                    }

                    return new \WP_REST_Response(array(
                        'status' => 'success',
                        'message' => __('Order status updated', 'baltoro-multi-store-sync-for-woocommerce'),
                        'order_id' => $existing->get_id()
                    ), 200);
                }

                // We already have this order. Return 200 OK so the calling node marks the job successful and goes away.
                return new \WP_REST_Response(array(
                    'status' => 'success',
                    'message' => __('Order already imported', 'baltoro-multi-store-sync-for-woocommerce'),
                    'order_id' => $existing->get_id()
                ), 200);
            }
        }

        // Importing must not push a status change back down to the origin secondary.
        add_filter('baltmu_skip_order_status_broadcast', '__return_true');
        try {
            return $this->import_order($payload, $incoming_status, $origin);
        } finally {
            remove_filter('baltmu_skip_order_status_broadcast', '__return_true');
        }
    }

    /**
     * Create the mirror order on the Primary.
     *
     * @param array  $payload
     * @param string $status Validated status (may be empty).
     * @param string $origin Authenticated sender site ID.
     * @return \WP_REST_Response|\WP_Error
     */
    private function import_order(array $payload, $status, $origin)
    {

        // Create a new mirror order.
        try {
            $order = wc_create_order();

            // Add origin meta data
            $order->update_meta_data('_baltmu_origin_site', $origin);
            $order->update_meta_data('_baltmu_origin_order_id', sanitize_text_field($payload['origin_order_id']));

            // Reconstruct line items
            if (!empty($payload['line_items']) && is_array($payload['line_items'])) {
                foreach ($payload['line_items'] as $item_data) {
                    // We verify if the SKU exists locally, otherwise we just record the name
                    if (!is_array($item_data)) {
                        continue;
                    }

                    $product_id = 0;
                    if (!empty($item_data['sku']) && is_scalar($item_data['sku'])) {
                        $product_id = wc_get_product_id_by_sku(sanitize_text_field($item_data['sku']));
                    }

                    $item = new \WC_Order_Item_Product();
                    $item->set_name(isset($item_data['name']) ? sanitize_text_field($item_data['name']) : '');
                    $item->set_quantity(max(1, absint(isset($item_data['quantity']) ? $item_data['quantity'] : 1)));
                    $item->set_subtotal($this->sanitize_amount(isset($item_data['subtotal']) ? $item_data['subtotal'] : 0));
                    $item->set_total($this->sanitize_amount(isset($item_data['total']) ? $item_data['total'] : 0));

                    if ($product_id) {
                        $product = wc_get_product($product_id);
                        if ($product) {
                            $item->set_product($product);

                            if ($product->is_type('variation')) {
                                $item->set_product_id($product->get_parent_id());
                                $item->set_variation_id($product->get_id());
                            } else {
                                $item->set_product_id($product->get_id());
                                $item->set_variation_id(0);
                            }
                        }
                    }

                    $order->add_item($item);
                }
            }

            // Add address definitions
            if (!empty($payload['billing']) && is_array($payload['billing'])) {
                $order->set_address($this->sanitize_address($payload['billing'], 'billing'), 'billing');
            }
            if (!empty($payload['shipping']) && is_array($payload['shipping'])) {
                $order->set_address($this->sanitize_address($payload['shipping'], 'shipping'), 'shipping');
            }

            // Complete order wrapper
            if (!empty($payload['currency']) && is_scalar($payload['currency'])) {
                $currency = strtoupper(sanitize_key($payload['currency']));
                if (array_key_exists($currency, get_woocommerce_currencies())) {
                    $order->set_currency($currency);
                }
            }
            $order->set_total($this->sanitize_amount(isset($payload['total']) ? $payload['total'] : 0));
            if (!empty($payload['payment_method']) && is_scalar($payload['payment_method'])) {
                $order->set_payment_method(sanitize_text_field($payload['payment_method']));
            }

            $order->calculate_totals(false);

            // Transitions the status. This natively triggers woocommerce_product_set_stock
            // which will trigger our Broadcaster in Phase 3 to push new stock downstream!
            if ('' === $status) {
                $status = 'processing';
            }
            /* translators: %s: Remote site ID */
            $order->update_status($status, sprintf(__('Imported from Secondary Node %s', 'baltoro-multi-store-sync-for-woocommerce'), $origin));

            $order->save();

            // Log the incoming order sync
            \Baltmu\Jobs\SyncJob::log_sync_event(
                $this->get_site_row_id($origin),
                'order_received',
                'success',
                /* translators: %s: Order ID from the remote site */
                sprintf(__('Order #%s received from network', 'baltoro-multi-store-sync-for-woocommerce'), sanitize_text_field((string) $payload['origin_order_id'])),
                0,
                $payload
            );

            return new \WP_REST_Response(array(
                'status' => 'success',
                'message' => __('Order successfully imported', 'baltoro-multi-store-sync-for-woocommerce'),
                'order_id' => $order->get_id()
            ), 200);

        } catch (\Exception $e) {
            return new \WP_Error('baltmu_order_create_failed', esc_html($e->getMessage()), array('status' => 500));
        }
    }

    /**
     * Row ID in the baltmu_sites table for a Secondary's site ID (api_key).
     *
     * @param string $site_id Site ID.
     * @return int Row ID, or 0 if not found.
     */
    private function get_site_row_id($site_id)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one lookup per imported order.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE api_key = %s LIMIT 1', $wpdb->prefix . 'baltmu_sites', $site_id));
    }

    /**
     * Validate an order status against wc_get_order_statuses() (with or without "wc-").
     *
     * @param mixed $status
     * @return string Status without prefix, or empty string if invalid.
     */
    private function sanitize_status($status)
    {
        return StatusReceiver::sanitize_order_status($status);
    }

    /**
     * Sanitize an amount to a non-negative decimal string.
     *
     * @param mixed $amount
     * @return string
     */
    private function sanitize_amount($amount)
    {
        if (!is_scalar($amount) || !is_numeric($amount)) {
            return '0';
        }
        return wc_format_decimal(max(0, (float) $amount));
    }

    /**
     * Keep only known WooCommerce address fields and sanitize each one.
     *
     * @param array  $address
     * @param string $type 'billing' or 'shipping'.
     * @return array
     */
    private function sanitize_address(array $address, $type)
    {
        $clean = array();
        foreach (self::ADDRESS_FIELDS as $field) {
            if (!isset($address[$field]) || !is_scalar($address[$field])) {
                continue;
            }
            // Shipping addresses have no email in WooCommerce.
            if ('email' === $field && 'shipping' === $type) {
                continue;
            }
            $clean[$field] = ('email' === $field)
                ? sanitize_email($address[$field])
                : sanitize_text_field($address[$field]);
        }
        return $clean;
    }
}

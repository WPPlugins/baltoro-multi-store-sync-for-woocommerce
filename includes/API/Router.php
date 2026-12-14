<?php
/**
 * REST API routes.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\API;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Baltmu\Security\Authenticator;
use Baltmu\Security\Pairing;

/**
 * Registers the REST routes this node serves. Which routes exist depends on the node role.
 */
class Router {

	const REST_NAMESPACE = 'baltmu/v1';

	/**
	 * Authenticator.
	 *
	 * @var Authenticator
	 */
	private $authenticator;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->authenticator = new Authenticator();
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the routes for this node's role.
	 *
	 * Primary:   sync/order, sync/connect/request, sync/connect/disconnect, sync/health.
	 * Secondary: sync/inventory, sync/inventory/bulk-status, sync/product, sync/order_status,
	 *            sync/skus, sync/health.
	 * No role:   nothing.
	 */
	public function register_routes() {
		$node_type = \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', '' );

		if ( 'primary' === $node_type ) {
			$this->register_primary_routes();
		} elseif ( 'secondary' === $node_type ) {
			$this->register_secondary_routes();
		} else {
			return;
		}

		$this->register_signed_route( '/sync/health', \WP_REST_Server::CREATABLE, array( $this, 'endpoint_health' ) );
	}

	/**
	 * Routes served by the Primary (hub).
	 */
	private function register_primary_routes() {
		$this->register_signed_route( '/sync/order', \WP_REST_Server::CREATABLE, array( new \Baltmu\Sync\Order\Receiver(), 'endpoint_sync_order' ) );
		$this->register_signed_route( '/sync/connect/disconnect', \WP_REST_Server::CREATABLE, array( $this, 'endpoint_connect_disconnect' ) );

		// Pairing. This is the only route that is not authenticated with a per-pair secret,
		// because the Secondary has no pair secret yet: getting one is the point of this call.
		// It is not public, though. Pairing::verify_pair_request() only lets a request through if
		// it names a one-time invite that a Primary admin created in the last 15 minutes, has not
		// been used, and is HMAC-signed with a key derived from that invite's token. The invite is
		// consumed on success, and failures are rate-limited per IP and logged.
		register_rest_route(
			self::REST_NAMESPACE,
			'/sync/connect/request',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Pairing::class, 'handle_pair_request' ),
				'permission_callback' => array( Pairing::class, 'verify_pair_request' ),
			)
		);
	}

	/**
	 * Routes served by a Secondary (node).
	 */
	private function register_secondary_routes() {
		$inventory = new \Baltmu\Sync\Inventory\Receiver();

		$this->register_signed_route( '/sync/inventory', \WP_REST_Server::CREATABLE, array( $inventory, 'endpoint_sync_inventory' ) );
		$this->register_signed_route( '/sync/inventory/bulk-status', \WP_REST_Server::READABLE, array( $inventory, 'endpoint_get_bulk_inventory' ) );
		$this->register_signed_route( '/sync/product', \WP_REST_Server::CREATABLE, array( new \Baltmu\Sync\Product\Receiver(), 'endpoint_sync_product' ) );
		$this->register_signed_route( '/sync/order_status', \WP_REST_Server::CREATABLE, array( new \Baltmu\Sync\Order\StatusReceiver(), 'endpoint_sync_order_status' ) );
		$this->register_signed_route( '/sync/skus', \WP_REST_Server::CREATABLE, array( new \Baltmu\Sync\Reports\Receiver(), 'endpoint_get_skus' ) );
	}

	/**
	 * Registers a route protected by the HMAC authenticator.
	 *
	 * @param string   $route    Route.
	 * @param string   $methods  Methods.
	 * @param callable $callback Callback.
	 */
	private function register_signed_route( $route, $methods, $callback ) {
		register_rest_route(
			self::REST_NAMESPACE,
			$route,
			array(
				'methods'             => $methods,
				'callback'            => $callback,
				'permission_callback' => array( $this->authenticator, 'verify_request' ),
			)
		);
	}

	/**
	 * Disconnect request from a Secondary (runs on the Primary). The caller is authenticated,
	 * so it can only remove its own row.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function endpoint_connect_disconnect( \WP_REST_Request $request ) {
		$site_id = Authenticator::get_request_site_id( $request );

		global $wpdb;
		$table = $wpdb->prefix . 'baltmu_sites';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; caches flushed below.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM %i WHERE api_key = %s AND site_type = 'secondary' LIMIT 1", $table, $site_id ) );

		if ( $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) );
			wp_cache_delete( 'baltmu_site_' . (int) $row->id, Authenticator::CACHE_GROUP );
		}

		Authenticator::flush_secret_cache( $site_id );
		Pairing::flush_site_list_caches();

		return new \WP_REST_Response(
			array(
				'status'  => 'success',
				'message' => __( 'Disconnected.', 'baltoro-multi-store-sync-for-woocommerce' ),
			),
			200
		);
	}

	/**
	 * Health check used to test the connection and the HMAC handshake.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function endpoint_health( \WP_REST_Request $request ) {
		$payload = $request->get_json_params();

		return new \WP_REST_Response(
			array(
				'status'  => 'success',
				'message' => __( 'Connection established successfully.', 'baltoro-multi-store-sync-for-woocommerce' ),
				'node'    => \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', 'unknown' ),
				'name'    => get_bloginfo( 'name' ),
				'time'    => time(),
				'echo'    => ( is_array( $payload ) && isset( $payload['echo'] ) && is_scalar( $payload['echo'] ) ) ? sanitize_text_field( (string) $payload['echo'] ) : null,
			),
			200
		);
	}
}

<?php
/**
 * HMAC request signing and verification for node-to-node REST calls.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Signs outgoing and verifies incoming node-to-node REST requests.
 *
 * Every pair of stores (one Primary + one Secondary) shares one per-pair secret:
 * - on the Primary it is the `api_secret` column of that Secondary's row in the
 *   `{prefix}baltmu_sites` table;
 * - on the Secondary it is the `baltmu_primary_api_secret` option.
 *
 * Canonical string (one line per element, joined with "\n"):
 *
 *     BALTMU-HMAC-SHA256-V1
 *     <HTTP METHOD, upper case>
 *     <REST route, e.g. /baltmu/v1/sync/inventory>
 *     <sender site ID>
 *     <UNIX timestamp>
 *     <nonce>
 *     <hex sha256 of the raw request body>
 *
 * signature = hex( HMAC-SHA256( canonical string, per-pair secret ) )
 *
 * Headers: X-Baltmu-Site-Id, X-Baltmu-Timestamp, X-Baltmu-Nonce, X-Baltmu-Signature.
 */
class Authenticator {

	/**
	 * Allowed clock skew between nodes, in seconds.
	 */
	const MAX_TIMESTAMP_AGE = 300;

	/**
	 * Version tag at the top of the canonical string.
	 */
	const SIGNATURE_VERSION = 'BALTMU-HMAC-SHA256-V1';

	const HEADER_SITE_ID   = 'X-Baltmu-Site-Id';
	const HEADER_TIMESTAMP = 'X-Baltmu-Timestamp';
	const HEADER_NONCE     = 'X-Baltmu-Nonce';
	const HEADER_SIGNATURE = 'X-Baltmu-Signature';

	/**
	 * Object cache group.
	 */
	const CACHE_GROUP = 'baltoro-multisync';

	/**
	 * Decisions already made in this PHP request, keyed by request object.
	 *
	 * @var \SplObjectStorage|null
	 */
	private static $decisions = null;

	/**
	 * Builds the canonical string that is signed. Used by both sender and receiver.
	 *
	 * @param string     $method    HTTP method.
	 * @param string     $route     REST route (e.g. /baltmu/v1/sync/inventory).
	 * @param string     $site_id   Sender's site ID.
	 * @param int|string $timestamp UNIX timestamp.
	 * @param string     $nonce     Random per-request nonce.
	 * @param string     $body      Raw request body ('' for none).
	 * @return string
	 */
	public static function canonical_string( $method, $route, $site_id, $timestamp, $nonce, $body ) {
		return implode(
			"\n",
			array(
				self::SIGNATURE_VERSION,
				strtoupper( (string) $method ),
				self::normalize_route( $route ),
				(string) $site_id,
				(string) (int) $timestamp,
				(string) $nonce,
				hash( 'sha256', (string) $body ),
			)
		);
	}

	/**
	 * Computes the HMAC signature of a request. The single signing function used everywhere.
	 *
	 * @param string     $method    HTTP method.
	 * @param string     $route     REST route.
	 * @param string     $site_id   Sender's site ID.
	 * @param int|string $timestamp UNIX timestamp.
	 * @param string     $nonce     Random per-request nonce.
	 * @param string     $body      Raw request body.
	 * @param string     $secret    Per-pair secret (or pairing key).
	 * @return string Hex HMAC-SHA256.
	 */
	public static function compute_signature( $method, $route, $site_id, $timestamp, $nonce, $body, $secret ) {
		return hash_hmac( 'sha256', self::canonical_string( $method, $route, $site_id, $timestamp, $nonce, $body ), (string) $secret );
	}

	/**
	 * Normalizes a REST route: leading slash, no trailing slash, no query string.
	 *
	 * @param string $route Route.
	 * @return string
	 */
	public static function normalize_route( $route ) {
		$route = (string) $route;
		$pos   = strpos( $route, '?' );
		if ( false !== $pos ) {
			$route = substr( $route, 0, $pos );
		}
		return '/' . trim( $route, '/' );
	}

	/**
	 * Generates a random request nonce.
	 *
	 * @return string 32 hex characters.
	 */
	public static function generate_nonce() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Builds signed headers for a request using an explicit secret and sender ID.
	 *
	 * @param string $method  HTTP method.
	 * @param string $route   REST route.
	 * @param string $body    Raw body.
	 * @param string $secret  Signing secret.
	 * @param string $site_id Sender site ID. Defaults to this site's ID.
	 * @return array
	 */
	public static function build_headers( $method, $route, $body, $secret, $site_id = null ) {
		if ( null === $site_id ) {
			$site_id = self::get_local_site_id();
		}
		$timestamp = time();
		$nonce     = self::generate_nonce();

		return array(
			'Content-Type'         => 'application/json',
			self::HEADER_SITE_ID   => (string) $site_id,
			self::HEADER_TIMESTAMP => (string) $timestamp,
			self::HEADER_NONCE     => $nonce,
			self::HEADER_SIGNATURE => self::compute_signature( $method, $route, $site_id, $timestamp, $nonce, $body, $secret ),
		);
	}

	/**
	 * Builds signed headers for a request to a paired site.
	 *
	 * @param object $site   Target site. Needs `api_secret` (the per-pair secret): a row of the
	 *                       baltmu_sites table on the Primary, or the Primary object a Secondary
	 *                       builds from its baltmu_primary_* options.
	 * @param string $body   Raw request body (exactly the string that will be sent).
	 * @param string $method HTTP method.
	 * @param string $route  REST route, e.g. /baltmu/v1/sync/inventory.
	 * @return array Headers, including Content-Type.
	 */
	public static function sign_request_headers( $site, $body, $method = 'POST', $route = '' ) {
		$secret = ( is_object( $site ) && isset( $site->api_secret ) ) ? (string) $site->api_secret : '';
		return self::build_headers( $method, $route, (string) $body, $secret );
	}

	/**
	 * Sends a signed request to a paired site.
	 *
	 * @param object       $site    Target site (needs `url` and `api_secret`).
	 * @param string       $route   REST route, e.g. /baltmu/v1/sync/inventory.
	 * @param array|string $payload Body: an array is JSON-encoded. Ignored for GET.
	 * @param string       $method  HTTP method.
	 * @param int          $timeout Timeout in seconds.
	 * @return array|\WP_Error Response from wp_remote_request().
	 */
	public static function send_signed_request( $site, $route, $payload = array(), $method = 'POST', $timeout = 15, $query = array() ) {
		if ( ! is_object( $site ) || empty( $site->url ) || empty( $site->api_secret ) ) {
			return new \WP_Error( 'baltmu_missing_pair', __( 'This connection has no credentials. Pair the stores again.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$method = strtoupper( $method );
		$route  = self::normalize_route( $route );
		if ( 'GET' === $method ) {
			$body = '';
		} else {
			$body = is_string( $payload ) ? $payload : wp_json_encode( $payload );
		}

		$args = array(
			'method'      => $method,
			'headers'     => self::sign_request_headers( $site, $body, $method, $route ),
			'timeout'     => $timeout,
			'redirection' => 0,
		);
		if ( 'GET' !== $method ) {
			$args['body']        = $body;
			$args['data_format'] = 'body';
		}

		$url = self::build_rest_url( $site->url, $route );
		if ( ! empty( $query ) && is_array( $query ) ) {
			// Query args are not part of the signed string; only use them for read-only paging parameters.
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}

		return wp_remote_request( $url, $args );
	}

	/**
	 * Builds the REST URL for a route on a remote site.
	 *
	 * @param string $site_url Site home URL.
	 * @param string $route    REST route.
	 * @return string
	 */
	public static function build_rest_url( $site_url, $route ) {
		return rtrim( (string) $site_url, '/' ) . '/index.php?rest_route=' . self::normalize_route( $route );
	}


	/**
	 * REST permission callback: verifies an incoming signed request.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error True if the request is authentic, WP_Error otherwise.
	 */
	public function verify_request( $request ) {
		if ( ! $request instanceof \WP_REST_Request ) {
			return self::auth_error();
		}

		// WordPress may call a permission callback more than once for the same request (for
		// example rest_send_allow_header()). Replay protection makes a second check fail, so the
		// first result is reused for the same request object.
		if ( null === self::$decisions ) {
			self::$decisions = new \SplObjectStorage();
		}
		if ( ! self::$decisions->contains( $request ) ) {
			self::$decisions[ $request ] = self::check_request( $request );
		}
		return self::$decisions[ $request ];
	}

	/**
	 * Does the checks for verify_request().
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	private static function check_request( $request ) {

		$site_id   = (string) $request->get_header( self::HEADER_SITE_ID );
		$timestamp = (string) $request->get_header( self::HEADER_TIMESTAMP );
		$nonce     = (string) $request->get_header( self::HEADER_NONCE );
		$signature = strtolower( (string) $request->get_header( self::HEADER_SIGNATURE ) );

		if ( '' === $site_id || '' === $timestamp || '' === $nonce || '' === $signature ) {
			return new \WP_Error( 'baltmu_missing_auth', __( 'Missing authentication headers.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 401 ) );
		}

		if ( ! self::is_valid_site_id( $site_id ) || ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $signature ) || ! ctype_digit( $timestamp ) ) {
			return self::auth_error();
		}

		if ( abs( time() - (int) $timestamp ) > self::MAX_TIMESTAMP_AGE ) {
			return new \WP_Error( 'baltmu_stale_request', __( 'Request timestamp is outside the allowed window.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 401 ) );
		}

		$secret = self::get_secret_for_site_id( $site_id );
		if ( '' === $secret ) {
			return self::auth_error();
		}

		$expected = self::compute_signature( $request->get_method(), $request->get_route(), $site_id, $timestamp, $nonce, $request->get_body(), $secret );

		if ( ! hash_equals( $expected, $signature ) ) {
			return self::auth_error();
		}

		if ( ! self::remember_signature( $signature ) ) {
			return new \WP_Error( 'baltmu_replayed_request', __( 'This request has already been processed.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Returns the authenticated sender's site ID. Only meaningful after verify_request() passed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	public static function get_request_site_id( $request ) {
		return (string) $request->get_header( self::HEADER_SITE_ID );
	}

	/**
	 * Records a signature as used. Returns false if it was already seen in the replay window.
	 *
	 * @param string $signature Hex signature.
	 * @return bool True if this is the first time the signature is seen.
	 */
	public static function remember_signature( $signature ) {
		// A signature can be valid for MAX_TIMESTAMP_AGE either side of "now", so keep it for both halves.
		$ttl = ( 2 * self::MAX_TIMESTAMP_AGE ) + 60;

		// Recording and checking are one atomic INSERT on a unique key, so two concurrent
		// copies of the same signed request cannot both be accepted.
		return RequestGuard::claim( RequestGuard::key( 'rp', $signature ), $ttl );
	}

	/**
	 * Looks up the per-pair secret for an incoming site ID.
	 *
	 * - On a Secondary, only the configured Primary is accepted.
	 * - On the Primary, only Secondary rows with status 'active' are accepted.
	 * There is no fallback to this site's own ID.
	 *
	 * @param string $site_id Sender's site ID.
	 * @return string Secret, or '' if the sender is not a trusted, active peer.
	 */
	public static function get_secret_for_site_id( $site_id ) {
		$site_id = (string) $site_id;
		if ( '' === $site_id ) {
			return '';
		}

		$cache_key = self::secret_cache_key( $site_id );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$node_type = \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', '' );
		$secret    = '';

		if ( 'secondary' === $node_type ) {
			$primary_id = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_site_id', '' );
			if ( '' !== $primary_id && hash_equals( $primary_id, $site_id ) ) {
				$secret = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_api_secret', '' );
			}
		} elseif ( 'primary' === $node_type ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached below in the object cache; custom table.
			$secret = (string) $wpdb->get_var( $wpdb->prepare( "SELECT api_secret FROM %i WHERE api_key = %s AND status = 'active' AND site_type = 'secondary' LIMIT 1", $wpdb->prefix . 'baltmu_sites', $site_id ) );
		}

		if ( '' !== $secret ) {
			wp_cache_set( $cache_key, $secret, self::CACHE_GROUP, HOUR_IN_SECONDS );
		}

		return $secret;
	}

	/**
	 * Clears the cached secret for a site ID. Call whenever a site is edited, deleted,
	 * disconnected or re-paired.
	 *
	 * @param string $site_id Site ID (api_key).
	 */
	public static function flush_secret_cache( $site_id ) {
		if ( '' !== (string) $site_id ) {
			wp_cache_delete( self::secret_cache_key( $site_id ), self::CACHE_GROUP );
		}
	}

	/**
	 * Checks the format of a site ID.
	 *
	 * @param string $site_id Site ID.
	 * @return bool
	 */
	public static function is_valid_site_id( $site_id ) {
		return is_string( $site_id ) && (bool) preg_match( '/^[A-Za-z0-9-]{8,64}$/', $site_id );
	}

	/**
	 * Returns this site's ID, creating one if needed.
	 *
	 * @return string
	 */
	public static function get_local_site_id() {
		$site_id = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_site_id', '' );
		if ( '' === $site_id ) {
			$site_id = wp_generate_uuid4();
			\Baltmu\Utils\Cache::update_option( 'baltmu_site_id', $site_id );
		}
		return $site_id;
	}

	/**
	 * Object cache key for a site's secret.
	 *
	 * @param string $site_id Site ID.
	 * @return string
	 */
	private static function secret_cache_key( $site_id ) {
		return 'baltmu_secret_' . md5( (string) $site_id );
	}

	/**
	 * Generic authentication error. Never reveals which check failed or any secret.
	 *
	 * @return \WP_Error
	 */
	private static function auth_error() {
		return new \WP_Error( 'baltmu_unauthorized', __( 'Request could not be authenticated.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 401 ) );
	}
}

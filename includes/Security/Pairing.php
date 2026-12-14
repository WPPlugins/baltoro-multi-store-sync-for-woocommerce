<?php
/**
 * Invite-code pairing between a Primary and a Secondary store.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Invite-code pairing.
 *
 * 1. An admin on the Primary creates an invite. It has a random 64-bit ID and a random 128-bit
 *    token, lasts 15 minutes and can be used once. The Primary keeps only
 *    pair_key = HMAC-SHA256( 'baltmu-pair', key = token ), wrapped with a key derived from
 *    wp_salt(). The admin is shown a "connection key" once:
 *    "BALTMU1." . base64url( JSON { v:1, u:<primary home URL>, i:<invite ID>, t:<token> } ).
 * 2. The admin on the Secondary pastes the connection key. The Secondary generates a random
 *    256-bit secret share and POSTs to the Primary's /baltmu/v1/sync/connect/request with JSON
 *    { site_id, url, nickname, invite_id, secret }. The request is signed with the normal
 *    canonical scheme (see Authenticator), using pair_key as the secret.
 *    The token itself is never sent.
 * 3. The Primary checks that the invite exists, has not expired and has not been used, and that
 *    the signature matches (hash_equals). It then deletes the invite (single use) and generates
 *    its own 256-bit secret share. It stores the Secondary as 'active' with
 *    pair_secret = HMAC-SHA256( "baltmu-pair-secret-v1\n" . secondary_share, key = primary_share )
 *    and responds with { status, primary_site_id, nickname, secret: primary_share, signature },
 *    where signature = HMAC-SHA256( "BALTMU-PAIR-RESPONSE-V1\n" . secondary_site_id . "\n" .
 *    primary_site_id . "\n" . primary_share . "\n" . invite_id, key = pair_key ).
 * 4. The Secondary checks the response signature, works out the same pair_secret, and saves the
 *    Primary's URL, site ID and pair_secret.
 */
class Pairing {

	const INVITE_TTL          = 900; // 15 minutes.
	const INVITE_OPTION       = 'baltmu_invite_';
	const INVITE_INDEX_OPTION = 'baltmu_invite_index';
	const KEY_PREFIX          = 'BALTMU1.';
	const ROUTE               = '/baltmu/v1/sync/connect/request';
	const MAX_FAILURES        = 5;
	const FAILURE_WINDOW      = 900; // 15 minutes.

	/**
	 * Pairing keys of invites consumed during this request, keyed by invite ID.
	 * Filled by the permission callback and read by the endpoint callback.
	 *
	 * @var array
	 */
	private static $verified = array();

	/**
	 * Permission decisions already made in this PHP request, keyed by request object.
	 *
	 * @var \SplObjectStorage|null
	 */
	private static $decisions = null;

	/* ---------------------------------------------------------------------
	 * Primary: invites.
	 * ------------------------------------------------------------------- */

	/**
	 * Creates a one-time invite and returns the connection key (shown to the admin once).
	 *
	 * @return string Connection key.
	 */
	public static function create_invite() {
		self::purge_expired_invites();

		$invite_id = bin2hex( random_bytes( 8 ) );
		$token     = bin2hex( random_bytes( 16 ) );
		$pair_key  = self::derive_pair_key( $token );
		$expires   = time() + self::INVITE_TTL;

		add_option(
			self::INVITE_OPTION . $invite_id,
			array(
				'wrapped'    => self::wrap_key( $pair_key, $invite_id ),
				'expires'    => $expires,
				'created_by' => get_current_user_id(),
			),
			'',
			false
		);

		$index               = self::get_index();
		$index[ $invite_id ] = $expires;
		update_option( self::INVITE_INDEX_OPTION, $index, false );

		$data = wp_json_encode(
			array(
				'v' => 1,
				'u' => home_url( '/' ),
				'i' => $invite_id,
				't' => $token,
			)
		);

		return self::KEY_PREFIX . self::base64url_encode( $data );
	}

	/**
	 * Number of invites that have not expired yet.
	 *
	 * @return int
	 */
	public static function count_active_invites() {
		self::purge_expired_invites();
		return count( self::get_index() );
	}

	/**
	 * Deletes all outstanding invites.
	 */
	public static function revoke_all_invites() {
		foreach ( array_keys( self::get_index() ) as $invite_id ) {
			delete_option( self::INVITE_OPTION . $invite_id );
		}
		delete_option( self::INVITE_INDEX_OPTION );
	}

	/**
	 * Removes expired invites.
	 */
	private static function purge_expired_invites() {
		$index   = self::get_index();
		$changed = false;
		foreach ( $index as $invite_id => $expires ) {
			if ( (int) $expires < time() ) {
				delete_option( self::INVITE_OPTION . $invite_id );
				unset( $index[ $invite_id ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( self::INVITE_INDEX_OPTION, $index, false );
		}
	}

	/**
	 * Invite index: invite ID => expiry timestamp.
	 *
	 * @return array
	 */
	private static function get_index() {
		$index = get_option( self::INVITE_INDEX_OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	/* ---------------------------------------------------------------------
	 * Primary: connect/request endpoint.
	 * ------------------------------------------------------------------- */

	/**
	 * Permission callback for POST /baltmu/v1/sync/connect/request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function verify_pair_request( $request ) {
		// WordPress may call a permission callback more than once for the same request (for
		// example rest_send_allow_header()). This check has side effects (it consumes the
		// invite and counts failures), so it runs once per request and the result is reused.
		if ( null === self::$decisions ) {
			self::$decisions = new \SplObjectStorage();
		}
		if ( ! self::$decisions->contains( $request ) ) {
			self::$decisions[ $request ] = self::check_pair_request( $request );
		}
		return self::$decisions[ $request ];
	}

	/**
	 * Does the checks for verify_pair_request().
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	private static function check_pair_request( $request ) {
		$ip = self::client_ip();

		if ( self::failure_count( $ip ) >= self::MAX_FAILURES ) {
			return new \WP_Error( 'baltmu_too_many_attempts', __( 'Too many failed pairing attempts. Please wait 15 minutes and try again.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 429 ) );
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return self::reject( $ip, 'malformed body' );
		}

		$site_id   = isset( $params['site_id'] ) ? (string) $params['site_id'] : '';
		$invite_id = isset( $params['invite_id'] ) ? (string) $params['invite_id'] : '';
		$share     = isset( $params['secret'] ) ? (string) $params['secret'] : '';
		$url       = isset( $params['url'] ) ? (string) $params['url'] : '';

		$header_site = (string) $request->get_header( Authenticator::HEADER_SITE_ID );
		$timestamp   = (string) $request->get_header( Authenticator::HEADER_TIMESTAMP );
		$nonce       = (string) $request->get_header( Authenticator::HEADER_NONCE );
		$signature   = strtolower( (string) $request->get_header( Authenticator::HEADER_SIGNATURE ) );

		if ( ! Authenticator::is_valid_site_id( $site_id ) || ! hash_equals( $site_id, $header_site )
			|| ! preg_match( '/^[a-f0-9]{16}$/', $invite_id )
			|| ! preg_match( '/^[a-f0-9]{64}$/', $share )
			|| ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $nonce )
			|| ! preg_match( '/^[a-f0-9]{64}$/', $signature )
			|| ! ctype_digit( $timestamp )
			|| ! self::is_valid_site_url( $url ) ) {
			return self::reject( $ip, 'missing or invalid fields' );
		}

		if ( abs( time() - (int) $timestamp ) > Authenticator::MAX_TIMESTAMP_AGE ) {
			return self::reject( $ip, 'stale timestamp' );
		}

		$invite = get_option( self::INVITE_OPTION . $invite_id );
		if ( ! is_array( $invite ) || empty( $invite['wrapped'] ) || empty( $invite['expires'] ) ) {
			return self::reject( $ip, 'unknown or already used invite' );
		}
		if ( (int) $invite['expires'] < time() ) {
			delete_option( self::INVITE_OPTION . $invite_id );
			return self::reject( $ip, 'expired invite' );
		}

		$pair_key = self::unwrap_key( $invite['wrapped'], $invite_id );
		$expected = Authenticator::compute_signature( $request->get_method(), $request->get_route(), $site_id, $timestamp, $nonce, $request->get_body(), $pair_key );
		if ( ! hash_equals( $expected, $signature ) ) {
			return self::reject( $ip, 'bad signature' );
		}

		// Consume the invite. delete_option() only returns true for the request that actually
		// deleted the row, so two concurrent requests cannot both use the same invite.
		if ( ! delete_option( self::INVITE_OPTION . $invite_id ) ) {
			return self::reject( $ip, 'invite already used' );
		}
		$index = self::get_index();
		unset( $index[ $invite_id ] );
		update_option( self::INVITE_INDEX_OPTION, $index, false );

		self::$verified[ $invite_id ] = $pair_key;
		return true;
	}

	/**
	 * Endpoint callback for POST /baltmu/v1/sync/connect/request (runs after verify_pair_request()).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_pair_request( $request ) {
		$params    = $request->get_json_params();
		$invite_id = (string) $params['invite_id'];
		if ( empty( self::$verified[ $invite_id ] ) ) {
			return new \WP_Error( 'baltmu_unauthorized', __( 'Pairing request rejected.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 403 ) );
		}
		$pair_key = self::$verified[ $invite_id ];
		unset( self::$verified[ $invite_id ] );

		$site_id         = (string) $params['site_id'];
		$url             = untrailingslashit( esc_url_raw( (string) $params['url'] ) );
		$nickname        = isset( $params['nickname'] ) ? mb_substr( sanitize_text_field( (string) $params['nickname'] ), 0, 100 ) : '';
		$secondary_share = (string) $params['secret'];
		$primary_share   = bin2hex( random_bytes( 32 ) );
		$pair_secret     = self::derive_pair_secret( $primary_share, $secondary_share );

		global $wpdb;
		$table = $wpdb->prefix . 'baltmu_sites';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; write path.
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, api_key FROM %i WHERE api_key = %s OR url = %s OR url = %s LIMIT 1', $table, $site_id, $url, trailingslashit( $url ) ) );

		$data = array(
			'url'        => $url,
			'nickname'   => $nickname,
			'site_type'  => 'secondary',
			'api_key'    => $site_id,
			'api_secret' => $pair_secret,
			'status'     => 'active',
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; write path.
			$saved = false !== $wpdb->update( $table, $data, array( 'id' => (int) $existing->id ), array( '%s', '%s', '%s', '%s', '%s', '%s' ), array( '%d' ) );
			Authenticator::flush_secret_cache( $existing->api_key );
			wp_cache_delete( 'baltmu_site_' . (int) $existing->id, Authenticator::CACHE_GROUP );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; write path.
			$saved = (bool) $wpdb->insert( $table, $data, array( '%s', '%s', '%s', '%s', '%s', '%s' ) );
		}

		if ( ! $saved ) {
			self::log( 'failed', __( 'Pairing request was valid but the connection could not be saved.', 'baltoro-multi-store-sync-for-woocommerce' ) );
			return new \WP_Error( 'baltmu_pair_save_failed', __( 'The Primary store could not save the connection.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 500 ) );
		}

		Authenticator::flush_secret_cache( $site_id );
		self::flush_site_list_caches();

		$primary_site_id = Authenticator::get_local_site_id();

		/* translators: 1: Secondary store nickname, 2: Secondary store URL. */
		self::log( 'success', sprintf( __( 'Secondary store "%1$s" (%2$s) paired using an invite.', 'baltoro-multi-store-sync-for-woocommerce' ), $nickname, $url ) );

		return new \WP_REST_Response(
			array(
				'status'          => 'success',
				'primary_site_id' => $primary_site_id,
				'nickname'        => get_bloginfo( 'name' ),
				'secret'          => $primary_share,
				'signature'       => self::response_signature( $site_id, $primary_site_id, $primary_share, $invite_id, $pair_key ),
			),
			200
		);
	}

	/* ---------------------------------------------------------------------
	 * Secondary: connect using a connection key.
	 * ------------------------------------------------------------------- */

	/**
	 * Pairs this Secondary with the Primary described by a connection key.
	 *
	 * @param string $connection_key Key pasted by the admin.
	 * @return true|\WP_Error
	 */
	public static function connect_with_key( $connection_key ) {
		$parsed = self::parse_connection_key( $connection_key );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		if ( 'primary' === \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', '' ) ) {
			return new \WP_Error( 'baltmu_wrong_role', __( 'This store is set up as a Primary. Only Secondary stores can connect to a Primary.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$primary_url = $parsed['url'];
		if ( 0 !== strpos( $primary_url, 'https://' ) && ! self::allow_insecure_http() ) {
			return new \WP_Error( 'baltmu_insecure_url', __( 'The Primary store must use HTTPS.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$pair_key        = self::derive_pair_key( $parsed['token'] );
		$site_id         = Authenticator::get_local_site_id();
		$secondary_share = bin2hex( random_bytes( 32 ) );

		$body = wp_json_encode(
			array(
				'site_id'   => $site_id,
				'url'       => home_url( '/' ),
				'nickname'  => get_bloginfo( 'name' ),
				'invite_id' => $parsed['invite_id'],
				'secret'    => $secondary_share,
			)
		);

		$response = wp_remote_post(
			Authenticator::build_rest_url( $primary_url, self::ROUTE ),
			array(
				'headers'     => Authenticator::build_headers( 'POST', self::ROUTE, $body, $pair_key, $site_id ),
				'body'        => $body,
				'data_format' => 'body',
				'timeout'     => 20,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'baltmu_pair_unreachable', __( 'Could not reach the Primary store. Check that its address is correct and that it is online.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $data ) || ! isset( $data['status'] ) || 'success' !== $data['status'] ) {
			if ( 429 === $code ) {
				return new \WP_Error( 'baltmu_pair_rate_limited', __( 'The Primary store is blocking pairing attempts from this server for 15 minutes after too many failures.', 'baltoro-multi-store-sync-for-woocommerce' ) );
			}
			if ( 404 === $code ) {
				return new \WP_Error( 'baltmu_pair_not_primary', __( 'The Primary store did not accept pairing requests. Make sure it is set up as a Primary and runs the same plugin version.', 'baltoro-multi-store-sync-for-woocommerce' ) );
			}
			/* translators: %d: HTTP status code. */
			return new \WP_Error( 'baltmu_pair_rejected', sprintf( __( 'The Primary store rejected the connection key (HTTP %d). It may have expired or already been used; create a new one.', 'baltoro-multi-store-sync-for-woocommerce' ), $code ) );
		}

		$primary_site_id = isset( $data['primary_site_id'] ) ? (string) $data['primary_site_id'] : '';
		$primary_share   = isset( $data['secret'] ) ? (string) $data['secret'] : '';
		$signature       = isset( $data['signature'] ) ? strtolower( (string) $data['signature'] ) : '';

		if ( ! Authenticator::is_valid_site_id( $primary_site_id ) || ! preg_match( '/^[a-f0-9]{64}$/', $primary_share ) || ! preg_match( '/^[a-f0-9]{64}$/', $signature ) ) {
			return new \WP_Error( 'baltmu_pair_bad_response', __( 'The Primary store sent an invalid response.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$expected = self::response_signature( $site_id, $primary_site_id, $primary_share, $parsed['invite_id'], $pair_key );
		if ( ! hash_equals( $expected, $signature ) ) {
			return new \WP_Error( 'baltmu_pair_bad_response', __( 'The Primary store\'s response could not be verified.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$old_primary = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_site_id', '' );
		Authenticator::flush_secret_cache( $old_primary );
		Authenticator::flush_secret_cache( $primary_site_id );

		\Baltmu\Utils\Cache::update_option( 'baltmu_primary_url', esc_url_raw( untrailingslashit( $primary_url ) ) );
		\Baltmu\Utils\Cache::update_option( 'baltmu_primary_site_id', $primary_site_id );
		\Baltmu\Utils\Cache::update_option( 'baltmu_primary_api_secret', self::derive_pair_secret( $primary_share, $secondary_share ) );
		\Baltmu\Utils\Cache::update_option( 'baltmu_primary_nickname', isset( $data['nickname'] ) ? mb_substr( sanitize_text_field( (string) $data['nickname'] ), 0, 100 ) : '' );
		\Baltmu\Utils\Cache::update_option( 'baltmu_node_type', 'secondary' );

		return true;
	}

	/**
	 * Clears this Secondary's Primary connection.
	 */
	public static function forget_primary() {
		Authenticator::flush_secret_cache( (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_site_id', '' ) );
		\Baltmu\Utils\Cache::delete_option( 'baltmu_primary_url' );
		\Baltmu\Utils\Cache::delete_option( 'baltmu_primary_site_id' );
		\Baltmu\Utils\Cache::delete_option( 'baltmu_primary_api_secret' );
		\Baltmu\Utils\Cache::delete_option( 'baltmu_primary_nickname' );
	}

	/**
	 * Builds the Primary "site" object used to sign requests from this Secondary.
	 *
	 * @return object|null
	 */
	public static function get_primary_site() {
		$primary             = new \stdClass();
		$primary->id         = 0;
		$primary->url        = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_url', '' );
		$primary->api_key    = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_site_id', '' );
		$primary->api_secret = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_primary_api_secret', '' );

		if ( '' === $primary->url || '' === $primary->api_key || '' === $primary->api_secret ) {
			return null;
		}
		return $primary;
	}

	/**
	 * Decodes and validates a connection key.
	 *
	 * @param string $connection_key Key.
	 * @return array|\WP_Error { url, invite_id, token }.
	 */
	public static function parse_connection_key( $connection_key ) {
		$invalid        = new \WP_Error( 'baltmu_invalid_key', __( 'The connection key is not valid. Copy it again from the Primary store\'s Connections page.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		$connection_key = preg_replace( '/\s+/', '', (string) $connection_key );

		if ( 0 !== strpos( $connection_key, self::KEY_PREFIX ) || strlen( $connection_key ) > 2048 ) {
			return $invalid;
		}

		$json = self::base64url_decode( substr( $connection_key, strlen( self::KEY_PREFIX ) ) );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		if ( ! is_array( $data ) || ! isset( $data['v'], $data['u'], $data['i'], $data['t'] ) || 1 !== (int) $data['v'] ) {
			return $invalid;
		}

		$url = esc_url_raw( (string) $data['u'], array( 'http', 'https' ) );
		if ( ! self::is_valid_site_url( $url ) || ! preg_match( '/^[a-f0-9]{16}$/', (string) $data['i'] ) || ! preg_match( '/^[a-f0-9]{32}$/', (string) $data['t'] ) ) {
			return $invalid;
		}

		return array(
			'url'       => $url,
			'invite_id' => (string) $data['i'],
			'token'     => (string) $data['t'],
		);
	}

	/* ---------------------------------------------------------------------
	 * Crypto helpers.
	 * ------------------------------------------------------------------- */

	/**
	 * Key used to sign the pairing request: HMAC-SHA256( 'baltmu-pair', key = token ).
	 *
	 * @param string $token Invite token.
	 * @return string Hex key.
	 */
	public static function derive_pair_key( $token ) {
		return hash_hmac( 'sha256', 'baltmu-pair', (string) $token );
	}

	/**
	 * Per-pair secret both stores compute from their two shares.
	 *
	 * @param string $primary_share   Primary's share (hex).
	 * @param string $secondary_share Secondary's share (hex).
	 * @return string Hex secret.
	 */
	public static function derive_pair_secret( $primary_share, $secondary_share ) {
		return hash_hmac( 'sha256', "baltmu-pair-secret-v1\n" . $secondary_share, (string) $primary_share );
	}

	/**
	 * Signature over the pairing response, so the Secondary knows it came from the invite's issuer.
	 *
	 * @param string $secondary_site_id Secondary site ID.
	 * @param string $primary_site_id   Primary site ID.
	 * @param string $primary_share     Primary's share.
	 * @param string $invite_id         Invite ID.
	 * @param string $pair_key          Pairing key.
	 * @return string
	 */
	private static function response_signature( $secondary_site_id, $primary_site_id, $primary_share, $invite_id, $pair_key ) {
		return hash_hmac( 'sha256', "BALTMU-PAIR-RESPONSE-V1\n" . $secondary_site_id . "\n" . $primary_site_id . "\n" . $primary_share . "\n" . $invite_id, $pair_key );
	}

	/**
	 * Wraps the pairing key so that the stored value is useless without the site's salts.
	 *
	 * @param string $pair_key  Hex key (64 chars).
	 * @param string $invite_id Invite ID.
	 * @return string Hex.
	 */
	private static function wrap_key( $pair_key, $invite_id ) {
		return bin2hex( hex2bin( $pair_key ) ^ self::wrapping_pad( $invite_id ) );
	}

	/**
	 * Reverses wrap_key().
	 *
	 * @param string $wrapped   Hex.
	 * @param string $invite_id Invite ID.
	 * @return string Hex pairing key.
	 */
	private static function unwrap_key( $wrapped, $invite_id ) {
		if ( ! is_string( $wrapped ) || ! preg_match( '/^[a-f0-9]{64}$/', $wrapped ) ) {
			return '';
		}
		return bin2hex( hex2bin( $wrapped ) ^ self::wrapping_pad( $invite_id ) );
	}

	/**
	 * 32-byte pad derived from wp_salt() and the invite ID.
	 *
	 * @param string $invite_id Invite ID.
	 * @return string Binary.
	 */
	private static function wrapping_pad( $invite_id ) {
		return hash_hmac( 'sha256', 'baltmu-invite|' . $invite_id, wp_salt( 'auth' ), true );
	}

	/**
	 * Base64url encode.
	 *
	 * @param string $data Data.
	 * @return string
	 */
	private static function base64url_encode( $data ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes the connection key the admin copies; not obfuscation.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $data Data.
	 * @return string|false
	 */
	private static function base64url_decode( $data ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $data ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the connection key the admin pasted; not obfuscation.
		return base64_decode( strtr( $data, '-_', '+/' ), true );
	}

	/* ---------------------------------------------------------------------
	 * Misc.
	 * ------------------------------------------------------------------- */

	/**
	 * Checks that a value is an absolute http(s) URL with a host and no credentials.
	 *
	 * wp_http_validate_url() is not used because it rejects non-standard ports and private
	 * addresses, which are common for stores on a LAN or during development.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_valid_site_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 255 || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && ! empty( $parts['host'] ) && isset( $parts['scheme'] ) && in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
	}

	/**
	 * Whether plain-HTTP Primary URLs are allowed (local/development sites only, or via filter).
	 *
	 * @return bool
	 */
	private static function allow_insecure_http() {
		$allow = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );

		/**
		 * Filters whether a Secondary may pair with a Primary over plain HTTP.
		 *
		 * The pairing response carries secret material, so HTTPS is required by default
		 * except on 'local' and 'development' environments.
		 *
		 * @param bool $allow Whether HTTP is allowed.
		 */
		return (bool) apply_filters( 'baltmu_allow_insecure_pairing', $allow );
	}

	/**
	 * Records a failed pairing attempt and returns a generic error.
	 *
	 * @param string $ip     Client IP.
	 * @param string $reason Internal reason (logged, never returned).
	 * @return \WP_Error
	 */
	private static function reject( $ip, $reason ) {
		// One row per failure, written atomically, so parallel attempts cannot overwrite
		// each other's count the way a read-increment-write counter could.
		RequestGuard::add_hit( self::failure_key( $ip ), self::FAILURE_WINDOW );
		$count = self::failure_count( $ip );

		// Log only the first failure from an IP in each rate-limit window, so a flood of bad
		// requests cannot grow the sync log. Later failures only increase the counter.
		if ( 1 === $count ) {
			/* translators: 1: IP address, 2: reason. */
			self::log( 'failed', sprintf( __( 'Rejected pairing request from %1$s: %2$s. Further failures from this address in the next 15 minutes are counted but not logged.', 'baltoro-multi-store-sync-for-woocommerce' ), $ip, $reason ) );
		}

		return new \WP_Error( 'baltmu_pair_rejected', __( 'Pairing request rejected.', 'baltoro-multi-store-sync-for-woocommerce' ), array( 'status' => 403 ) );
	}

	/**
	 * Failed attempts from an IP in the current window.
	 *
	 * @param string $ip IP.
	 * @return int
	 */
	private static function failure_count( $ip ) {
		return RequestGuard::count_hits( self::failure_key( $ip ) );
	}

	/**
	 * Guard bucket for an IP's failed attempts.
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	private static function failure_key( $ip ) {
		return RequestGuard::key( 'pairfail', $ip );
	}

	/**
	 * The connecting client's IP. Uses REMOTE_ADDR only, because forwarding headers can be spoofed.
	 *
	 * @return string
	 */
	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	/**
	 * Writes a pairing event to the sync log.
	 *
	 * @param string $status  'success' or 'failed'.
	 * @param string $message Message.
	 */
	private static function log( $status, $message ) {
		if ( class_exists( '\Baltmu\Jobs\SyncJob' ) ) {
			\Baltmu\Jobs\SyncJob::log_sync_event( 0, 'pairing', $status, sanitize_text_field( $message ) );
		}
	}

	/**
	 * Clears caches that hold the list of connected sites.
	 */
	public static function flush_site_list_caches() {
		wp_cache_delete( 'baltmu_sites_list', Authenticator::CACHE_GROUP );
		wp_cache_delete( 'baltmu_active_secondary_sites', Authenticator::CACHE_GROUP );
		delete_transient( 'baltmu_dashboard_metrics_primary' );
		delete_transient( 'baltmu_main_dashboard_data' );
	}
}

<?php
/**
 * Atomic one-time claims and counters, backed by a table with a unique key.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Race-safe guards for the REST endpoints.
 *
 * Every guard is one row in `{prefix}baltmu_request_guard`, whose primary key is the guard
 * key. Rows are written with a single `INSERT IGNORE`, so when several requests try to
 * claim the same key at the same time the database lets exactly one of them insert the row.
 * There is no separate "check, then write" step that two requests could both pass.
 *
 * Used for:
 * - the replay cache of signed requests (a signature may be accepted once);
 * - short locks so the same order or product is not imported twice in parallel;
 * - the failed-pairing counter (one row per failure, so no increment can be lost).
 */
class RequestGuard {

	/**
	 * Table name without the WordPress prefix.
	 */
	const TABLE = 'baltmu_request_guard';

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Builds a fixed-length key from a namespace and any string.
	 *
	 * @param string $scope Short namespace, e.g. 'rp' or 'order'.
	 * @param string $value Value to hash.
	 * @return string
	 */
	public static function key( $scope, $value ) {
		return substr( sanitize_key( $scope ), 0, 12 ) . ':' . hash( 'sha256', (string) $value );
	}

	/**
	 * Claims a key for $ttl seconds.
	 *
	 * Returns true for exactly one caller while the claim is live. An expired claim is
	 * removed first, so it can be claimed again.
	 *
	 * @param string $key Key from key().
	 * @param int    $ttl Lifetime in seconds.
	 * @return bool True if this caller now holds the key.
	 */
	public static function claim( $key, $ttl ) {
		global $wpdb;
		$now = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; must hit the database to be atomic.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE guard_key = %s AND expires_at < %d', self::table(), $key, $now ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; must hit the database to be atomic.
		$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (guard_key, expires_at) VALUES (%s, %d)', self::table(), $key, $now + max( 1, (int) $ttl ) ) );

		// Exactly one row is inserted for the first caller; a duplicate key inserts none.
		// If the query fails (false), the claim is refused, so the guard fails closed.
		return 1 === (int) $inserted;
	}

	/**
	 * Releases a key claimed with claim().
	 *
	 * @param string $key Key.
	 */
	public static function release( $key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE guard_key = %s', self::table(), $key ) );
	}

	/**
	 * Records one hit in a bucket (one row per hit, so concurrent hits are all counted).
	 *
	 * @param string $bucket Bucket key from key().
	 * @param int    $ttl    How long the hit counts, in seconds.
	 */
	public static function add_hit( $bucket, $ttl ) {
		self::claim( $bucket . ':' . bin2hex( random_bytes( 8 ) ), $ttl );
	}

	/**
	 * Number of live hits in a bucket.
	 *
	 * @param string $bucket Bucket key from key().
	 * @return int
	 */
	public static function count_hits( $bucket ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; a cached count would defeat the rate limit.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE guard_key LIKE %s AND expires_at >= %d', self::table(), $wpdb->esc_like( $bucket . ':' ) . '%', time() ) );
	}

	/**
	 * Deletes expired rows (run daily by the log pruner).
	 */
	public static function prune() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table clean-up.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', self::table(), time() ) );
	}
}

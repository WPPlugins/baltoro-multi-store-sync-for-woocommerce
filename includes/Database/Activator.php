<?php

namespace Baltmu\Database;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Fired during plugin activation.
 */
class Activator
{

	/**
	 * Database schema version. Bump it whenever a table changes, so maybe_upgrade() runs dbDelta again.
	 */
	const DB_VERSION = '2';

	/**
	 * Option that stores the installed schema version.
	 */
	const DB_VERSION_OPTION = 'baltmu_db_version';

	/**
	 * Creates or updates the tables when the stored schema version is older than DB_VERSION.
	 *
	 * Covers sites that update the plugin files without re-activating it.
	 */
	public static function maybe_upgrade()
	{
		if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
			self::activate();
		}
	}

	/**
	 * Creates the required custom database tables via dbDelta.
	 */
	public static function activate()
	{
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		// Table: Sites (Primary or Secondary nodes)
		$table_sites = $wpdb->prefix . 'baltmu_sites';
		$sql_sites = "CREATE TABLE $table_sites (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			url varchar(255) NOT NULL,
			nickname varchar(255) DEFAULT '',
			site_type varchar(20) NOT NULL DEFAULT 'secondary',
			api_key varchar(100) NOT NULL,
			api_secret varchar(255) NOT NULL,
			status varchar(50) NOT NULL DEFAULT 'active',
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			last_sync datetime DEFAULT '1970-01-01 00:00:00' NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url (url)
		) $charset_collate;";

		// Table: Sync Logs
		$table_sync_logs = $wpdb->prefix . 'baltmu_sync_logs';
		$sql_sync_logs = "CREATE TABLE $table_sync_logs (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			job_id bigint(20) DEFAULT 0 NOT NULL,
			target_site_id bigint(20) DEFAULT 0 NOT NULL,
			event_type varchar(100) NOT NULL,
			status varchar(50) NOT NULL,
			payload longtext,
			error_message text,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY target_site_id (target_site_id)
		) $charset_collate;";

		// Table: Product Overrides (Per-Secondary customization)
		$table_product_overrides = $wpdb->prefix . 'baltmu_product_overrides';
		$sql_product_overrides = "CREATE TABLE $table_product_overrides (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			product_id bigint(20) NOT NULL,
			site_id bigint(20) NOT NULL,
			override_data longtext NOT NULL,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY product_site (product_id, site_id)
		) $charset_collate;";

		// Table: Dead Letter Queue
		$table_dead_letter = $wpdb->prefix . 'baltmu_dead_letter';
		$sql_dead_letter = "CREATE TABLE $table_dead_letter (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			original_job_id bigint(20) NOT NULL,
			queue_name varchar(100) NOT NULL,
			payload longtext NOT NULL,
			failure_reason text NOT NULL,
			failed_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";

		// Table: Request guard (replay cache, import locks, rate-limit hits). The primary key
		// makes every claim a single atomic insert; see Baltmu\Security\RequestGuard.
		$table_request_guard = $wpdb->prefix . 'baltmu_request_guard';
		$sql_request_guard = "CREATE TABLE $table_request_guard (
			guard_key varchar(100) NOT NULL,
			expires_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (guard_key),
			KEY expires_at (expires_at)
		) $charset_collate;";

		dbDelta($sql_sites);
		dbDelta($sql_sync_logs);
		dbDelta($sql_product_overrides);
		dbDelta($sql_dead_letter);
		dbDelta($sql_request_guard);

		update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
	}
}

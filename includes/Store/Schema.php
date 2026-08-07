<?php
/**
 * Database schema for the local Crowdin mirror.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Store;

defined( 'ABSPATH' ) || exit;

class Schema {

	/**
	 * Bump when table definitions change so existing installs re-run dbDelta.
	 */
	const DB_VERSION = 3;

	/**
	 * Give up on a row after this many consecutive push failures, so a permanently
	 * rejected string cannot occupy the queue forever.
	 */
	const MAX_PUSH_ATTEMPTS = 5;

	const OPTION_DB_VERSION = 'crl_db_version';

	public static function locales_table() {
		global $wpdb;
		return $wpdb->prefix . 'crl_locales';
	}

	public static function strings_table() {
		global $wpdb;
		return $wpdb->prefix . 'crl_strings';
	}

	public static function translations_table() {
		global $wpdb;
		return $wpdb->prefix . 'crl_translations';
	}

	/**
	 * Create or upgrade tables. Safe to call repeatedly.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$locales = self::locales_table();
		$strings = self::strings_table();
		$trans   = self::translations_table();

		// url_slug is nullable on purpose: when two Crowdin locales derive the same
		// two-letter code (pt-BR / pt-PT) we leave the slug NULL and flag the conflict
		// rather than silently letting one shadow the other. MySQL permits multiple
		// NULLs under a UNIQUE index, which is exactly the behaviour we want.
		$sql = array();

		$sql[] = "CREATE TABLE {$locales} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			crowdin_id varchar(32) NOT NULL,
			name varchar(191) NOT NULL DEFAULT '',
			two_letters varchar(8) NOT NULL DEFAULT '',
			url_slug varchar(32) DEFAULT NULL,
			wp_locale varchar(32) NOT NULL DEFAULT '',
			text_direction varchar(3) NOT NULL DEFAULT 'ltr',
			is_source tinyint(1) NOT NULL DEFAULT 0,
			is_active tinyint(1) NOT NULL DEFAULT 1,
			has_slug_conflict tinyint(1) NOT NULL DEFAULT 0,
			sort_order int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY crowdin_id (crowdin_id),
			UNIQUE KEY url_slug (url_slug),
			KEY is_active (is_active)
		) {$charset};";

		$sql[] = "CREATE TABLE {$strings} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			crowdin_id bigint(20) unsigned DEFAULT NULL,
			identifier varchar(191) NOT NULL,
			source_text longtext NOT NULL,
			context text NOT NULL,
			post_id bigint(20) unsigned DEFAULT NULL,
			field varchar(64) DEFAULT NULL,
			push_state varchar(20) NOT NULL DEFAULT 'pending',
			push_error text NOT NULL,
			push_attempts int(11) NOT NULL DEFAULT 0,
			source_updated_at datetime DEFAULT NULL,
			synced_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identifier (identifier),
			KEY crowdin_id (crowdin_id),
			KEY post_field (post_id,field),
			KEY push_state (push_state)
		) {$charset};";

		$sql[] = "CREATE TABLE {$trans} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			string_id bigint(20) unsigned NOT NULL,
			locale varchar(32) NOT NULL,
			value longtext NOT NULL,
			crowdin_translation_id bigint(20) unsigned DEFAULT NULL,
			is_approved tinyint(1) NOT NULL DEFAULT 0,
			push_state varchar(20) NOT NULL DEFAULT 'synced',
			push_error text NOT NULL,
			push_attempts int(11) NOT NULL DEFAULT 0,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY string_locale (string_id,locale),
			KEY locale (locale),
			KEY push_state (push_state)
		) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );

		// Rewrite rules are not used for locale prefixes (we strip them pre-parse),
		// but flushing keeps any future rules consistent on activation.
		flush_rewrite_rules();
	}

	/**
	 * Run pending upgrades on load.
	 */
	public static function maybe_upgrade() {
		if ( (int) get_option( self::OPTION_DB_VERSION, 0 ) === self::DB_VERSION ) {
			return;
		}

		self::install();
	}

	/**
	 * Remove all plugin tables. Only called from uninstall.
	 */
	public static function drop() {
		global $wpdb;

		foreach ( array( self::translations_table(), self::strings_table(), self::locales_table() ) as $table ) {
			// Table names are built from $wpdb->prefix and cannot be parameterised.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		delete_option( self::OPTION_DB_VERSION );
	}
}

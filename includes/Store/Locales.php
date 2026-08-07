<?php
/**
 * Read/write access to the locale registry mirrored from Crowdin.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Store;

defined( 'ABSPATH' ) || exit;

class Locales {

	const CACHE_KEY   = 'crl_locales';
	const CACHE_GROUP = 'crowdin_l10n';

	/**
	 * Per-request cache of all rows.
	 *
	 * @var array|null
	 */
	private $rows = null;

	/**
	 * All locales, active and inactive, ordered for display.
	 *
	 * @return array[]
	 */
	public function all() {
		if ( null !== $this->rows ) {
			return $this->rows;
		}

		$cached = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			$this->rows = $cached;

			return $this->rows;
		}

		global $wpdb;

		$table = Schema::locales_table();

		// Table name comes from $wpdb->prefix and cannot be parameterised.
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY is_source DESC, sort_order ASC, name ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$this->rows = is_array( $rows ) ? $rows : array();

		wp_cache_set( self::CACHE_KEY, $this->rows, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return $this->rows;
	}

	/**
	 * Locales that are active and have a usable URL slug.
	 *
	 * @return array[]
	 */
	public function routable() {
		return array_values(
			array_filter(
				$this->all(),
				static function ( $row ) {
					return ! empty( $row['is_active'] ) && ! empty( $row['url_slug'] );
				}
			)
		);
	}

	/**
	 * Target locales only (everything except the source language).
	 *
	 * @return array[]
	 */
	public function targets() {
		return array_values(
			array_filter(
				$this->all(),
				static function ( $row ) {
					return empty( $row['is_source'] ) && ! empty( $row['is_active'] );
				}
			)
		);
	}

	/**
	 * @return array|null
	 */
	public function source() {
		foreach ( $this->all() as $row ) {
			if ( ! empty( $row['is_source'] ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The Crowdin language ID of the source language, e.g. "en".
	 *
	 * @return string
	 */
	public function source_id() {
		$source = $this->source();

		return $source ? (string) $source['crowdin_id'] : '';
	}

	/**
	 * Look up by URL slug.
	 *
	 * @param string $slug Slug from the request path.
	 * @return array|null
	 */
	public function by_slug( $slug ) {
		foreach ( $this->routable() as $row ) {
			if ( strtolower( $row['url_slug'] ) === strtolower( $slug ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Look up by Crowdin language ID.
	 *
	 * @param string $crowdin_id Crowdin language ID.
	 * @return array|null
	 */
	public function by_crowdin_id( $crowdin_id ) {
		foreach ( $this->all() as $row ) {
			if ( $row['crowdin_id'] === $crowdin_id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Locales that could not be assigned a unique URL slug automatically.
	 *
	 * @return array[]
	 */
	public function conflicted() {
		return array_values(
			array_filter(
				$this->all(),
				static function ( $row ) {
					return ! empty( $row['has_slug_conflict'] ) && empty( $row['url_slug'] );
				}
			)
		);
	}

	/**
	 * Insert or update a locale row, matched on crowdin_id.
	 *
	 * @param array $data Column => value.
	 * @return bool
	 */
	public function upsert( array $data ) {
		global $wpdb;

		if ( empty( $data['crowdin_id'] ) ) {
			return false;
		}

		$table    = Schema::locales_table();
		$existing = $this->by_crowdin_id( $data['crowdin_id'] );

		if ( $existing ) {
			$result = $wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$result = $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$this->flush();

		return false !== $result;
	}

	/**
	 * Assign a URL slug manually, clearing the conflict flag.
	 *
	 * @param int    $id   Row ID.
	 * @param string $slug Sanitised slug.
	 * @return bool
	 */
	public function set_slug( $id, $slug ) {
		global $wpdb;

		$slug = sanitize_title( $slug );

		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::locales_table(),
			array(
				'url_slug'          => '' === $slug ? null : $slug,
				'has_slug_conflict' => 0,
			),
			array( 'id' => (int) $id )
		);

		$this->flush();

		return false !== $result;
	}

	/**
	 * Mark every locale inactive so a sync can reactivate only what Crowdin returns.
	 */
	public function deactivate_all() {
		global $wpdb;

		$table = Schema::locales_table();

		$wpdb->query( "UPDATE {$table} SET is_active = 0" ); // phpcs:ignore WordPress.DB

		$this->flush();
	}

	public function flush() {
		$this->rows = null;
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}
}

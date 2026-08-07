<?php
/**
 * Local mirror of Crowdin strings and translations.
 *
 * Nothing on the front end ever talks to Crowdin. Rendering reads only from here,
 * and the render path uses batched lookups so a page with many inline strings costs
 * one query rather than one per string.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Store;

defined( 'ABSPATH' ) || exit;

class Mirror {

	const CACHE_GROUP = 'crowdin_l10n';

	/**
	 * Per-request memo of resolved translations, keyed "crowdinId:locale".
	 *
	 * @var array
	 */
	private $memo = array();

	/* ---------------------------------------------------------------------
	 * Strings
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $identifier Stable key.
	 * @return array|null
	 */
	public function get_string_by_identifier( $identifier ) {
		global $wpdb;

		$table = Schema::strings_table();

		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE identifier = %s", $identifier ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
	}

	/**
	 * @param int $crowdin_id Crowdin string ID.
	 * @return array|null
	 */
	public function get_string_by_crowdin_id( $crowdin_id ) {
		global $wpdb;

		$table = Schema::strings_table();

		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE crowdin_id = %d", (int) $crowdin_id ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
	}

	/**
	 * Insert or update a string, matched on identifier.
	 *
	 * @param array $data Column => value. Must include identifier.
	 * @return int Local row ID, or 0 on failure.
	 */
	public function upsert_string( array $data ) {
		global $wpdb;

		if ( empty( $data['identifier'] ) ) {
			return 0;
		}

		$table    = Schema::strings_table();
		$existing = $this->get_string_by_identifier( $data['identifier'] );

		if ( $existing ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$id = (int) $existing['id'];
		} else {
			$wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$id = (int) $wpdb->insert_id;
		}

		$this->flush();

		return $id;
	}

	/**
	 * Typeahead search for the editor's key picker. Runs against the local mirror so
	 * keystrokes never hit the Crowdin API.
	 *
	 * @param string $term  Search term.
	 * @param int    $limit Max rows.
	 * @return array[]
	 */
	public function search_strings( $term, $limit = 20 ) {
		global $wpdb;

		$table = Schema::strings_table();
		$limit = max( 1, min( 100, (int) $limit ) );

		if ( '' === trim( (string) $term ) ) {
			return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), // phpcs:ignore WordPress.DB.PreparedSQL
				ARRAY_A
			);
		}

		$like = '%' . $wpdb->esc_like( $term ) . '%';

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE identifier LIKE %s OR source_text LIKE %s ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
				$like,
				$like,
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Strings owned by a post, keyed by field name.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public function get_post_strings( $post_id ) {
		global $wpdb;

		$table = Schema::strings_table();

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND field IS NOT NULL", (int) $post_id ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);

		$keyed = array();

		foreach ( $rows as $row ) {
			$keyed[ $row['field'] ] = $row;
		}

		return $keyed;
	}

	/**
	 * Strings that still need pushing to Crowdin.
	 *
	 * Failed rows are retried until they hit the attempt ceiling, so a transient
	 * network error recovers on its own while a permanently rejected string
	 * eventually stops consuming the queue.
	 *
	 * @param int $limit Batch size.
	 * @return array[]
	 */
	public function get_pending_strings( $limit = 50 ) {
		global $wpdb;

		$table = Schema::strings_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE push_state = 'pending' OR ( push_state = 'error' AND push_attempts < %d )
				 ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
				Schema::MAX_PUSH_ATTEMPTS,
				max( 1, (int) $limit )
			),
			ARRAY_A
		);
	}

	/**
	 * Translations awaiting push, joined to their string's Crowdin ID.
	 *
	 * Rows whose string has not been created in Crowdin yet are excluded: the
	 * translation has nothing to attach to until the string push lands.
	 *
	 * @param int $limit Batch size.
	 * @return array[]
	 */
	public function get_pending_translations( $limit = 50 ) {
		global $wpdb;

		$strings      = Schema::strings_table();
		$translations = Schema::translations_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.*, s.crowdin_id AS string_crowdin_id
				 FROM {$translations} AS t
				 INNER JOIN {$strings} AS s ON s.id = t.string_id
				 WHERE s.crowdin_id IS NOT NULL
				   AND ( t.push_state = 'pending' OR ( t.push_state = 'error' AND t.push_attempts < %d ) )
				 ORDER BY t.id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
				Schema::MAX_PUSH_ATTEMPTS,
				max( 1, (int) $limit )
			),
			ARRAY_A
		);
	}

	/**
	 * @param int $id         Local string row ID.
	 * @param int $crowdin_id Crowdin string ID.
	 */
	public function mark_string_synced( $id, $crowdin_id ) {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::strings_table(),
			array(
				'crowdin_id'    => (int) $crowdin_id,
				'push_state'    => 'synced',
				'push_error'    => '',
				'push_attempts' => 0,
				'synced_at'     => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id )
		);

		$this->flush();
	}

	/**
	 * @param int    $id      Local string row ID.
	 * @param string $message Failure detail.
	 * @param int    $attempts Current attempt count.
	 */
	public function mark_string_failed( $id, $message, $attempts ) {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::strings_table(),
			array(
				'push_state'    => 'error',
				'push_error'    => (string) $message,
				'push_attempts' => (int) $attempts + 1,
			),
			array( 'id' => (int) $id )
		);

		$this->flush();
	}

	/**
	 * @param int $id             Translation row ID.
	 * @param int $translation_id Crowdin translation ID.
	 */
	public function mark_translation_synced( $id, $translation_id = 0 ) {
		global $wpdb;

		$data = array(
			'push_state'    => 'synced',
			'push_error'    => '',
			'push_attempts' => 0,
		);

		if ( $translation_id > 0 ) {
			$data['crowdin_translation_id'] = (int) $translation_id;
		}

		$wpdb->update( Schema::translations_table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->flush();
	}

	/**
	 * @param int    $id       Translation row ID.
	 * @param string $message  Failure detail.
	 * @param int    $attempts Current attempt count.
	 */
	public function mark_translation_failed( $id, $message, $attempts ) {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::translations_table(),
			array(
				'push_state'    => 'error',
				'push_error'    => (string) $message,
				'push_attempts' => (int) $attempts + 1,
			),
			array( 'id' => (int) $id )
		);

		$this->flush();
	}

	/**
	 * Queue depth for the settings screen.
	 *
	 * @return array
	 */
	public function queue_counts() {
		global $wpdb;

		$strings      = Schema::strings_table();
		$translations = Schema::translations_table();

		return array(
			'strings'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$strings} WHERE push_state = 'pending'" ), // phpcs:ignore WordPress.DB
			'translations' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$translations} WHERE push_state = 'pending'" ), // phpcs:ignore WordPress.DB
			'errors'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$strings} WHERE push_state = 'error'" ) // phpcs:ignore WordPress.DB
				+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$translations} WHERE push_state = 'error'" ), // phpcs:ignore WordPress.DB
		);
	}

	/**
	 * Every string that has a Crowdin ID, keyed by that ID.
	 *
	 * The importer uses this to map incoming translations onto local rows without a
	 * lookup per string.
	 *
	 * @return array crowdinId => row
	 */
	public function map_by_crowdin_id() {
		global $wpdb;

		$table = Schema::strings_table();

		$rows = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE crowdin_id IS NOT NULL", ARRAY_A ); // phpcs:ignore WordPress.DB

		$keyed = array();

		foreach ( $rows as $row ) {
			$keyed[ (int) $row['crowdin_id'] ] = $row;
		}

		return $keyed;
	}

	/* ---------------------------------------------------------------------
	 * Translations
	 * ------------------------------------------------------------------ */

	/**
	 * Keys ("stringId:locale") of translations edited in WordPress but not yet pushed.
	 *
	 * The importer consults this so a daily pull cannot overwrite an editor's change
	 * that is still sitting in the push queue.
	 *
	 * @return array Keys mapped to true.
	 */
	public function pending_translation_keys() {
		global $wpdb;

		$table = Schema::translations_table();

		$rows = (array) $wpdb->get_results( "SELECT string_id, locale FROM {$table} WHERE push_state = 'pending'", ARRAY_A ); // phpcs:ignore WordPress.DB

		$keys = array();

		foreach ( $rows as $row ) {
			$keys[ (int) $row['string_id'] . ':' . $row['locale'] ] = true;
		}

		return $keys;
	}

	/**
	 * @param int    $string_id Local string row ID.
	 * @param string $locale    Crowdin language ID.
	 * @return array|null
	 */
	public function get_translation( $string_id, $locale ) {
		global $wpdb;

		$table = Schema::translations_table();

		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE string_id = %d AND locale = %s", (int) $string_id, $locale ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
	}

	/**
	 * All translations for one string, keyed by locale. Powers the editor popover.
	 *
	 * @param int $string_id Local string row ID.
	 * @return array locale => value
	 */
	public function get_translations( $string_id ) {
		global $wpdb;

		$table = Schema::translations_table();

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT locale, value FROM {$table} WHERE string_id = %d", (int) $string_id ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);

		$keyed = array();

		foreach ( $rows as $row ) {
			$keyed[ $row['locale'] ] = $row['value'];
		}

		return $keyed;
	}

	/**
	 * Resolve many Crowdin string IDs to their translated values in one query.
	 *
	 * This is the render-path lookup. A page containing fifty inline strings costs a
	 * single query rather than fifty.
	 *
	 * @param int[]  $crowdin_ids Crowdin string IDs.
	 * @param string $locale      Crowdin language ID.
	 * @return array crowdinId => translated value
	 */
	public function get_values_for( array $crowdin_ids, $locale ) {
		$crowdin_ids = array_values( array_unique( array_map( 'intval', $crowdin_ids ) ) );
		$crowdin_ids = array_filter( $crowdin_ids );

		if ( ! $crowdin_ids || '' === $locale ) {
			return array();
		}

		$resolved = array();
		$missing  = array();

		foreach ( $crowdin_ids as $crowdin_id ) {
			$key = $crowdin_id . ':' . $locale;

			if ( array_key_exists( $key, $this->memo ) ) {
				if ( null !== $this->memo[ $key ] ) {
					$resolved[ $crowdin_id ] = $this->memo[ $key ];
				}

				continue;
			}

			$missing[] = $crowdin_id;
		}

		if ( ! $missing ) {
			return $resolved;
		}

		global $wpdb;

		$strings      = Schema::strings_table();
		$translations = Schema::translations_table();
		$placeholders = implode( ',', array_fill( 0, count( $missing ), '%d' ) );

		$sql = $wpdb->prepare(
			"SELECT s.crowdin_id AS crowdin_id, t.value AS value
			 FROM {$strings} AS s
			 INNER JOIN {$translations} AS t ON t.string_id = s.id
			 WHERE t.locale = %s AND s.crowdin_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL
			array_merge( array( $locale ), $missing )
		);

		$rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB

		foreach ( $missing as $crowdin_id ) {
			$this->memo[ $crowdin_id . ':' . $locale ] = null;
		}

		foreach ( $rows as $row ) {
			$crowdin_id = (int) $row['crowdin_id'];
			$value      = (string) $row['value'];

			if ( '' === $value ) {
				continue;
			}

			$resolved[ $crowdin_id ]                   = $value;
			$this->memo[ $crowdin_id . ':' . $locale ] = $value;
		}

		return $resolved;
	}

	/**
	 * Resolve translated values by string identifier rather than Crowdin ID.
	 *
	 * The shortcode accepts human-authored keys, so it needs this route.
	 *
	 * @param string[] $identifiers String identifiers.
	 * @param string   $locale      Crowdin language ID.
	 * @return array identifier => translated value
	 */
	public function get_values_by_identifier( array $identifiers, $locale ) {
		$identifiers = array_values( array_unique( array_filter( array_map( 'strval', $identifiers ) ) ) );

		if ( ! $identifiers || '' === $locale ) {
			return array();
		}

		global $wpdb;

		$strings      = Schema::strings_table();
		$translations = Schema::translations_table();
		$placeholders = implode( ',', array_fill( 0, count( $identifiers ), '%s' ) );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT s.identifier AS identifier, t.value AS value
				 FROM {$strings} AS s
				 INNER JOIN {$translations} AS t ON t.string_id = s.id
				 WHERE t.locale = %s AND s.identifier IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL
				array_merge( array( $locale ), $identifiers )
			),
			ARRAY_A
		);

		$values = array();

		foreach ( $rows as $row ) {
			if ( '' !== (string) $row['value'] ) {
				$values[ $row['identifier'] ] = (string) $row['value'];
			}
		}

		return $values;
	}

	/**
	 * Full string rows for a set of identifiers.
	 *
	 * @param string[] $identifiers String identifiers.
	 * @return array[]
	 */
	public function get_strings_by_identifiers( array $identifiers ) {
		$identifiers = array_values( array_unique( array_filter( array_map( 'strval', $identifiers ) ) ) );

		if ( ! $identifiers ) {
			return array();
		}

		global $wpdb;

		$table        = Schema::strings_table();
		$placeholders = implode( ',', array_fill( 0, count( $identifiers ), '%s' ) );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE identifier IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL
				$identifiers
			),
			ARRAY_A
		);
	}

	/**
	 * Source text for a set of identifiers, used when no translation exists.
	 *
	 * @param string[] $identifiers String identifiers.
	 * @return array identifier => source text
	 */
	public function get_source_by_identifier( array $identifiers ) {
		$identifiers = array_values( array_unique( array_filter( array_map( 'strval', $identifiers ) ) ) );

		if ( ! $identifiers ) {
			return array();
		}

		global $wpdb;

		$table        = Schema::strings_table();
		$placeholders = implode( ',', array_fill( 0, count( $identifiers ), '%s' ) );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT identifier, source_text FROM {$table} WHERE identifier IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL
				$identifiers
			),
			ARRAY_A
		);

		$values = array();

		foreach ( $rows as $row ) {
			$values[ $row['identifier'] ] = (string) $row['source_text'];
		}

		return $values;
	}

	/**
	 * Translated post field values for many posts at once.
	 *
	 * Titles are requested one at a time inside the loop, so this is primed from the
	 * the_posts filter to keep an archive page at one query rather than one per post.
	 *
	 * @param int[]  $post_ids Post IDs.
	 * @param string $locale   Crowdin language ID.
	 * @return array postId => array( field => value )
	 */
	public function get_post_field_values( array $post_ids, $locale ) {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );

		if ( ! $post_ids || '' === $locale ) {
			return array();
		}

		global $wpdb;

		$strings      = Schema::strings_table();
		$translations = Schema::translations_table();
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT s.post_id AS post_id, s.field AS field, t.value AS value
				 FROM {$strings} AS s
				 INNER JOIN {$translations} AS t ON t.string_id = s.id
				 WHERE t.locale = %s AND s.field IS NOT NULL AND s.post_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL
				array_merge( array( $locale ), $post_ids )
			),
			ARRAY_A
		);

		$values = array();

		foreach ( $rows as $row ) {
			if ( '' === (string) $row['value'] ) {
				continue;
			}

			$values[ (int) $row['post_id'] ][ $row['field'] ] = (string) $row['value'];
		}

		return $values;
	}

	/**
	 * Insert or update one translation.
	 *
	 * @param int    $string_id Local string row ID.
	 * @param string $locale    Crowdin language ID.
	 * @param string $value     Translated text.
	 * @param array  $extra     Optional crowdin_translation_id / is_approved.
	 * @return bool
	 */
	public function set_translation( $string_id, $locale, $value, array $extra = array() ) {
		global $wpdb;

		$table = Schema::translations_table();

		$data = array_merge(
			array(
				'string_id'  => (int) $string_id,
				'locale'     => $locale,
				'value'      => $value,
				'updated_at' => current_time( 'mysql', true ),
			),
			$extra
		);

		$existing = $this->get_translation( $string_id, $locale );

		if ( $existing ) {
			$result = $wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$result = $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		unset( $this->memo[ (int) $string_id . ':' . $locale ] );
		$this->flush();

		return false !== $result;
	}

	/**
	 * Drop cached render data. Called after any write.
	 */
	public function flush() {
		$this->memo = array();

		// Locale-scoped render caches are versioned by this key so a single bump
		// invalidates every locale at once without enumerating them.
		wp_cache_set( 'crl_mirror_version', microtime( true ), self::CACHE_GROUP );
	}
}

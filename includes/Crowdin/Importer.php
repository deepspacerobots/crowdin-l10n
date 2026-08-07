<?php
/**
 * Pull source strings and translations from Crowdin into the local mirror.
 *
 * Crowdin wins on import: a value changed by a translator replaces what WordPress
 * holds. The single exception is a translation still queued for push — overwriting
 * that would silently discard an editor's unsent change and then push the overwritten
 * value back, losing the edit in both systems.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Crowdin;

use CrowdinL10n\Settings\Options;
use CrowdinL10n\Store\Locales;
use CrowdinL10n\Store\Mirror;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Importer {

	const CRON_HOOK = 'crl_import';

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Branches
	 */
	private $branches;

	/**
	 * @var Locales
	 */
	private $locales;

	/**
	 * @var Mirror
	 */
	private $mirror;

	/**
	 * @var Options
	 */
	private $options;

	public function __construct( Client $client, Branches $branches, Locales $locales, Mirror $mirror, Options $options ) {
		$this->client   = $client;
		$this->branches = $branches;
		$this->locales  = $locales;
		$this->mirror   = $mirror;
		$this->options  = $options;
	}

	public function register() {
		add_action( self::CRON_HOOK, array( $this, 'run' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Import everything: source strings first, then translations per locale.
	 *
	 * @return array|WP_Error Summary counts.
	 */
	public function run() {
		if ( ! $this->client->is_configured() ) {
			return new WP_Error( 'crl_not_configured', __( 'Crowdin credentials are not configured.', 'crowdin-l10n' ) );
		}

		$branch_id = $this->branches->ensure();

		if ( is_wp_error( $branch_id ) ) {
			return $branch_id;
		}

		$strings = $this->import_strings( $branch_id );

		if ( is_wp_error( $strings ) ) {
			$this->record_failure( $strings );

			return $strings;
		}

		$translations = $this->import_translations( $branch_id );

		if ( is_wp_error( $translations ) ) {
			$this->record_failure( $translations );

			return $translations;
		}

		$summary = array(
			'strings'      => $strings,
			'translations' => $translations['imported'],
			'skipped'      => $translations['skipped'],
			'locales'      => $translations['locales'],
		);

		$this->options->update(
			array(
				'last_import'       => current_time( 'mysql', true ),
				'last_import_error' => '',
			)
		);

		return $summary;
	}

	/**
	 * Mirror the branch's source strings.
	 *
	 * @param int $branch_id Crowdin branch ID.
	 * @return int|WP_Error Number of strings seen.
	 */
	private function import_strings( $branch_id ) {
		$strings = $this->client->list_strings( array( 'branchId' => $branch_id ) );

		if ( is_wp_error( $strings ) ) {
			return $strings;
		}

		$count = 0;

		foreach ( (array) $strings as $string ) {
			if ( empty( $string['id'] ) || ! isset( $string['identifier'] ) ) {
				continue;
			}

			// Plural strings carry an object in "text" rather than a scalar. They need a
			// different editor UI, so they are mirrored but not treated as inline strings.
			if ( ! is_string( $string['text'] ) ) {
				continue;
			}

			$this->mirror->upsert_string(
				array(
					'crowdin_id'        => (int) $string['id'],
					'identifier'        => (string) $string['identifier'],
					'source_text'       => (string) $string['text'],
					'context'           => isset( $string['context'] ) ? (string) $string['context'] : '',
					'push_state'        => 'synced',
					'source_updated_at' => isset( $string['updatedAt'] ) ? $this->to_mysql( $string['updatedAt'] ) : null,
					'synced_at'         => current_time( 'mysql', true ),
				)
			);

			++$count;
		}

		return $count;
	}

	/**
	 * Mirror translations for every active target locale.
	 *
	 * @param int $branch_id Crowdin branch ID.
	 * @return array|WP_Error
	 */
	private function import_translations( $branch_id ) {
		$by_crowdin_id = $this->mirror->map_by_crowdin_id();
		$pending       = $this->mirror->pending_translation_keys();

		$imported = 0;
		$skipped  = 0;
		$locales  = 0;

		foreach ( $this->locales->targets() as $locale ) {
			$language_id = (string) $locale['crowdin_id'];

			$rows = $this->client->list_language_translations(
				$language_id,
				array( 'branchId' => $branch_id )
			);

			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			++$locales;

			foreach ( (array) $rows as $row ) {
				if ( empty( $row['stringId'] ) || ! isset( $row['text'] ) || ! is_string( $row['text'] ) ) {
					continue;
				}

				$crowdin_string_id = (int) $row['stringId'];

				if ( ! isset( $by_crowdin_id[ $crowdin_string_id ] ) ) {
					continue;
				}

				$local_id = (int) $by_crowdin_id[ $crowdin_string_id ]['id'];

				if ( isset( $pending[ $local_id . ':' . $language_id ] ) ) {
					++$skipped;

					continue;
				}

				$this->mirror->set_translation(
					$local_id,
					$language_id,
					(string) $row['text'],
					array(
						'crowdin_translation_id' => isset( $row['translationId'] ) ? (int) $row['translationId'] : null,
						'push_state'             => 'synced',
					)
				);

				++$imported;
			}
		}

		return array(
			'imported' => $imported,
			'skipped'  => $skipped,
			'locales'  => $locales,
		);
	}

	/**
	 * @param WP_Error $error Failure.
	 */
	private function record_failure( WP_Error $error ) {
		$this->options->update(
			array(
				'last_import_error' => $error->get_error_message(),
			)
		);
	}

	/**
	 * Convert an ISO-8601 timestamp to a UTC MySQL datetime.
	 *
	 * @param string $value ISO-8601 string.
	 * @return string|null
	 */
	private function to_mysql( $value ) {
		$time = strtotime( (string) $value );

		return $time ? gmdate( 'Y-m-d H:i:s', $time ) : null;
	}
}

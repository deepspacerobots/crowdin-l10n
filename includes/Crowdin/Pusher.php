<?php
/**
 * Drain queued strings and translations to Crowdin.
 *
 * Pushes never happen inside a request that a human is waiting on. A blocking HTTP
 * round trip inside save_post makes the editor feel broken when Crowdin is slow, and
 * a timeout there silently loses the write with no record that it was meant to happen.
 * Instead, edits are written to the mirror immediately and marked pending, and this
 * drains them out of band.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Crowdin;

use CrowdinL10n\Store\Mirror;
use CrowdinL10n\Store\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Pusher {

	const CRON_HOOK = 'crl_push';
	const LOCK_KEY  = 'crl_push_lock';

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Branches
	 */
	private $branches;

	/**
	 * @var Labels
	 */
	private $labels;

	/**
	 * @var Mirror
	 */
	private $mirror;

	public function __construct( Client $client, Branches $branches, Labels $labels, Mirror $mirror ) {
		$this->client   = $client;
		$this->branches = $branches;
		$this->labels   = $labels;
		$this->mirror   = $mirror;
	}

	public function register() {
		add_action( self::CRON_HOOK, array( $this, 'drain' ) );

		// Safety net: catches anything a missed single event left behind. Sites with
		// WP-Cron disabled fall back to the manual button on the settings screen.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Ask for a drain shortly after the current request finishes.
	 *
	 * If a run is already due inside the delay window, that one will pick the work up;
	 * scheduling another would just stack duplicate events on a busy editing session.
	 *
	 * @param int $delay Seconds to wait.
	 */
	public static function queue( $delay = 30 ) {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( $next && $next <= time() + $delay ) {
			return;
		}

		wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
	}

	/**
	 * Push everything queued.
	 *
	 * @param int $limit Maximum rows of each kind per run.
	 * @return array|WP_Error Summary counts.
	 */
	public function drain( $limit = 50 ) {
		if ( ! $this->client->is_configured() ) {
			return new WP_Error( 'crl_not_configured', __( 'Crowdin credentials are not configured.', 'crowdin-l10n' ) );
		}

		// A cron run and a manual click can overlap; without this both would create the
		// same string and Crowdin would reject one as a duplicate identifier.
		if ( get_transient( self::LOCK_KEY ) ) {
			return new WP_Error( 'crl_push_locked', __( 'A push is already running.', 'crowdin-l10n' ) );
		}

		set_transient( self::LOCK_KEY, 1, 5 * MINUTE_IN_SECONDS );

		try {
			$strings = $this->push_strings( $limit );

			if ( is_wp_error( $strings ) ) {
				return $strings;
			}

			$translations = $this->push_translations( $limit );

			return array(
				'created' => $strings['created'],
				'updated' => $strings['updated'],
				'labeled' => $strings['labeled'],
				'pushed'  => $translations['pushed'],
				'failed'  => $strings['failed'] + $translations['failed'],
			);
		} finally {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * Create or update queued source strings, then label them by post.
	 *
	 * @param int $limit Batch size.
	 * @return array|WP_Error
	 */
	private function push_strings( $limit ) {
		$rows = $this->mirror->get_pending_strings( $limit );

		if ( ! $rows ) {
			return array(
				'created' => 0,
				'updated' => 0,
				'failed'  => 0,
				'labeled' => 0,
			);
		}

		$branch_id = $this->branches->ensure();

		if ( is_wp_error( $branch_id ) ) {
			return $branch_id;
		}

		$created  = 0;
		$updated  = 0;
		$failed   = 0;
		$by_post  = array();

		foreach ( $rows as $row ) {
			$id       = (int) $row['id'];
			$attempts = (int) $row['push_attempts'];

			if ( empty( $row['crowdin_id'] ) ) {
				$result = $this->client->add_string(
					$row['identifier'],
					$row['source_text'],
					$branch_id,
					$row['context']
				);

				if ( is_wp_error( $result ) ) {
					$this->mirror->mark_string_failed( $id, $result->get_error_message(), $attempts );
					++$failed;

					continue;
				}

				$crowdin_id = (int) $result['id'];
				$this->mirror->mark_string_synced( $id, $crowdin_id );
				++$created;

				if ( ! empty( $row['post_id'] ) ) {
					$by_post[ (int) $row['post_id'] ][] = $crowdin_id;
				}

				continue;
			}

			$result = $this->client->update_string(
				(int) $row['crowdin_id'],
				array(
					'text'    => $row['source_text'],
					'context' => $row['context'],
				)
			);

			if ( is_wp_error( $result ) ) {
				$this->mirror->mark_string_failed( $id, $result->get_error_message(), $attempts );
				++$failed;

				continue;
			}

			$this->mirror->mark_string_synced( $id, (int) $row['crowdin_id'] );
			++$updated;
		}

		$labeled = 0;

		foreach ( $by_post as $post_id => $string_ids ) {
			$assigned = $this->labels->assign( $post_id, $string_ids );

			if ( ! is_wp_error( $assigned ) ) {
				$labeled += count( $string_ids );
			}
		}

		return array(
			'created' => $created,
			'updated' => $updated,
			'failed'  => $failed,
			'labeled' => $labeled,
		);
	}

	/**
	 * Push queued translations.
	 *
	 * @param int $limit Batch size.
	 * @return array
	 */
	private function push_translations( $limit ) {
		$rows   = $this->mirror->get_pending_translations( $limit );
		$pushed = 0;
		$failed = 0;

		foreach ( $rows as $row ) {
			$id       = (int) $row['id'];
			$attempts = (int) $row['push_attempts'];

			$result = $this->client->add_translation(
				(int) $row['string_crowdin_id'],
				$row['locale'],
				$row['value']
			);

			if ( is_wp_error( $result ) ) {
				$this->mirror->mark_translation_failed( $id, $result->get_error_message(), $attempts );
				++$failed;

				continue;
			}

			$this->mirror->mark_translation_synced( $id, isset( $result['id'] ) ? (int) $result['id'] : 0 );
			++$pushed;
		}

		return array(
			'pushed' => $pushed,
			'failed' => $failed,
		);
	}

	/**
	 * Reset failed rows so the next drain retries them.
	 *
	 * @return int Rows reset.
	 */
	public function retry_failed() {
		global $wpdb;

		$strings      = Schema::strings_table();
		$translations = Schema::translations_table();

		$count  = (int) $wpdb->query( "UPDATE {$strings} SET push_state = 'pending', push_attempts = 0 WHERE push_state = 'error'" ); // phpcs:ignore WordPress.DB
		$count += (int) $wpdb->query( "UPDATE {$translations} SET push_state = 'pending', push_attempts = 0 WHERE push_state = 'error'" ); // phpcs:ignore WordPress.DB

		$this->mirror->flush();

		return $count;
	}
}

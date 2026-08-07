<?php
/**
 * Editor-facing REST API.
 *
 * Everything here reads and writes the local mirror only. Crowdin is never contacted
 * during an editor request — writes are marked pending and handed to the push queue,
 * so the editor stays responsive regardless of Crowdin's latency or availability.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Rest;

use CrowdinL10n\Crowdin\Pusher;
use CrowdinL10n\Store\Locales;
use CrowdinL10n\Store\Mirror;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

class Strings_Controller {

	const NAMESPACE_V1 = 'crowdin-l10n/v1';

	/**
	 * Identifiers are embedded in post content as an HTML attribute, so keep them to a
	 * conservative character set.
	 */
	const IDENTIFIER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\-]{0,190}$/';

	/**
	 * @var Mirror
	 */
	private $mirror;

	/**
	 * @var Locales
	 */
	private $locales;

	public function __construct( Mirror $mirror, Locales $locales ) {
		$this->mirror  = $mirror;
		$this->locales = $locales;
	}

	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/locales',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_locales' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/strings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'keys'     => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'search'   => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upsert' ),
					'permission_callback' => array( $this, 'can_write' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/strings/(?P<identifier>[A-Za-z0-9][A-Za-z0-9._\-]*)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_one' ),
				'permission_callback' => array( $this, 'can_read' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Permissions
	 * ------------------------------------------------------------------ */

	public function can_read() {
		/**
		 * Filter the capability required to read translation strings.
		 *
		 * @param string $capability Capability name.
		 */
		return current_user_can( (string) apply_filters( 'crl_read_capability', 'edit_posts' ) );
	}

	public function can_write() {
		/**
		 * Filter the capability required to create or edit translation strings.
		 *
		 * Anyone with this capability can ultimately create strings in the Crowdin
		 * project, since the push queue forwards them. Tighten it if that matters.
		 *
		 * @param string $capability Capability name.
		 */
		return current_user_can( (string) apply_filters( 'crl_write_capability', 'edit_posts' ) );
	}

	/* ---------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	/**
	 * Locales the editor offers translation fields for.
	 *
	 * @return WP_REST_Response
	 */
	public function get_locales() {
		$out = array();

		foreach ( $this->locales->all() as $locale ) {
			if ( empty( $locale['is_active'] ) ) {
				continue;
			}

			$out[] = array(
				'id'        => (string) $locale['crowdin_id'],
				'name'      => (string) $locale['name'],
				'slug'      => (string) $locale['url_slug'],
				'wpLocale'  => (string) $locale['wp_locale'],
				'direction' => (string) $locale['text_direction'],
				'isSource'  => (bool) $locale['is_source'],
			);
		}

		return new WP_REST_Response( $out );
	}

	/**
	 * Typeahead over the local mirror.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function search( WP_REST_Request $request ) {
		$keys = (string) $request->get_param( 'keys' );

		// The editor's locale preview resolves every key on the page at once; without a
		// batch route it would fire one request per string.
		if ( '' !== $keys ) {
			$rows = $this->mirror->get_strings_by_identifiers(
				array_filter( array_map( 'trim', explode( ',', $keys ) ) )
			);
		} else {
			$rows = $this->mirror->search_strings(
				(string) $request->get_param( 'search' ),
				(int) $request->get_param( 'per_page' )
			);
		}

		return new WP_REST_Response( array_map( array( $this, 'shape' ), $rows ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_one( WP_REST_Request $request ) {
		$row = $this->mirror->get_string_by_identifier( (string) $request->get_param( 'identifier' ) );

		if ( ! $row ) {
			return new WP_Error( 'crl_not_found', __( 'No such string.', 'crowdin-l10n' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $this->shape( $row ) );
	}

	/**
	 * Create or update a string and its translations.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upsert( WP_REST_Request $request ) {
		$identifier = trim( (string) $request->get_param( 'identifier' ) );
		$source     = (string) $request->get_param( 'source_text' );

		if ( ! preg_match( self::IDENTIFIER_PATTERN, $identifier ) ) {
			return new WP_Error(
				'crl_bad_identifier',
				__( 'Identifiers may contain letters, numbers, dots, dashes and underscores only.', 'crowdin-l10n' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === trim( $source ) ) {
			return new WP_Error(
				'crl_empty_source',
				__( 'Source text is required.', 'crowdin-l10n' ),
				array( 'status' => 400 )
			);
		}

		$existing = $this->mirror->get_string_by_identifier( $identifier );
		$post_id  = (int) $request->get_param( 'post_id' );

		if ( $post_id > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'crl_cannot_edit_post',
				__( 'You cannot edit that post.', 'crowdin-l10n' ),
				array( 'status' => 403 )
			);
		}

		$data = array(
			'identifier'  => $identifier,
			'source_text' => $source,
			'context'     => (string) $request->get_param( 'context' ),
		);

		if ( $post_id > 0 ) {
			$data['post_id'] = $post_id;
		}

		// Only re-queue the source string when it actually changed; re-saving a post
		// should not push identical text to Crowdin again.
		$source_changed = ! $existing || (string) $existing['source_text'] !== $source || (string) $existing['context'] !== $data['context'];

		if ( $source_changed ) {
			$data['push_state'] = 'pending';
		}

		$id = $this->mirror->upsert_string( $data );

		if ( ! $id ) {
			return new WP_Error( 'crl_save_failed', __( 'Could not save the string.', 'crowdin-l10n' ), array( 'status' => 500 ) );
		}

		$queued  = $source_changed;
		$updates = $request->get_param( 'translations' );

		if ( is_array( $updates ) ) {
			$valid = wp_list_pluck( $this->locales->targets(), 'crowdin_id' );

			foreach ( $updates as $locale => $value ) {
				if ( ! in_array( $locale, $valid, true ) ) {
					continue;
				}

				$value   = (string) $value;
				$current = $this->mirror->get_translation( $id, $locale );

				if ( $current && (string) $current['value'] === $value ) {
					continue;
				}

				$this->mirror->set_translation( $id, $locale, $value, array( 'push_state' => 'pending' ) );
				$queued = true;
			}
		}

		if ( $queued ) {
			Pusher::queue();
		}

		$row = $this->mirror->get_string_by_identifier( $identifier );

		return new WP_REST_Response( $this->shape( $row ), $existing ? 200 : 201 );
	}

	/**
	 * Shape a mirror row for the editor.
	 *
	 * @param array $row String row.
	 * @return array
	 */
	private function shape( array $row ) {
		return array(
			'id'           => (int) $row['id'],
			'identifier'   => (string) $row['identifier'],
			'sourceText'   => (string) $row['source_text'],
			'context'      => (string) $row['context'],
			'crowdinId'    => $row['crowdin_id'] ? (int) $row['crowdin_id'] : null,
			'pushState'    => (string) $row['push_state'],
			'postId'       => $row['post_id'] ? (int) $row['post_id'] : null,
			'translations' => $this->mirror->get_translations( (int) $row['id'] ),
		);
	}
}

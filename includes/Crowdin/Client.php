<?php
/**
 * Crowdin REST API v2 client built on the WordPress HTTP API.
 *
 * Deliberately hand-rolled rather than using crowdin/crowdin-api-client-php: this
 * project has no Composer pipeline, the endpoint surface here is small, and going
 * through wp_remote_request() means the plugin honours site proxy configuration,
 * WP_HTTP_BLOCK_EXTERNAL, SSL settings and the http_request_args filters that the
 * SDK's default cURL transport bypasses.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Crowdin;

use CrowdinL10n\Settings\Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Client {

	const API_HOST    = 'api.crowdin.com';
	const PAGE_SIZE   = 500;
	const MAX_RETRIES = 3;

	/**
	 * @var Options
	 */
	private $options;

	/**
	 * Request timeout in seconds. WP defaults to 5, which Crowdin regularly exceeds.
	 *
	 * @var int
	 */
	private $timeout = 30;

	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * @param int $seconds Request timeout.
	 */
	public function set_timeout( $seconds ) {
		$this->timeout = max( 1, (int) $seconds );
	}

	public function is_configured() {
		return $this->options->is_configured();
	}

	/* ---------------------------------------------------------------------
	 * Endpoints
	 * ------------------------------------------------------------------ */

	/**
	 * Fetch the project, which carries sourceLanguageId and targetLanguageIds.
	 *
	 * @return array|WP_Error
	 */
	public function get_project() {
		return $this->request( 'GET', '/projects/' . rawurlencode( $this->project_id() ) );
	}

	/**
	 * The full Crowdin language registry. Used to hydrate target languages when the
	 * project payload only returns IDs.
	 *
	 * @return array|WP_Error
	 */
	public function list_languages() {
		return $this->request_all( '/languages' );
	}

	/**
	 * @param array $query Optional filters (croql, filter, scope, ...).
	 * @return array|WP_Error
	 */
	public function list_strings( array $query = array() ) {
		return $this->request_all( '/projects/' . rawurlencode( $this->project_id() ) . '/strings', $query );
	}

	/**
	 * List the project's branches.
	 *
	 * @return array|WP_Error
	 */
	public function list_branches() {
		return $this->request_all( '/projects/' . rawurlencode( $this->project_id() ) . '/branches' );
	}

	/**
	 * Create a branch. Only "name" is required.
	 *
	 * @param string $name  Branch name.
	 * @param string $title Human-readable title.
	 * @return array|WP_Error
	 */
	public function add_branch( $name, $title = '' ) {
		$body = array( 'name' => $name );

		if ( '' !== $title ) {
			$body['title'] = $title;
		}

		return $this->request(
			'POST',
			'/projects/' . rawurlencode( $this->project_id() ) . '/branches',
			$body
		);
	}

	/**
	 * Create a source string.
	 *
	 * There is no fileId in a string-based project, but branchId IS required — strings
	 * are scoped to a branch rather than to an uploaded file.
	 *
	 * @param string $identifier Stable key.
	 * @param string $text       Source-language text.
	 * @param int    $branch_id  Crowdin branch ID.
	 * @param string $context    Translator context.
	 * @return array|WP_Error
	 */
	public function add_string( $identifier, $text, $branch_id, $context = '' ) {
		return $this->request(
			'POST',
			'/projects/' . rawurlencode( $this->project_id() ) . '/strings',
			array(
				'identifier' => $identifier,
				'text'       => $text,
				'branchId'   => (int) $branch_id,
				'context'    => $context,
			)
		);
	}

	/**
	 * Update a source string. Crowdin PATCH bodies are JSON Patch style operations.
	 *
	 * @param int   $string_id Crowdin string ID.
	 * @param array $fields    Field => new value, e.g. array( 'text' => '...' ).
	 * @return array|WP_Error
	 */
	public function update_string( $string_id, array $fields ) {
		$ops = array();

		foreach ( $fields as $field => $value ) {
			$ops[] = array(
				'op'    => 'replace',
				'path'  => '/' . ltrim( $field, '/' ),
				'value' => $value,
			);
		}

		if ( ! $ops ) {
			return array();
		}

		return $this->request(
			'PATCH',
			'/projects/' . rawurlencode( $this->project_id() ) . '/strings/' . (int) $string_id,
			$ops
		);
	}

	/**
	 * @param int $string_id Crowdin string ID.
	 * @return array|WP_Error
	 */
	public function delete_string( $string_id ) {
		return $this->request(
			'DELETE',
			'/projects/' . rawurlencode( $this->project_id() ) . '/strings/' . (int) $string_id
		);
	}

	/**
	 * List translations for one language.
	 *
	 * languageId is required by the API, so there is no way to fetch every language's
	 * translations in a single call — callers reconcile one locale at a time.
	 *
	 * @param string $language_id Crowdin language ID.
	 * @param array  $query       Optional extra filters, e.g. stringId.
	 * @return array|WP_Error
	 */
	public function list_translations( $language_id, array $query = array() ) {
		if ( '' === (string) $language_id ) {
			return new WP_Error(
				'crl_missing_language',
				__( 'A language ID is required when listing translations.', 'crowdin-l10n' )
			);
		}

		return $this->request_all(
			'/projects/' . rawurlencode( $this->project_id() ) . '/translations',
			array_merge( $query, array( 'languageId' => $language_id ) )
		);
	}

	/**
	 * List the current translation for every string in one language.
	 *
	 * This is the import endpoint. It differs from list_translations(): that one
	 * returns every competing suggestion per string and leaves you to pick a winner,
	 * whereas this returns the one translation Crowdin currently considers current.
	 *
	 * @param string $language_id Crowdin language ID.
	 * @param array  $query       Optional branchId / labelIds / approvedOnly filters.
	 * @return array|WP_Error
	 */
	public function list_language_translations( $language_id, array $query = array() ) {
		if ( '' === (string) $language_id ) {
			return new WP_Error(
				'crl_missing_language',
				__( 'A language ID is required when listing translations.', 'crowdin-l10n' )
			);
		}

		return $this->request_all(
			sprintf(
				'/projects/%s/languages/%s/translations',
				rawurlencode( $this->project_id() ),
				rawurlencode( $language_id )
			),
			$query
		);
	}

	/* ---------------------------------------------------------------------
	 * Labels
	 * ------------------------------------------------------------------ */

	/**
	 * @return array|WP_Error
	 */
	public function list_labels() {
		return $this->request_all( '/projects/' . rawurlencode( $this->project_id() ) . '/labels' );
	}

	/**
	 * @param string $title Label title.
	 * @return array|WP_Error
	 */
	public function add_label( $title ) {
		return $this->request(
			'POST',
			'/projects/' . rawurlencode( $this->project_id() ) . '/labels',
			array( 'title' => $title )
		);
	}

	/**
	 * Attach a label to strings. Labels are many-to-many, so a string shared across
	 * several posts carries several labels and is still a single string.
	 *
	 * @param int   $label_id   Crowdin label ID.
	 * @param int[] $string_ids Crowdin string IDs.
	 * @return array|WP_Error
	 */
	public function assign_label( $label_id, array $string_ids ) {
		$string_ids = array_values( array_filter( array_map( 'intval', $string_ids ) ) );

		if ( ! $string_ids ) {
			return array();
		}

		return $this->request(
			'POST',
			'/projects/' . rawurlencode( $this->project_id() ) . '/labels/' . (int) $label_id . '/strings',
			array( 'stringIds' => $string_ids )
		);
	}

	/**
	 * Upsert a translation for one string in one language.
	 *
	 * @param int    $string_id   Crowdin string ID.
	 * @param string $language_id Crowdin language ID (e.g. de, pt-BR).
	 * @param string $text        Translated text.
	 * @return array|WP_Error
	 */
	public function add_translation( $string_id, $language_id, $text ) {
		return $this->request(
			'POST',
			'/projects/' . rawurlencode( $this->project_id() ) . '/translations',
			array(
				'stringId'   => (int) $string_id,
				'languageId' => $language_id,
				'text'       => $text,
			)
		);
	}

	/**
	 * Cheap credential check for the settings screen.
	 *
	 * @return true|WP_Error
	 */
	public function test_connection() {
		$project = $this->get_project();

		if ( is_wp_error( $project ) ) {
			return $project;
		}

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Transport
	 * ------------------------------------------------------------------ */

	/**
	 * Walk every page of a list endpoint and return the flattened records.
	 *
	 * @param string $path  API path.
	 * @param array  $query Extra query args.
	 * @return array|WP_Error
	 */
	public function request_all( $path, array $query = array() ) {
		$records = array();
		$offset  = 0;

		do {
			$page = $this->request(
				'GET',
				$path,
				null,
				array_merge(
					$query,
					array(
						'limit'  => self::PAGE_SIZE,
						'offset' => $offset,
					)
				)
			);

			if ( is_wp_error( $page ) ) {
				return $page;
			}

			if ( ! is_array( $page ) ) {
				break;
			}

			$records = array_merge( $records, $page );
			$count   = count( $page );
			$offset += self::PAGE_SIZE;

			// Guard against a malformed response looping forever.
			if ( $offset > 100000 ) {
				break;
			}
		} while ( $count === self::PAGE_SIZE );

		return $records;
	}

	/**
	 * Perform a single API call, retrying on 429 and 5xx.
	 *
	 * @param string     $method HTTP verb.
	 * @param string     $path   Path beneath /api/v2.
	 * @param array|null $body   JSON body.
	 * @param array      $query  Query args.
	 * @return array|WP_Error Unwrapped payload.
	 */
	public function request( $method, $path, $body = null, array $query = array() ) {
		$token = $this->options->get_access_token();

		if ( '' === $token ) {
			return new WP_Error( 'crl_missing_token', __( 'No Crowdin access token is configured.', 'crowdin-l10n' ) );
		}

		if ( '' === $this->project_id() ) {
			return new WP_Error( 'crl_missing_project', __( 'No Crowdin project ID is configured.', 'crowdin-l10n' ) );
		}

		$url = $this->base_url() . $path;

		if ( $query ) {
			// add_query_arg() runs urlencode_deep() internally; encoding here too would
			// double-encode any filter value containing a space or a plus.
			$url = add_query_arg( array_map( 'strval', $query ), $url );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $this->timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$attempt = 0;

		while ( true ) {
			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				if ( $attempt < self::MAX_RETRIES ) {
					$this->back_off( ++$attempt );
					continue;
				}

				return $response;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );

			if ( ( 429 === $status || $status >= 500 ) && $attempt < self::MAX_RETRIES ) {
				$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
				$this->back_off( ++$attempt, $retry_after );
				continue;
			}

			return $this->parse_response( $response, $status );
		}
	}

	/**
	 * Turn an HTTP response into an unwrapped payload or a WP_Error.
	 *
	 * Crowdin wraps single objects as {"data": {...}} and collections as
	 * {"data": [{"data": {...}}, ...]}, so list items need a second unwrap.
	 *
	 * @param array $response Raw wp_remote_request response.
	 * @param int   $status   HTTP status.
	 * @return array|WP_Error
	 */
	private function parse_response( $response, $status ) {
		$raw = wp_remote_retrieve_body( $response );

		if ( 204 === $status || '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error(
				'crl_bad_json',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Crowdin returned an unreadable response (HTTP %d).', 'crowdin-l10n' ),
					$status
				),
				array( 'status' => $status )
			);
		}

		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'crl_api_error',
				$this->extract_error_message( $decoded, $status ),
				array(
					'status'   => $status,
					'response' => $decoded,
				)
			);
		}

		if ( ! isset( $decoded['data'] ) ) {
			return is_array( $decoded ) ? $decoded : array();
		}

		$data = $decoded['data'];

		if ( ! is_array( $data ) ) {
			return array();
		}

		// Collection: each element is itself wrapped in a "data" envelope.
		if ( isset( $data[0] ) ) {
			return array_map(
				static function ( $item ) {
					return ( is_array( $item ) && isset( $item['data'] ) ) ? $item['data'] : $item;
				},
				$data
			);
		}

		return $data;
	}

	/**
	 * Crowdin uses two error shapes: a flat {"error": {...}} and a validation-style
	 * {"errors": [{"error": {"key": ..., "errors": [...]}}]}. Handle both.
	 *
	 * @param mixed $decoded Decoded body.
	 * @param int   $status  HTTP status.
	 * @return string
	 */
	private function extract_error_message( $decoded, $status ) {
		if ( isset( $decoded['error']['message'] ) ) {
			return (string) $decoded['error']['message'];
		}

		if ( isset( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
			$messages = array();

			foreach ( $decoded['errors'] as $entry ) {
				$key    = isset( $entry['error']['key'] ) ? $entry['error']['key'] : '';
				$inner  = isset( $entry['error']['errors'] ) ? (array) $entry['error']['errors'] : array();

				foreach ( $inner as $detail ) {
					if ( isset( $detail['message'] ) ) {
						$messages[] = $key ? sprintf( '%s: %s', $key, $detail['message'] ) : $detail['message'];
					}
				}
			}

			if ( $messages ) {
				return implode( '; ', $messages );
			}
		}

		return sprintf(
			/* translators: %d: HTTP status code. */
			__( 'Crowdin request failed with HTTP %d.', 'crowdin-l10n' ),
			$status
		);
	}

	/**
	 * Exponential backoff, honouring Retry-After when Crowdin supplies it.
	 *
	 * @param int $attempt     Attempt number, 1-based.
	 * @param int $retry_after Seconds from the Retry-After header.
	 */
	private function back_off( $attempt, $retry_after = 0 ) {
		$seconds = $retry_after > 0 ? min( $retry_after, 30 ) : min( pow( 2, $attempt ), 8 );

		sleep( $seconds );
	}

	private function base_url() {
		$organization = $this->options->get_organization();
		$host         = '' !== $organization
			? sprintf( '%s.api.crowdin.com', $organization )
			: self::API_HOST;

		return sprintf( 'https://%s/api/v2', $host );
	}

	private function project_id() {
		return (string) $this->options->get_project_id();
	}
}

<?php
/**
 * Per-post labels.
 *
 * Labels are how a post's strings stay findable in Crowdin without fragmenting the
 * project. Unlike branches they are many-to-many, so a string reused across five
 * posts carries five labels and remains a single string with a single translation.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Crowdin;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Labels {

	const META_KEY = '_crl_label_id';

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * Label title => id, loaded once per request.
	 *
	 * @var array|null
	 */
	private $index = null;

	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Resolve the Crowdin label for a post, creating it when absent.
	 *
	 * @param int $post_id Post ID.
	 * @return int|WP_Error Crowdin label ID.
	 */
	public function ensure_for_post( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return new WP_Error( 'crl_bad_post', __( 'A post ID is required to resolve a label.', 'crowdin-l10n' ) );
		}

		$stored = (int) get_post_meta( $post_id, self::META_KEY, true );

		if ( $stored > 0 ) {
			return $stored;
		}

		$title = $this->title_for_post( $post_id );
		$index = $this->index();

		if ( is_wp_error( $index ) ) {
			return $index;
		}

		$key = strtolower( $title );

		if ( isset( $index[ $key ] ) ) {
			update_post_meta( $post_id, self::META_KEY, $index[ $key ] );

			return $index[ $key ];
		}

		$created = $this->client->add_label( $title );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		if ( empty( $created['id'] ) ) {
			return new WP_Error( 'crl_label_failed', __( 'Crowdin did not return an ID for the new label.', 'crowdin-l10n' ) );
		}

		$id                  = (int) $created['id'];
		$this->index[ $key ] = $id;

		update_post_meta( $post_id, self::META_KEY, $id );

		return $id;
	}

	/**
	 * Attach strings to a post's label in one call.
	 *
	 * @param int   $post_id    Post ID.
	 * @param int[] $string_ids Crowdin string IDs.
	 * @return true|WP_Error
	 */
	public function assign( $post_id, array $string_ids ) {
		if ( ! $string_ids ) {
			return true;
		}

		$label_id = $this->ensure_for_post( $post_id );

		if ( is_wp_error( $label_id ) ) {
			return $label_id;
		}

		$result = $this->client->assign_label( $label_id, $string_ids );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Label title for a post.
	 *
	 * Defaults to the immutable post ID rather than the slug: a label is a permanent
	 * handle, and renaming a post would otherwise orphan it and create a duplicate.
	 * Human-readable context lives in each string's context field instead.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function title_for_post( $post_id ) {
		/**
		 * Filter the Crowdin label title used for a post.
		 *
		 * @param string $title   Label title.
		 * @param int    $post_id Post ID.
		 */
		return (string) apply_filters( 'crl_post_label_title', 'post-' . (int) $post_id, (int) $post_id );
	}

	/**
	 * Existing labels keyed by lowercase title.
	 *
	 * @return array|WP_Error
	 */
	private function index() {
		if ( null !== $this->index ) {
			return $this->index;
		}

		$labels = $this->client->list_labels();

		if ( is_wp_error( $labels ) ) {
			return $labels;
		}

		$this->index = array();

		foreach ( (array) $labels as $label ) {
			if ( isset( $label['title'], $label['id'] ) ) {
				$this->index[ strtolower( (string) $label['title'] ) ] = (int) $label['id'];
			}
		}

		return $this->index;
	}
}

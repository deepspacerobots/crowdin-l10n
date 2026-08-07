<?php
/**
 * Translate post-level fields (title, excerpt) for the current locale.
 *
 * A canonical post has one title, so the localized value comes from the mirror rather
 * than from post_title. Values are primed in bulk from the_posts because the_title is
 * called once per post inside the loop, which would otherwise be a query per row.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Render;

use CrowdinL10n\Routing\Router;
use CrowdinL10n\Store\Mirror;

defined( 'ABSPATH' ) || exit;

class Post_Fields {

	const FIELD_TITLE   = 'title';
	const FIELD_EXCERPT = 'excerpt';

	/**
	 * @var Router
	 */
	private $router;

	/**
	 * @var Mirror
	 */
	private $mirror;

	/**
	 * postId => array( field => value ).
	 *
	 * @var array
	 */
	private $cache = array();

	public function __construct( Router $router, Mirror $mirror ) {
		$this->router = $router;
		$this->mirror = $mirror;
	}

	public function register() {
		add_filter( 'the_posts', array( $this, 'prime' ), 10 );
		add_filter( 'the_title', array( $this, 'filter_title' ), 10, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 10, 2 );
		add_filter( 'document_title_parts', array( $this, 'filter_document_title' ), 10 );
	}

	/**
	 * Load every field value for a result set in one query.
	 *
	 * @param array $posts Posts from the query.
	 * @return array Unmodified.
	 */
	public function prime( $posts ) {
		if ( ! is_array( $posts ) || ! $posts || $this->skip() ) {
			return $posts;
		}

		$ids = array();

		foreach ( $posts as $post ) {
			if ( isset( $post->ID ) && ! isset( $this->cache[ (int) $post->ID ] ) ) {
				$ids[] = (int) $post->ID;
			}
		}

		if ( ! $ids ) {
			return $posts;
		}

		$values = $this->mirror->get_post_field_values( $ids, $this->router->current_id() );

		foreach ( $ids as $id ) {
			// Record a miss too, so a post with no translations is not looked up again.
			$this->cache[ $id ] = isset( $values[ $id ] ) ? $values[ $id ] : array();
		}

		return $posts;
	}

	/**
	 * @param string $title   Post title.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public function filter_title( $title, $post_id = 0 ) {
		$value = $this->value( (int) $post_id, self::FIELD_TITLE );

		return null !== $value ? $value : $title;
	}

	/**
	 * @param string   $excerpt Excerpt.
	 * @param \WP_Post $post    Post object.
	 * @return string
	 */
	public function filter_excerpt( $excerpt, $post = null ) {
		$post_id = ( $post && isset( $post->ID ) ) ? (int) $post->ID : 0;
		$value   = $this->value( $post_id, self::FIELD_EXCERPT );

		return null !== $value ? $value : $excerpt;
	}

	/**
	 * @param array $parts Document title parts.
	 * @return array
	 */
	public function filter_document_title( $parts ) {
		if ( ! is_singular() || ! isset( $parts['title'] ) ) {
			return $parts;
		}

		$value = $this->value( (int) get_queried_object_id(), self::FIELD_TITLE );

		if ( null !== $value ) {
			$parts['title'] = $value;
		}

		return $parts;
	}

	/**
	 * Resolve one field, falling back to a single lookup when not primed.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   Field name.
	 * @return string|null Null when there is no translation.
	 */
	private function value( $post_id, $field ) {
		if ( $post_id <= 0 || $this->skip() ) {
			return null;
		}

		if ( ! isset( $this->cache[ $post_id ] ) ) {
			$values = $this->mirror->get_post_field_values( array( $post_id ), $this->router->current_id() );

			$this->cache[ $post_id ] = isset( $values[ $post_id ] ) ? $values[ $post_id ] : array();
		}

		return isset( $this->cache[ $post_id ][ $field ] ) ? $this->cache[ $post_id ][ $field ] : null;
	}

	/**
	 * The source locale reads straight from post_title / post_excerpt.
	 *
	 * @return bool
	 */
	private function skip() {
		return $this->router->is_source() || '' === $this->router->current_id();
	}
}

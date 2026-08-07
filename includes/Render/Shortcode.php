<?php
/**
 * Shortcode fallback for sites not using the block editor.
 *
 * The inline format needs Gutenberg, so Classic Editor content, theme templates,
 * widgets and page builders need a route to the same strings. This emits the
 * translated text with no wrapper element at all.
 *
 *   [crowdin key="cta.signup"]Sign up[/crowdin]
 *   [crowdin id="4821"]Sign up[/crowdin]
 *   [crowdin key="cta.signup"]
 *
 * Resolution order: translation for the current locale, then the enclosed content,
 * then the mirrored source text. A missing key therefore renders the author's own
 * fallback text rather than an empty gap or a raw key.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Render;

use CrowdinL10n\Routing\Router;
use CrowdinL10n\Store\Mirror;

defined( 'ABSPATH' ) || exit;

class Shortcode {

	const TAG = 'crowdin';

	/**
	 * @var Router
	 */
	private $router;

	/**
	 * @var Mirror
	 */
	private $mirror;

	public function __construct( Router $router, Mirror $mirror ) {
		$this->router = $router;
		$this->mirror = $mirror;
	}

	public function register() {
		/**
		 * Filter the shortcode tag, in case "crowdin" collides with an existing one.
		 *
		 * @param string $tag Shortcode tag.
		 */
		$tag = (string) apply_filters( 'crl_shortcode_tag', self::TAG );

		add_shortcode( $tag, array( $this, 'render' ) );
	}

	/**
	 * @param array|string $atts    Shortcode attributes.
	 * @param string|null  $content Enclosed content.
	 * @return string
	 */
	public function render( $atts, $content = null ) {
		$atts = shortcode_atts(
			array(
				'key' => '',
				'id'  => '',
			),
			$atts,
			self::TAG
		);

		$key = trim( (string) $atts['key'] );
		$id  = (int) $atts['id'];

		if ( '' === $key && $id <= 0 ) {
			return $this->fallback( $content, '' );
		}

		$locale = $this->router->current_id();
		$value  = '';

		if ( '' !== $locale && ! $this->router->is_source() ) {
			if ( $id > 0 ) {
				$values = $this->mirror->get_values_for( array( $id ), $locale );
				$value  = isset( $values[ $id ] ) ? $values[ $id ] : '';
			} else {
				$values = $this->mirror->get_values_by_identifier( array( $key ), $locale );
				$value  = isset( $values[ $key ] ) ? $values[ $key ] : '';
			}
		}

		if ( '' !== $value ) {
			return wp_kses_post( $value );
		}

		return $this->fallback( $content, $key );
	}

	/**
	 * Author-supplied text first, then the mirrored source string.
	 *
	 * @param string|null $content Enclosed content.
	 * @param string      $key     String identifier.
	 * @return string
	 */
	private function fallback( $content, $key ) {
		$content = is_string( $content ) ? trim( $content ) : '';

		if ( '' !== $content ) {
			// Enclosed content is authored markup, so it is returned as written rather
			// than escaped; do_shortcode() has already run on it.
			return $content;
		}

		if ( '' === $key ) {
			return '';
		}

		$sources = $this->mirror->get_source_by_identifier( array( $key ) );

		return isset( $sources[ $key ] ) ? wp_kses_post( $sources[ $key ] ) : '';
	}
}

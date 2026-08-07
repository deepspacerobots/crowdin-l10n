<?php
/**
 * [locale] — emit the current locale, primarily for building URLs in content.
 *
 * Url_Filters localizes URLs that WordPress generates (permalinks, menu items), but a
 * literal href typed into a post is stored verbatim and never passes through those
 * filters. This closes that gap.
 *
 * Both URL shapes work:
 *
 *   href="https://example.com/[locale]/learn"    -> /es/learn   or /learn
 *   href="https://example.com/[locale]learn/"    -> /es/learn/  or /learn/
 *
 * The first form needs care. When the default locale is hidden from URLs the tag
 * expands to nothing, which would leave "//learn" — a double slash that is a
 * different URL, and one that many hosts and CDNs will redirect. A shortcode callback
 * can only replace itself, never the characters around it, so the slash-wrapped form
 * is rewritten by a content filter that runs before do_shortcode() and consumes the
 * surrounding slashes along with the tag.
 *
 * Formats for non-URL uses:
 *
 *   [locale]                -> "es/"      URL segment (empty for unprefixed default)
 *   [locale format="slug"]  -> "es"       URL slug
 *   [locale format="code"]  -> "es-ES"    Crowdin / BCP-47 code
 *   [locale format="wp"]    -> "es_ES"    WordPress locale
 *   [locale format="name"]  -> "Spanish"  Display name
 *   [locale format="dir"]   -> "ltr"      Text direction
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Render;

use CrowdinL10n\Routing\Router;

defined( 'ABSPATH' ) || exit;

class Locale_Shortcode {

	const TAG = 'locale';

	/**
	 * Matches a bare [locale] sitting between two slashes. Tags carrying attributes
	 * are deliberately excluded — those have explicit semantics and are left to the
	 * shortcode callback.
	 *
	 * The percent-encoded alternative matters: the block editor's link control encodes
	 * square brackets, so a URL typed into a link field arrives as %5Blocale%5D and
	 * would otherwise never match — and never be reported, since the raw text simply
	 * survives into the href.
	 */
	const SLASH_PATTERN = '#/(?:\[locale\]|%5[Bb]locale%5[Dd])/#';

	/**
	 * A percent-encoded tag that is not slash-wrapped. do_shortcode() cannot see it,
	 * so it is expanded here to the same value the shortcode would return.
	 */
	const ENCODED_PATTERN = '#%5[Bb]locale%5[Dd]#';

	/**
	 * @var Router
	 */
	private $router;

	public function __construct( Router $router ) {
		$this->router = $router;
	}

	public function register() {
		/**
		 * Filter the locale shortcode tag, in case "locale" collides with another one.
		 *
		 * @param string $tag Shortcode tag.
		 */
		$tag = (string) apply_filters( 'crl_locale_shortcode_tag', self::TAG );

		add_shortcode( $tag, array( $this, 'render' ) );

		// Priority 9: ahead of do_shortcode(), which core registers at 11.
		foreach ( array( 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ) as $filter ) {
			add_filter( $filter, array( $this, 'expand_slash_form' ), 9 );
		}
	}

	/**
	 * Replace "/[locale]/" including both slashes.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public function expand_slash_form( $content ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}

		$has_plain   = false !== strpos( $content, '[locale]' );
		$has_encoded = false !== stripos( $content, '%5Blocale%5D' );

		if ( ! $has_plain && ! $has_encoded ) {
			return $content;
		}

		$slug = $this->router->prefix_slug();

		// A single slash when the locale is hidden, so "/[locale]/learn" collapses to
		// "/learn" rather than "//learn".
		$content = preg_replace(
			self::SLASH_PATTERN,
			'' !== $slug ? '/' . $slug . '/' : '/',
			$content
		);

		if ( $has_encoded ) {
			$content = preg_replace(
				self::ENCODED_PATTERN,
				'' !== $slug ? $slug . '/' : '',
				$content
			);
		}

		return $content;
	}

	/**
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render( $atts ) {
		$atts = shortcode_atts(
			array( 'format' => 'path' ),
			$atts,
			self::TAG
		);

		$locale = $this->router->current();

		if ( ! $locale ) {
			return '';
		}

		switch ( strtolower( (string) $atts['format'] ) ) {
			case 'slug':
				return (string) $locale['url_slug'];

			case 'code':
				return (string) $locale['crowdin_id'];

			case 'wp':
			case 'wp_locale':
				return (string) $locale['wp_locale'];

			case 'name':
				// The only free-text field here, and it may land in an attribute.
				return esc_attr( (string) $locale['name'] );

			case 'dir':
			case 'direction':
				return (string) $locale['text_direction'];

			case 'path':
			default:
				// prefix_slug() already accounts for the default-locale prefix setting,
				// so this stays correct when that toggle changes.
				$slug = $this->router->prefix_slug();

				return '' !== $slug ? $slug . '/' : '';
		}
	}
}

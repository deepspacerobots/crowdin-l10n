<?php
/**
 * Swap translated text into inline translation spans at render time.
 *
 * post_content always stores the source-language text inside the span. That makes the
 * default locale a pure passthrough with no lookups at all, and it means a cold mirror
 * or a deleted Crowdin string degrades to correct source text rather than an empty
 * gap. Only non-source locales pay for a lookup.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Render;

use CrowdinL10n\Routing\Router;
use CrowdinL10n\Store\Mirror;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

class Content_Translator {

	/**
	 * Attribute holding the string identifier.
	 *
	 * The identifier is used rather than the Crowdin numeric ID for two reasons: it
	 * exists the moment an author creates the string, whereas the Crowdin ID only
	 * arrives once the async push lands (so a post saved in between would reference
	 * nothing), and it survives content moving between environments, where local row
	 * IDs would not line up.
	 *
	 * The trade-off is that renaming an identifier orphans existing spans, so the key
	 * is editable at creation and locked afterwards.
	 */
	const ATTR_KEY = 'data-crl-key';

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
		if ( ! $this->is_supported() ) {
			return;
		}

		foreach ( array( 'the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content' ) as $filter ) {
			add_filter( $filter, array( $this, 'translate' ), 20 );
		}
	}

	/**
	 * Replace the contents of every translation span with the current locale's value.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public function translate( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}

		// Cheap bail-out: the overwhelming majority of content has no spans at all, and
		// this runs on every filtered string on the page.
		if ( false === strpos( $html, self::ATTR_KEY ) ) {
			return $html;
		}

		$locale = $this->router->current_id();

		if ( '' === $locale || $this->router->is_source() ) {
			return $html;
		}

		$keys = $this->collect_keys( $html );

		if ( ! $keys ) {
			return $html;
		}

		$values = $this->mirror->get_values_by_identifier( $keys, $locale );

		if ( ! $values ) {
			return $html;
		}

		return $this->apply( $html, $values );
	}

	/**
	 * Gather candidate string identifiers so they can be resolved in a single query.
	 *
	 * A regex is fine for this step and a full second parse is not: nothing is rewritten
	 * here, and an over-match costs only a wasted row in the lookup. The authoritative
	 * matching happens in apply(), which uses the real HTML parser.
	 *
	 * @param string $html Rendered HTML.
	 * @return string[]
	 */
	private function collect_keys( $html ) {
		$pattern = '/' . preg_quote( self::ATTR_KEY, '/' ) . '=(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/';

		if ( ! preg_match_all( $pattern, $html, $matches ) ) {
			return array();
		}

		$keys = array();

		foreach ( array_keys( $matches[0] ) as $i ) {
			$key = '' !== $matches[1][ $i ] ? $matches[1][ $i ] : ( '' !== $matches[2][ $i ] ? $matches[2][ $i ] : $matches[3][ $i ] );

			if ( '' !== $key ) {
				$keys[] = html_entity_decode( $key, ENT_QUOTES, 'UTF-8' );
			}
		}

		return $keys;
	}

	/**
	 * Second pass: walk tokens and replace the text node inside each matching span.
	 *
	 * set_modifiable_text() handles escaping, so a translation containing "<" or "&"
	 * cannot break out of the text node.
	 *
	 * @param string $html   Rendered HTML.
	 * @param array  $values identifier => translated value.
	 * @return string
	 */
	private function apply( $html, array $values ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$expecting = null;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( null !== $expecting ) {
				// The span's text node is the very next token. Anything else (an empty
				// span, or nested markup we do not own) means there is nothing to swap.
				//
				// set_modifiable_text() exists from WordPress 6.7 and is guarded by
				// is_supported(). Editors bundling pre-6.7 stubs will flag it as
				// undefined; that is a stale-stub false positive, not a real error.
				if ( '#text' === $type ) {
					$processor->set_modifiable_text( $expecting );
				}

				$expecting = null;
			}

			if ( '#tag' !== $type || 'SPAN' !== $processor->get_tag() || $processor->is_tag_closer() ) {
				continue;
			}

			$key = $processor->get_attribute( self::ATTR_KEY );

			if ( is_string( $key ) && isset( $values[ $key ] ) ) {
				$expecting = $values[ $key ];
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * set_modifiable_text() landed in WordPress 6.7. Rather than fatal on an older
	 * install, leave content untouched — the source text is already in the span, so the
	 * page stays correct, just untranslated.
	 *
	 * @return bool
	 */
	private function is_supported() {
		return class_exists( WP_HTML_Tag_Processor::class )
			&& method_exists( WP_HTML_Tag_Processor::class, 'set_modifiable_text' );
	}
}

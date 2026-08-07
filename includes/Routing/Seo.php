<?php
/**
 * hreflang alternates and canonical output.
 *
 * One canonical post served under several locale prefixes is exactly the shape search
 * engines need alternates for; without them the locale variants compete as duplicates.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Routing;

use CrowdinL10n\Settings\Options;
use CrowdinL10n\Store\Locales;

defined( 'ABSPATH' ) || exit;

class Seo {

	/**
	 * @var Router
	 */
	private $router;

	/**
	 * @var Locales
	 */
	private $locales;

	/**
	 * @var Options
	 */
	private $options;

	public function __construct( Router $router, Locales $locales, Options $options ) {
		$this->router  = $router;
		$this->locales = $locales;
		$this->options = $options;
	}

	public function register() {
		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_head', array( $this, 'render_alternates' ), 1 );
	}

	public function render_alternates() {
		if ( is_404() || is_search() ) {
			return;
		}

		$routable = $this->locales->routable();

		if ( count( $routable ) < 2 ) {
			return;
		}

		$path    = $this->router->canonical_path();
		$default = '';

		foreach ( $routable as $locale ) {
			$url = $this->url_for( $locale, $path );

			printf(
				'<link rel="alternate" hreflang="%1$s" href="%2$s" />' . "\n",
				esc_attr( $this->hreflang( $locale ) ),
				esc_url( $url )
			);

			if ( ! empty( $locale['is_source'] ) ) {
				$default = $url;
			}
		}

		if ( '' !== $default ) {
			printf(
				'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
				esc_url( $default )
			);
		}
	}

	/**
	 * Absolute URL for one locale variant of the current path.
	 *
	 * @param array  $locale Locale row.
	 * @param string $path   Home-relative canonical path.
	 * @return string
	 */
	private function url_for( array $locale, $path ) {
		$is_source = ! empty( $locale['is_source'] );
		$slug      = ( $is_source && ! $this->options->prefix_default_locale() )
			? ''
			: (string) $locale['url_slug'];

		return Urls::build( $path, $slug );
	}

	/**
	 * hreflang value. Crowdin language IDs are already BCP-47 shaped ("de", "pt-BR"),
	 * so they are used directly rather than the two-letter code, which would collapse
	 * regional variants onto each other.
	 *
	 * @param array $locale Locale row.
	 * @return string
	 */
	private function hreflang( array $locale ) {
		return (string) $locale['crowdin_id'];
	}
}

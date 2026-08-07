<?php
/**
 * Keep generated URLs inside the current locale.
 *
 * Only permalink-producing filters are touched. home_url() and site_url() are left
 * alone on purpose — prefixing those would corrupt admin, REST, AJAX and asset URLs.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Routing;

defined( 'ABSPATH' ) || exit;

class Url_Filters {

	/**
	 * @var Router
	 */
	private $router;

	public function __construct( Router $router ) {
		$this->router = $router;
	}

	public function register() {
		if ( is_admin() ) {
			return;
		}

		$filters = array(
			'post_link',
			'page_link',
			'post_type_link',
			'attachment_link',
			'term_link',
			'category_link',
			'tag_link',
			'day_link',
			'month_link',
			'year_link',
			'post_type_archive_link',
			'search_link',
			'feed_link',
			'get_pagenum_link',
			'get_comments_pagenum_link',
		);

		foreach ( $filters as $filter ) {
			add_filter( $filter, array( $this, 'localize' ), 20 );
		}

		// Menu items store resolved URLs, so they bypass the permalink filters above.
		add_filter( 'wp_nav_menu_objects', array( $this, 'localize_menu_items' ), 20 );

		add_filter( 'redirect_canonical', array( $this, 'guard_canonical_redirect' ), 10, 2 );
	}

	/**
	 * @param string $url Absolute URL.
	 * @return string
	 */
	public function localize( $url ) {
		$slug = $this->router->prefix_slug();

		if ( '' === $slug || ! is_string( $url ) ) {
			return $url;
		}

		return Urls::localize( $url, $slug );
	}

	/**
	 * @param array $items Menu item objects.
	 * @return array
	 */
	public function localize_menu_items( $items ) {
		$slug = $this->router->prefix_slug();

		if ( '' === $slug || ! is_array( $items ) ) {
			return $items;
		}

		foreach ( $items as $item ) {
			if ( isset( $item->url ) ) {
				$item->url = Urls::localize( $item->url, $slug );
			}
		}

		return $items;
	}

	/**
	 * Stop core's canonical redirect from fighting the prefix strip.
	 *
	 * Because REQUEST_URI has had the locale prefix removed, redirect_canonical()
	 * compares an unprefixed requested URL against a permalink that our filters have
	 * prefixed. It sees a mismatch and redirects to the prefixed URL — which strips
	 * again on the next request, and the two bounce forever.
	 *
	 * Re-applying the prefix before comparing makes an identical URL compare equal, so
	 * the bogus redirect is cancelled while genuine ones (missing trailing slash, wrong
	 * slug) still pass through with the prefix already in place.
	 *
	 * @param string|false $redirect_url  Where core wants to send the request.
	 * @param string       $requested_url What core believes was requested.
	 * @return string|false
	 */
	public function guard_canonical_redirect( $redirect_url, $requested_url ) {
		if ( ! $redirect_url || ! is_string( $requested_url ) ) {
			return $redirect_url;
		}

		$slug = $this->router->prefix_slug();

		if ( '' === $slug ) {
			return $redirect_url;
		}

		$localized = Urls::localize( $requested_url, $slug );

		if ( untrailingslashit( $localized ) === untrailingslashit( $redirect_url ) ) {
			return false;
		}

		return $redirect_url;
	}
}

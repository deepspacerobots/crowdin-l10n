<?php
/**
 * URL helpers shared by the router, the permalink filters and the SEO output.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Routing;

defined( 'ABSPATH' ) || exit;

class Urls {

	/**
	 * Path component of the site home, always with a trailing slash.
	 *
	 * Returns "/" for a root install and "/blog/" when WordPress lives in a
	 * subdirectory. Locale prefixes are inserted after this, never before it.
	 *
	 * @return string
	 */
	public static function home_path() {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			return '/';
		}

		return trailingslashit( $path );
	}

	/**
	 * Split a request URI into a home-relative path and its query string.
	 *
	 * @param string $request_uri Raw REQUEST_URI.
	 * @return array{0:string,1:string} Relative path without a leading slash, and query.
	 */
	public static function split( $request_uri ) {
		$parts = explode( '?', $request_uri, 2 );
		$path  = $parts[0];
		$query = isset( $parts[1] ) ? $parts[1] : '';
		$home  = self::home_path();

		if ( 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		return array( ltrim( (string) $path, '/' ), $query );
	}

	/**
	 * Rebuild an absolute request URI from a home-relative path.
	 *
	 * @param string $relative Home-relative path.
	 * @param string $query    Query string without the leading "?".
	 * @return string
	 */
	public static function to_request_uri( $relative, $query = '' ) {
		$uri = self::home_path() . ltrim( $relative, '/' );

		return '' !== $query ? $uri . '?' . $query : $uri;
	}

	/**
	 * Build an absolute URL for a home-relative path under a locale prefix.
	 *
	 * @param string $relative Home-relative path.
	 * @param string $slug     Locale slug, or empty for no prefix.
	 * @return string
	 */
	public static function build( $relative, $slug = '' ) {
		$relative = ltrim( (string) $relative, '/' );
		$prefix   = '' !== $slug ? trailingslashit( $slug ) : '';

		return home_url( '/' ) . $prefix . $relative;
	}

	/**
	 * Insert a locale prefix into an absolute URL that belongs to this site.
	 *
	 * External URLs and URLs outside the home path are returned untouched.
	 *
	 * @param string $url  Absolute URL.
	 * @param string $slug Locale slug.
	 * @return string
	 */
	public static function localize( $url, $slug ) {
		if ( '' === $slug || ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$home = home_url( '/' );

		if ( 0 !== strpos( $url, $home ) ) {
			return $url;
		}

		$rest = substr( $url, strlen( $home ) );

		// Already prefixed; do not double up.
		if ( 0 === strpos( $rest, $slug . '/' ) || $rest === $slug ) {
			return $url;
		}

		return $home . trailingslashit( $slug ) . $rest;
	}
}

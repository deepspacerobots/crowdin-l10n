<?php
/**
 * Locale detection and request rewriting.
 *
 * Rather than registering a duplicate set of rewrite rules per language — which
 * breaks the moment a theme or plugin adds a post type, feed, or paginated archive —
 * this strips the locale prefix from REQUEST_URI before WordPress parses it and lets
 * core route the remaining path exactly as it normally would. One code path, and it
 * keeps working with third-party rewrite rules for free.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Routing;

use CrowdinL10n\Settings\Options;
use CrowdinL10n\Store\Locales;

defined( 'ABSPATH' ) || exit;

class Router {

	/**
	 * @var Locales
	 */
	private $locales;

	/**
	 * @var Options
	 */
	private $options;

	/**
	 * Resolved locale row for this request.
	 *
	 * @var array|null
	 */
	private $locale = null;

	/**
	 * Home-relative path with any locale prefix removed.
	 *
	 * @var string
	 */
	private $canonical_path = '';

	/**
	 * Whether the incoming URL actually carried a locale prefix.
	 *
	 * @var bool
	 */
	private $prefix_present = false;

	public function __construct( Locales $locales, Options $options ) {
		$this->locales = $locales;
		$this->options = $options;
	}

	public function boot() {
		if ( $this->should_skip() ) {
			return;
		}

		$this->resolve();
		$this->maybe_redirect();

		add_filter( 'locale', array( $this, 'filter_locale' ) );
		add_filter( 'language_attributes', array( $this, 'filter_language_attributes' ) );
	}

	/* ---------------------------------------------------------------------
	 * Public state
	 * ------------------------------------------------------------------ */

	/**
	 * @return array|null
	 */
	public function current() {
		if ( null === $this->locale ) {
			$this->locale = $this->locales->source();
		}

		return $this->locale;
	}

	/**
	 * Crowdin language ID for this request, e.g. "de".
	 *
	 * @return string
	 */
	public function current_id() {
		$locale = $this->current();

		return $locale ? (string) $locale['crowdin_id'] : '';
	}

	/**
	 * @return string
	 */
	public function current_slug() {
		$locale = $this->current();

		return $locale ? (string) $locale['url_slug'] : '';
	}

	/**
	 * @return bool
	 */
	public function is_source() {
		$locale = $this->current();

		return $locale ? ! empty( $locale['is_source'] ) : true;
	}

	/**
	 * @return string
	 */
	public function canonical_path() {
		return $this->canonical_path;
	}

	/**
	 * Whether URLs generated for this request should carry a locale prefix.
	 *
	 * @return bool
	 */
	public function should_prefix() {
		if ( '' === $this->current_slug() ) {
			return false;
		}

		return ! $this->is_source() || $this->options->prefix_default_locale();
	}

	/**
	 * Slug to use when building URLs for this request, or empty for none.
	 *
	 * @return string
	 */
	public function prefix_slug() {
		return $this->should_prefix() ? $this->current_slug() : '';
	}

	/* ---------------------------------------------------------------------
	 * Filters
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $locale Incoming WordPress locale.
	 * @return string
	 */
	public function filter_locale( $locale ) {
		$current = $this->current();

		if ( $current && '' !== $current['wp_locale'] ) {
			return (string) $current['wp_locale'];
		}

		return $locale;
	}

	/**
	 * Correct dir="" for RTL target languages.
	 *
	 * @param string $output Existing attributes.
	 * @return string
	 */
	public function filter_language_attributes( $output ) {
		$current = $this->current();

		if ( ! $current || 'rtl' !== $current['text_direction'] || false !== strpos( $output, 'dir=' ) ) {
			return $output;
		}

		return $output . ' dir="rtl"';
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------ */

	/**
	 * Requests that must never be locale-routed.
	 *
	 * @return bool
	 */
	private function should_skip() {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return true;
		}

		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return true;
		}

		// REST_REQUEST is not defined this early, so match the path instead. The editor
		// passes locale explicitly rather than through the URL prefix.
		list( $relative ) = Urls::split( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		$rest_prefix      = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';

		if ( '' !== $rest_prefix && 0 === strpos( $relative, $rest_prefix . '/' ) ) {
			return true;
		}

		return ! $this->locales->routable();
	}

	/**
	 * Detect the locale prefix and rewrite REQUEST_URI without it.
	 */
	private function resolve() {
		$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		list( $relative, $query ) = Urls::split( $uri );

		$segments = explode( '/', $relative );
		$first    = isset( $segments[0] ) ? $segments[0] : '';
		$match    = '' !== $first ? $this->locales->by_slug( $first ) : null;

		if ( $match ) {
			array_shift( $segments );

			$this->locale         = $match;
			$this->prefix_present = true;
			$this->canonical_path = implode( '/', $segments );

			// Hand WordPress the URL as if the prefix had never been there.
			$_SERVER['REQUEST_URI'] = Urls::to_request_uri( $this->canonical_path, $query );

			return;
		}

		$this->locale         = $this->locales->source();
		$this->prefix_present = false;
		$this->canonical_path = $relative;
	}

	/**
	 * Enforce a single canonical URL form for the source language.
	 *
	 * Without this the same content answers at both /about and /en/about, which is
	 * duplicate content and splits any caching.
	 */
	private function maybe_redirect() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return;
		}

		if ( ! $this->is_source() ) {
			return;
		}

		$source = $this->locales->source();

		if ( ! $source || empty( $source['url_slug'] ) ) {
			return;
		}

		$wants_prefix = $this->options->prefix_default_locale();

		if ( $wants_prefix === $this->prefix_present ) {
			return;
		}

		$query  = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';
		$target = Urls::build( $this->canonical_path, $wants_prefix ? (string) $source['url_slug'] : '' );

		if ( '' !== $query ) {
			$target .= '?' . $query;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}
}

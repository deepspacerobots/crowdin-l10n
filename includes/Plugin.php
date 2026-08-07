<?php
/**
 * Service wiring and bootstrap.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n;

use CrowdinL10n\Admin\Editor_Assets;
use CrowdinL10n\Admin\Post_Fields_Metabox;
use CrowdinL10n\Crowdin\Branches;
use CrowdinL10n\Crowdin\Client;
use CrowdinL10n\Crowdin\Importer;
use CrowdinL10n\Crowdin\Labels;
use CrowdinL10n\Crowdin\Languages;
use CrowdinL10n\Crowdin\Pusher;
use CrowdinL10n\Content\Post_Sync;
use CrowdinL10n\Render\Content_Translator;
use CrowdinL10n\Render\Locale_Shortcode;
use CrowdinL10n\Render\Post_Fields;
use CrowdinL10n\Render\Shortcode;
use CrowdinL10n\Rest\Strings_Controller;
use CrowdinL10n\Routing\Router;
use CrowdinL10n\Routing\Seo;
use CrowdinL10n\Routing\Url_Filters;
use CrowdinL10n\Settings\Options;
use CrowdinL10n\Settings\Settings_Page;
use CrowdinL10n\Store\Locales;
use CrowdinL10n\Store\Mirror;
use CrowdinL10n\Store\Schema;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/**
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Resolved service instances.
	 *
	 * @var array
	 */
	private $services = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {}

	public function boot() {
		Schema::maybe_upgrade();

		$this->importer()->register();
		$this->pusher()->register();

		// Registered everywhere: shortcodes are also rendered by REST previews and by
		// anything calling do_shortcode() outside a front-end request.
		( new Shortcode( $this->router(), $this->mirror() ) )->register();
		( new Locale_Shortcode( $this->router() ) )->register();
		( new Strings_Controller( $this->mirror(), $this->locales() ) )->register();

		( new Editor_Assets() )->register();
		( new Post_Sync( $this->mirror() ) )->register();

		if ( is_admin() ) {
			( new Post_Fields_Metabox( $this->mirror(), $this->locales() ) )->register();
			( new Settings_Page( $this->options(), $this->client(), $this->languages(), $this->locales(), $this->importer(), $this->pusher(), $this->mirror() ) )->register();

			return;
		}

		// Must run before WP::parse_request() reads REQUEST_URI, which is why the whole
		// plugin boots on plugins_loaded rather than init.
		$this->router()->boot();

		( new Url_Filters( $this->router() ) )->register();
		( new Seo( $this->router(), $this->locales(), $this->options() ) )->register();
		( new Content_Translator( $this->router(), $this->mirror() ) )->register();
		( new Post_Fields( $this->router(), $this->mirror() ) )->register();
	}

	public function router() {
		return $this->service( Router::class, function () {
			return new Router( $this->locales(), $this->options() );
		} );
	}

	public function labels() {
		return $this->service( Labels::class, function () {
			return new Labels( $this->client() );
		} );
	}

	public function pusher() {
		return $this->service( Pusher::class, function () {
			return new Pusher( $this->client(), $this->branches(), $this->labels(), $this->mirror() );
		} );
	}

	public function importer() {
		return $this->service( Importer::class, function () {
			return new Importer( $this->client(), $this->branches(), $this->locales(), $this->mirror(), $this->options() );
		} );
	}

	public function options() {
		return $this->service( Options::class, static function () {
			return new Options();
		} );
	}

	public function locales() {
		return $this->service( Locales::class, static function () {
			return new Locales();
		} );
	}

	public function mirror() {
		return $this->service( Mirror::class, static function () {
			return new Mirror();
		} );
	}

	public function client() {
		return $this->service( Client::class, function () {
			return new Client( $this->options() );
		} );
	}

	public function branches() {
		return $this->service( Branches::class, function () {
			return new Branches( $this->client(), $this->options() );
		} );
	}

	public function languages() {
		return $this->service( Languages::class, function () {
			return new Languages( $this->client(), $this->locales(), $this->options() );
		} );
	}

	/**
	 * Lazily instantiate and memoise a service.
	 *
	 * @param string   $key     Service key.
	 * @param callable $factory Factory closure.
	 * @return mixed
	 */
	private function service( $key, callable $factory ) {
		if ( ! isset( $this->services[ $key ] ) ) {
			$this->services[ $key ] = $factory();
		}

		return $this->services[ $key ];
	}
}

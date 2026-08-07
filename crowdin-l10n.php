<?php
/**
 * Plugin Name:       Crowdin Localization
 * Description:       Locale routing, Crowdin-backed string translation, and an inline translation format for the block editor.
 * Version:           0.1.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Text Domain:       crowdin-l10n
 *
 * Requires WordPress 6.7 for WP_HTML_Tag_Processor::set_modifiable_text(), which the
 * render layer uses to swap translated text into inline spans.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n;

defined( 'ABSPATH' ) || exit;

define( 'CRL_VERSION', '0.1.0' );
define( 'CRL_FILE', __FILE__ );
define( 'CRL_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRL_URL', plugin_dir_url( __FILE__ ) );

/**
 * Minimal PSR-4 style autoloader. Class CrowdinL10n\Foo\Bar_Baz maps to
 * includes/Foo/Bar_Baz.php. No Composer in this project by design.
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = __NAMESPACE__ . '\\';

		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$path     = CRL_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

register_activation_hook( __FILE__, array( Store\Schema::class, 'install' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		flush_rewrite_rules();
		wp_clear_scheduled_hook( Crowdin\Importer::CRON_HOOK );
	}
);

add_action(
	'plugins_loaded',
	static function () {
		Plugin::instance()->boot();
	},
	1
);

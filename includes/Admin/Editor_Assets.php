<?php
/**
 * Enqueue the block editor bundle.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Admin;

defined( 'ABSPATH' ) || exit;

class Editor_Assets {

	const HANDLE = 'crowdin-l10n-editor';

	public function register() {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	public function enqueue() {
		$asset_file = CRL_DIR . 'build/index.asset.php';

		if ( ! is_readable( $asset_file ) ) {
			// The bundle has not been built. Say so in the console rather than failing
			// silently, since the format simply will not appear in the toolbar.
			add_action(
				'admin_footer',
				static function () {
					printf(
						'<script>console.warn(%s);</script>',
						wp_json_encode( 'Crowdin L10n: build/ is missing. Run `npm install && npm run build` in the plugin directory.' )
					);
				}
			);

			return;
		}

		$asset = require $asset_file;

		wp_enqueue_script(
			self::HANDLE,
			CRL_URL . 'build/index.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( self::HANDLE, 'crowdin-l10n' );

		$style = CRL_DIR . 'build/index.css';

		if ( is_readable( $style ) ) {
			wp_enqueue_style(
				self::HANDLE,
				CRL_URL . 'build/index.css',
				array(),
				$asset['version']
			);
		}
	}
}

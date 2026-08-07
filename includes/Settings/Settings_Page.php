<?php
/**
 * Admin settings screen.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Settings;

use CrowdinL10n\Crowdin\Client;
use CrowdinL10n\Crowdin\Importer;
use CrowdinL10n\Crowdin\Languages;
use CrowdinL10n\Crowdin\Pusher;
use CrowdinL10n\Store\Locales;
use CrowdinL10n\Store\Mirror;

defined( 'ABSPATH' ) || exit;

class Settings_Page {

	const MENU_SLUG  = 'crowdin-l10n';
	const CAPABILITY = 'manage_options';
	const NONCE      = 'crl_settings';

	/**
	 * @var Options
	 */
	private $options;

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Languages
	 */
	private $languages;

	/**
	 * @var Locales
	 */
	private $locales;

	/**
	 * @var Importer
	 */
	private $importer;

	/**
	 * @var Pusher
	 */
	private $pusher;

	/**
	 * @var Mirror
	 */
	private $mirror;

	public function __construct( Options $options, Client $client, Languages $languages, Locales $locales, Importer $importer, Pusher $pusher, Mirror $mirror ) {
		$this->options   = $options;
		$this->client    = $client;
		$this->languages = $languages;
		$this->locales   = $locales;
		$this->importer  = $importer;
		$this->pusher    = $pusher;
		$this->mirror    = $mirror;
	}

	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_crl_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_crl_sync_languages', array( $this, 'handle_sync' ) );
		add_action( 'admin_post_crl_test_connection', array( $this, 'handle_test' ) );
		add_action( 'admin_post_crl_import', array( $this, 'handle_import' ) );
		add_action( 'admin_post_crl_push', array( $this, 'handle_push' ) );
		add_action( 'admin_post_crl_retry_failed', array( $this, 'handle_retry' ) );
		add_action( 'admin_post_crl_save_slugs', array( $this, 'handle_save_slugs' ) );
	}

	public function add_menu() {
		add_options_page(
			__( 'Crowdin Localization', 'crowdin-l10n' ),
			__( 'Crowdin L10n', 'crowdin-l10n' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	public function handle_save() {
		$this->guard();

		$values = array(
			'prefix_default_locale' => ! empty( $_POST['prefix_default_locale'] ),
		);

		// A credential pinned by a constant is not editable here, so leave it alone.
		foreach ( array( 'access_token', 'project_id', 'organization' ) as $field ) {
			if ( $this->options->is_locked( $field ) || ! isset( $_POST[ $field ] ) ) {
				continue;
			}

			$values[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
		}

		if ( isset( $_POST['branch_name'] ) ) {
			$values['branch_name'] = sanitize_text_field( wp_unslash( $_POST['branch_name'] ) );
		}

		$this->options->update( $values );

		$this->redirect( 'saved' );
	}

	public function handle_test() {
		$this->guard();

		$project = $this->client->get_project();

		if ( is_wp_error( $project ) ) {
			$this->redirect( 'test-failed', $project->get_error_message() );
		}

		$this->redirect(
			'test-ok',
			sprintf(
				/* translators: 1: project name, 2: source language ID. */
				__( 'Connected to "%1$s" (source language: %2$s).', 'crowdin-l10n' ),
				isset( $project['name'] ) ? $project['name'] : '?',
				isset( $project['sourceLanguageId'] ) ? $project['sourceLanguageId'] : '?'
			)
		);
	}

	public function handle_sync() {
		$this->guard();

		$result = $this->languages->sync();

		if ( is_wp_error( $result ) ) {
			$this->redirect( 'sync-failed', $result->get_error_message() );
		}

		$this->redirect( 'synced' );
	}

	public function handle_import() {
		$this->guard();

		// A full import is a long chain of API calls; a default PHP time limit will cut
		// it off partway on any project of real size.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$result = $this->importer->run();

		if ( is_wp_error( $result ) ) {
			$this->redirect( 'import-failed', $result->get_error_message() );
		}

		$this->redirect(
			'imported',
			sprintf(
				/* translators: 1: string count, 2: translation count, 3: locale count, 4: skipped count. */
				__( '%1$d strings and %2$d translations across %3$d locales. %4$d skipped as pending local changes.', 'crowdin-l10n' ),
				(int) $result['strings'],
				(int) $result['translations'],
				(int) $result['locales'],
				(int) $result['skipped']
			)
		);
	}

	public function handle_push() {
		$this->guard();

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$result = $this->pusher->drain();

		if ( is_wp_error( $result ) ) {
			$this->redirect( 'push-failed', $result->get_error_message() );
		}

		$this->redirect(
			'pushed',
			sprintf(
				/* translators: 1: created, 2: updated, 3: translations, 4: labeled, 5: failed. */
				__( '%1$d strings created, %2$d updated, %3$d translations pushed, %4$d labeled, %5$d failed.', 'crowdin-l10n' ),
				(int) $result['created'],
				(int) $result['updated'],
				(int) $result['pushed'],
				(int) $result['labeled'],
				(int) $result['failed']
			)
		);
	}

	public function handle_retry() {
		$this->guard();

		$count = $this->pusher->retry_failed();

		$this->redirect(
			'retry-queued',
			sprintf(
				/* translators: %d: number of rows re-queued. */
				__( '%d failed rows re-queued.', 'crowdin-l10n' ),
				$count
			)
		);
	}

	public function handle_save_slugs() {
		$this->guard();

		$slugs = isset( $_POST['slug'] ) ? (array) wp_unslash( $_POST['slug'] ) : array();
		$seen  = array();

		foreach ( $slugs as $id => $slug ) {
			$slug = sanitize_title( $slug );

			// Refuse to create a duplicate; the last writer would otherwise win silently.
			if ( '' !== $slug && isset( $seen[ $slug ] ) ) {
				$this->redirect( 'slug-duplicate', $slug );
			}

			if ( '' !== $slug ) {
				$seen[ $slug ] = true;
			}

			$this->locales->set_slug( (int) $id, $slug );
		}

		$this->redirect( 'slugs-saved' );
	}

	private function guard() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'crowdin-l10n' ) );
		}

		check_admin_referer( self::NONCE );
	}

	/**
	 * @param string $notice  Notice code.
	 * @param string $message Optional detail.
	 */
	private function redirect( $notice, $message = '' ) {
		$args = array(
			'page'       => self::MENU_SLUG,
			'crl_notice' => $notice,
		);

		if ( '' !== $message ) {
			$args['crl_message'] = rawurlencode( $message );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * View
	 * ------------------------------------------------------------------ */

	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$source     = $this->locales->source();
		$targets    = $this->locales->targets();
		$conflicted = $this->locales->conflicted();
		$last_sync  = (string) $this->options->get( 'last_language_sync', '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Crowdin Localization', 'crowdin-l10n' ); ?></h1>

			<?php $this->render_notice(); ?>

			<h2><?php esc_html_e( 'Connection', 'crowdin-l10n' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="crl_save_settings">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="crl-token"><?php esc_html_e( 'Access token', 'crowdin-l10n' ); ?></label></th>
						<td>
							<input
								type="password"
								id="crl-token"
								name="access_token"
								class="regular-text"
								autocomplete="off"
								value="<?php echo esc_attr( $this->options->is_locked( 'access_token' ) ? '' : (string) $this->options->get( 'access_token', '' ) ); ?>"
								<?php disabled( $this->options->is_locked( 'access_token' ) ); ?>
							>
							<p class="description"><?php echo esc_html( $this->source_label( 'access_token' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="crl-project"><?php esc_html_e( 'Project ID', 'crowdin-l10n' ); ?></label></th>
						<td>
							<input
								type="text"
								id="crl-project"
								name="project_id"
								class="regular-text"
								value="<?php echo esc_attr( $this->options->is_locked( 'project_id' ) ? '' : (string) $this->options->get( 'project_id', '' ) ); ?>"
								<?php disabled( $this->options->is_locked( 'project_id' ) ); ?>
							>
							<p class="description"><?php echo esc_html( $this->source_label( 'project_id' ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="crl-org"><?php esc_html_e( 'Organization', 'crowdin-l10n' ); ?></label></th>
						<td>
							<input
								type="text"
								id="crl-org"
								name="organization"
								class="regular-text"
								value="<?php echo esc_attr( $this->options->is_locked( 'organization' ) ? '' : (string) $this->options->get( 'organization', '' ) ); ?>"
								<?php disabled( $this->options->is_locked( 'organization' ) ); ?>
							>
							<p class="description"><?php esc_html_e( 'Crowdin Enterprise subdomain only. Leave empty for crowdin.com.', 'crowdin-l10n' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="crl-branch"><?php esc_html_e( 'Branch', 'crowdin-l10n' ); ?></label></th>
						<td>
							<input
								type="text"
								id="crl-branch"
								name="branch_name"
								class="regular-text"
								value="<?php echo esc_attr( (string) $this->options->get( 'branch_name', 'wordpress' ) ); ?>"
							>
							<p class="description">
								<?php esc_html_e( 'Strings in a string-based project must belong to a branch. This one is created automatically if it does not exist. Point staging and production at different branches to keep their strings apart.', 'crowdin-l10n' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Routing', 'crowdin-l10n' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Default locale prefix', 'crowdin-l10n' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="prefix_default_locale" value="1" <?php checked( $this->options->prefix_default_locale() ); ?>>
								<?php esc_html_e( 'Include the language code in URLs for the default locale', 'crowdin-l10n' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Whichever form is not canonical is permanently redirected to the one that is, so a page is never reachable at two URLs.', 'crowdin-l10n' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="crl_test_connection">
				<?php
				submit_button(
					__( 'Test connection', 'crowdin-l10n' ),
					'secondary',
					'submit',
					true,
					$this->options->is_configured() ? array() : array( 'disabled' => 'disabled' )
				);
				?>
			</form>

			<h2><?php esc_html_e( 'Push queue', 'crowdin-l10n' ); ?></h2>
			<?php
			$queue     = $this->mirror->queue_counts();
			$next_push = wp_next_scheduled( Pusher::CRON_HOOK );
			?>
			<p class="description">
				<?php esc_html_e( 'Edits made in WordPress are saved locally straight away and sent to Crowdin in the background, so a slow response never blocks the editor.', 'crowdin-l10n' ); ?>
				<?php if ( $next_push ) : ?>
					<br>
					<?php
					printf(
						/* translators: %s: human-readable time difference. */
						esc_html__( 'Next scheduled push in %s.', 'crowdin-l10n' ),
						esc_html( human_time_diff( (int) $next_push ) )
					);
					?>
				<?php endif; ?>
			</p>

			<table class="widefat striped" style="max-width:32em;margin-bottom:1em;">
				<tbody>
					<tr>
						<td><?php esc_html_e( 'Strings waiting', 'crowdin-l10n' ); ?></td>
						<td><strong><?php echo esc_html( (string) $queue['strings'] ); ?></strong></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Translations waiting', 'crowdin-l10n' ); ?></td>
						<td><strong><?php echo esc_html( (string) $queue['translations'] ); ?></strong></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Failed', 'crowdin-l10n' ); ?></td>
						<td>
							<strong<?php echo $queue['errors'] > 0 ? ' style="color:#d63638;"' : ''; ?>>
								<?php echo esc_html( (string) $queue['errors'] ); ?>
							</strong>
						</td>
					</tr>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:.5em;">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="crl_push">
				<?php
				submit_button(
					__( 'Push now', 'crowdin-l10n' ),
					'secondary',
					'submit',
					false,
					$this->options->is_configured() ? array() : array( 'disabled' => 'disabled' )
				);
				?>
			</form>

			<?php if ( $queue['errors'] > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="action" value="crl_retry_failed">
					<?php submit_button( __( 'Retry failed', 'crowdin-l10n' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>

			<h2 style="margin-top:2em;"><?php esc_html_e( 'Import from Crowdin', 'crowdin-l10n' ); ?></h2>
			<?php
			$last_import = (string) $this->options->get( 'last_import', '' );
			$last_error  = (string) $this->options->get( 'last_import_error', '' );
			$next_run    = wp_next_scheduled( Importer::CRON_HOOK );
			?>
			<p class="description">
				<?php esc_html_e( 'Translations changed in Crowdin are pulled in on a daily schedule. Values still queued to push from WordPress are left alone so an import cannot discard an unsent edit.', 'crowdin-l10n' ); ?>
				<br>
				<?php if ( '' !== $last_import ) : ?>
					<?php
					printf(
						/* translators: %s: human-readable time difference. */
						esc_html__( 'Last import %s ago.', 'crowdin-l10n' ),
						esc_html( human_time_diff( (int) strtotime( $last_import ) ) )
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'No import has run yet.', 'crowdin-l10n' ); ?>
				<?php endif; ?>
				<?php if ( $next_run ) : ?>
					<?php
					printf(
						/* translators: %s: human-readable time difference. */
						' ' . esc_html__( 'Next scheduled run in %s.', 'crowdin-l10n' ),
						esc_html( human_time_diff( (int) $next_run ) )
					);
					?>
				<?php endif; ?>
			</p>

			<?php if ( '' !== $last_error ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<strong><?php esc_html_e( 'The last import failed:', 'crowdin-l10n' ); ?></strong>
						<?php echo esc_html( $last_error ); ?>
					</p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="crl_import">
				<?php
				submit_button(
					__( 'Reimport from Crowdin now', 'crowdin-l10n' ),
					'secondary',
					'submit',
					true,
					$this->options->is_configured() ? array() : array( 'disabled' => 'disabled' )
				);
				?>
			</form>

			<h2><?php esc_html_e( 'Languages', 'crowdin-l10n' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Languages are defined in Crowdin, not here. The default locale is the project source language.', 'crowdin-l10n' ); ?>
				<?php if ( '' !== $last_sync ) : ?>
					<br>
					<?php
					printf(
						/* translators: %s: human-readable time difference. */
						esc_html__( 'Last synced %s ago.', 'crowdin-l10n' ),
						esc_html( human_time_diff( (int) strtotime( $last_sync ) ) )
					);
					?>
				<?php endif; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:1em;">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="crl_sync_languages">
				<?php
				submit_button(
					__( 'Sync languages from Crowdin', 'crowdin-l10n' ),
					'secondary',
					'submit',
					false,
					$this->options->is_configured() ? array() : array( 'disabled' => 'disabled' )
				);
				?>
			</form>

			<?php if ( $conflicted ) : ?>
				<div class="notice notice-warning">
					<p>
						<strong><?php esc_html_e( 'Some languages need a URL slug.', 'crowdin-l10n' ); ?></strong>
						<?php esc_html_e( 'These share a two-letter code with another language, so no slug was assigned automatically. They will not be routable until you give each one a unique slug below.', 'crowdin-l10n' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="crl_save_slugs">

				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Language', 'crowdin-l10n' ); ?></th>
							<th><?php esc_html_e( 'Crowdin ID', 'crowdin-l10n' ); ?></th>
							<th><?php esc_html_e( 'URL slug', 'crowdin-l10n' ); ?></th>
							<th><?php esc_html_e( 'WordPress locale', 'crowdin-l10n' ); ?></th>
							<th><?php esc_html_e( 'Role', 'crowdin-l10n' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $source && ! $targets ) : ?>
							<tr>
								<td colspan="5"><?php esc_html_e( 'No languages yet. Save your credentials, then sync.', 'crowdin-l10n' ); ?></td>
							</tr>
						<?php endif; ?>

						<?php foreach ( array_filter( array_merge( array( $source ), $targets ) ) as $locale ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $locale['name'] ); ?></strong></td>
								<td><code><?php echo esc_html( $locale['crowdin_id'] ); ?></code></td>
								<td>
									<input
										type="text"
										name="slug[<?php echo esc_attr( $locale['id'] ); ?>]"
										value="<?php echo esc_attr( (string) $locale['url_slug'] ); ?>"
										size="8"
										<?php if ( ! empty( $locale['has_slug_conflict'] ) ) : ?>
											placeholder="<?php esc_attr_e( 'required', 'crowdin-l10n' ); ?>"
											style="border-color:#d63638;"
										<?php endif; ?>
									>
								</td>
								<td><code><?php echo esc_html( $locale['wp_locale'] ); ?></code></td>
								<td>
									<?php if ( ! empty( $locale['is_source'] ) ) : ?>
										<?php esc_html_e( 'Source (default)', 'crowdin-l10n' ); ?>
									<?php else : ?>
										<?php esc_html_e( 'Target', 'crowdin-l10n' ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php submit_button( __( 'Save slugs', 'crowdin-l10n' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Describe where a credential is currently coming from.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	private function source_label( $field ) {
		switch ( $this->options->get_source( $field ) ) {
			case Options::SOURCE_CONSTANT:
				return __( 'Set by a PHP constant and cannot be changed here.', 'crowdin-l10n' );
			case Options::SOURCE_ENV:
				return __( 'Currently read from the environment. Saving a value here will take precedence.', 'crowdin-l10n' );
			case Options::SOURCE_OPTION:
				return __( 'Stored in the database.', 'crowdin-l10n' );
			default:
				return __( 'Not set.', 'crowdin-l10n' );
		}
	}

	private function render_notice() {
		$notice = isset( $_GET['crl_notice'] ) ? sanitize_key( wp_unslash( $_GET['crl_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( '' === $notice ) {
			return;
		}

		$detail = isset( $_GET['crl_message'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['crl_message'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		$map = array(
			'saved'          => array( 'success', __( 'Settings saved.', 'crowdin-l10n' ) ),
			'synced'         => array( 'success', __( 'Languages synced from Crowdin.', 'crowdin-l10n' ) ),
			'slugs-saved'    => array( 'success', __( 'URL slugs saved.', 'crowdin-l10n' ) ),
			'pushed'         => array( 'success', __( 'Push complete.', 'crowdin-l10n' ) ),
			'push-failed'    => array( 'error', __( 'Push failed.', 'crowdin-l10n' ) ),
			'retry-queued'   => array( 'success', __( 'Retry queued.', 'crowdin-l10n' ) ),
			'imported'       => array( 'success', __( 'Import complete.', 'crowdin-l10n' ) ),
			'import-failed'  => array( 'error', __( 'Import failed.', 'crowdin-l10n' ) ),
			'test-ok'        => array( 'success', __( 'Connection successful.', 'crowdin-l10n' ) ),
			'test-failed'    => array( 'error', __( 'Connection failed.', 'crowdin-l10n' ) ),
			'sync-failed'    => array( 'error', __( 'Sync failed.', 'crowdin-l10n' ) ),
			'slug-duplicate' => array( 'error', __( 'That URL slug is already in use by another language.', 'crowdin-l10n' ) ),
		);

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		list( $type, $message ) = $map[ $notice ];

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s%3$s</p></div>',
			esc_attr( $type ),
			esc_html( $message ),
			'' !== $detail ? ' ' . esc_html( $detail ) : ''
		);
	}
}

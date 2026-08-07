<?php
/**
 * Branch resolution.
 *
 * String-based Crowdin projects have no files, but every string still belongs to a
 * branch: branchId is required by POST /projects/{projectId}/strings. This resolves
 * the plugin's branch once and caches its ID so pushes do not pay a lookup each time.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Crowdin;

use CrowdinL10n\Settings\Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Branches {

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Options
	 */
	private $options;

	public function __construct( Client $client, Options $options ) {
		$this->client  = $client;
		$this->options = $options;
	}

	/**
	 * Resolve the configured branch, creating it if it does not exist yet.
	 *
	 * @param bool $refresh Skip the cached ID and re-resolve.
	 * @return int|WP_Error Crowdin branch ID.
	 */
	public function ensure( $refresh = false ) {
		$cached = (int) $this->options->get( 'branch_id', 0 );

		if ( ! $refresh && $cached > 0 ) {
			return $cached;
		}

		$name     = $this->branch_name();
		$branches = $this->client->list_branches();

		if ( is_wp_error( $branches ) ) {
			return $branches;
		}

		foreach ( (array) $branches as $branch ) {
			if ( isset( $branch['name'], $branch['id'] ) && $branch['name'] === $name ) {
				return $this->remember( (int) $branch['id'] );
			}
		}

		$created = $this->client->add_branch( $name, __( 'WordPress content', 'crowdin-l10n' ) );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		if ( empty( $created['id'] ) ) {
			return new WP_Error(
				'crl_branch_failed',
				__( 'Crowdin did not return an ID for the newly created branch.', 'crowdin-l10n' )
			);
		}

		return $this->remember( (int) $created['id'] );
	}

	/**
	 * The branch name this site pushes into.
	 *
	 * @return string
	 */
	public function branch_name() {
		$name = (string) $this->options->get( 'branch_name', '' );

		if ( '' === trim( $name ) ) {
			$name = 'wordpress';
		}

		/**
		 * Filter the Crowdin branch name used for WordPress content.
		 *
		 * Useful for pointing staging and production at separate branches.
		 *
		 * @param string $name Branch name.
		 */
		return (string) apply_filters( 'crl_branch_name', $name );
	}

	/**
	 * @param int $id Branch ID.
	 * @return int
	 */
	private function remember( $id ) {
		$this->options->update( array( 'branch_id' => $id ) );

		return $id;
	}
}

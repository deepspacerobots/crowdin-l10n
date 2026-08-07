<?php
/**
 * Typed access to plugin configuration.
 *
 * Resolution order for credentials, highest priority first:
 *
 *   1. PHP constant  — lets production pin a value that the UI cannot override.
 *   2. Saved option  — the admin settings screen, the intended source of truth.
 *   3. Environment   — real env vars, then a .env file. Development convenience only.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Settings;

use CrowdinL10n\Support\Env;

defined( 'ABSPATH' ) || exit;

class Options {

	const OPTION_KEY = 'crl_settings';

	const SOURCE_CONSTANT = 'constant';
	const SOURCE_OPTION   = 'option';
	const SOURCE_ENV      = 'env';
	const SOURCE_NONE     = 'none';

	/**
	 * Cached option payload.
	 *
	 * @var array|null
	 */
	private $cache = null;

	public function all() {
		if ( null === $this->cache ) {
			$this->cache = wp_parse_args(
				(array) get_option( self::OPTION_KEY, array() ),
				$this->defaults()
			);
		}

		return $this->cache;
	}

	public function defaults() {
		return array(
			'access_token'          => '',
			'project_id'            => '',
			'organization'          => '',
			'branch_name'           => 'wordpress',
			'branch_id'             => 0,
			'prefix_default_locale' => false,
			'source_language_id'    => '',
			'last_language_sync'    => '',
			'last_import'           => '',
			'last_import_error'     => '',
		);
	}

	/**
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Persist a partial update.
	 *
	 * @param array $values Key => value pairs.
	 */
	public function update( array $values ) {
		$current = $this->all();
		$merged  = array_merge( $current, $values );

		// A branch ID is only meaningful within the project it came from, and a branch
		// name is only resolved once. If either changes, drop the cached ID so the next
		// push re-resolves instead of writing strings into another project's branch.
		$project_changed = isset( $values['project_id'] ) && $values['project_id'] !== $current['project_id'];
		$branch_changed  = isset( $values['branch_name'] ) && $values['branch_name'] !== $current['branch_name'];

		if ( ( $project_changed || $branch_changed ) && ! isset( $values['branch_id'] ) ) {
			$merged['branch_id'] = 0;
		}

		update_option( self::OPTION_KEY, $merged );
		$this->cache = $merged;
	}

	public function get_access_token() {
		return $this->resolve( 'CRL_CROWDIN_TOKEN', 'access_token', array( 'CROWDIN_ACCESS_TOKEN', 'CROWDIN_PERSONAL_TOKEN', 'CROWDIN_TOKEN' ) );
	}

	public function get_project_id() {
		return $this->resolve( 'CRL_CROWDIN_PROJECT_ID', 'project_id', array( 'CROWDIN_PROJECT_ID' ) );
	}

	/**
	 * Crowdin Enterprise organization subdomain. Empty for crowdin.com.
	 */
	public function get_organization() {
		return $this->resolve( 'CRL_CROWDIN_ORGANIZATION', 'organization', array( 'CROWDIN_ORGANIZATION' ) );
	}

	/**
	 * Where a credential is currently coming from, for display in the UI.
	 *
	 * @param string $field One of access_token|project_id|organization.
	 * @return string One of the SOURCE_* constants.
	 */
	public function get_source( $field ) {
		$map = array(
			'access_token' => array( 'CRL_CROWDIN_TOKEN', array( 'CROWDIN_ACCESS_TOKEN', 'CROWDIN_PERSONAL_TOKEN', 'CROWDIN_TOKEN' ) ),
			'project_id'   => array( 'CRL_CROWDIN_PROJECT_ID', array( 'CROWDIN_PROJECT_ID' ) ),
			'organization' => array( 'CRL_CROWDIN_ORGANIZATION', array( 'CROWDIN_ORGANIZATION' ) ),
		);

		if ( ! isset( $map[ $field ] ) ) {
			return self::SOURCE_NONE;
		}

		list( $constant, $env_keys ) = $map[ $field ];

		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return self::SOURCE_CONSTANT;
		}

		$stored = (string) $this->get( $field, '' );

		if ( '' !== $stored ) {
			return self::SOURCE_OPTION;
		}

		foreach ( $env_keys as $env_key ) {
			if ( '' !== Env::get( $env_key ) ) {
				return self::SOURCE_ENV;
			}
		}

		return self::SOURCE_NONE;
	}

	/**
	 * True when a credential is pinned by a constant and the UI must not edit it.
	 *
	 * @param string $field Field name.
	 * @return bool
	 */
	public function is_locked( $field ) {
		return self::SOURCE_CONSTANT === $this->get_source( $field );
	}

	public function prefix_default_locale() {
		return (bool) $this->get( 'prefix_default_locale', false );
	}

	public function is_configured() {
		return '' !== $this->get_access_token() && '' !== $this->get_project_id();
	}

	/**
	 * Walk the constant -> option -> env chain.
	 *
	 * @param string   $constant  Constant name.
	 * @param string   $option    Option key.
	 * @param string[] $env_keys  Environment variable names to try in order.
	 * @return string
	 */
	private function resolve( $constant, $option, array $env_keys ) {
		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return (string) constant( $constant );
		}

		$stored = (string) $this->get( $option, '' );

		if ( '' !== $stored ) {
			return $stored;
		}

		foreach ( $env_keys as $env_key ) {
			$value = Env::get( $env_key );

			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}
}

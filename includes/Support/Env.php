<?php
/**
 * Development-only .env reader.
 *
 * There is no Composer in this project, so no phpdotenv. This is a deliberately
 * small parser used ONLY as a last-resort fallback for local development; the
 * admin settings screen is the real source of configuration.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Support;

defined( 'ABSPATH' ) || exit;

class Env {

	/**
	 * Parsed key => value pairs, or null before the first read.
	 *
	 * @var array|null
	 */
	private static $vars = null;

	/**
	 * Read a variable from the real environment, falling back to a .env file.
	 *
	 * @param string $key     Variable name.
	 * @param string $default Value when unset.
	 * @return string
	 */
	public static function get( $key, $default = '' ) {
		$value = getenv( $key );

		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}

		$vars = self::load();

		return isset( $vars[ $key ] ) ? $vars[ $key ] : $default;
	}

	/**
	 * Locate and parse the nearest .env file, once per request.
	 *
	 * @return array
	 */
	private static function load() {
		if ( null !== self::$vars ) {
			return self::$vars;
		}

		self::$vars = array();

		foreach ( self::candidate_paths() as $path ) {
			if ( ! is_readable( $path ) ) {
				continue;
			}

			self::$vars = self::parse( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			break;
		}

		return self::$vars;
	}

	/**
	 * Places a .env might live, nearest first.
	 *
	 * @return string[]
	 */
	private static function candidate_paths() {
		$paths = array(
			CRL_DIR . '.env',
			ABSPATH . '.env',
			dirname( ABSPATH ) . '/.env',
		);

		/**
		 * Filter the .env lookup paths.
		 *
		 * @param string[] $paths Absolute file paths.
		 */
		return (array) apply_filters( 'crl_env_paths', $paths );
	}

	/**
	 * Parse .env contents. Supports KEY=value, quoting, comments and `export`.
	 *
	 * @param string $contents Raw file contents.
	 * @return array
	 */
	private static function parse( $contents ) {
		$vars  = array();
		$lines = preg_split( '/\r\n|\r|\n/', $contents );

		foreach ( (array) $lines as $line ) {
			$line = trim( $line );

			if ( '' === $line || 0 === strpos( $line, '#' ) || false === strpos( $line, '=' ) ) {
				continue;
			}

			if ( 0 === strpos( $line, 'export ' ) ) {
				$line = trim( substr( $line, 7 ) );
			}

			list( $key, $value ) = explode( '=', $line, 2 );

			$key   = trim( $key );
			$value = trim( $value );

			if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $key ) ) {
				continue;
			}

			$length = strlen( $value );

			if ( $length >= 2 ) {
				$first = $value[0];
				$last  = $value[ $length - 1 ];

				if ( ( '"' === $first && '"' === $last ) || ( "'" === $first && "'" === $last ) ) {
					$value = substr( $value, 1, -1 );

					if ( '"' === $first ) {
						$value = str_replace( array( '\\n', '\\"' ), array( "\n", '"' ), $value );
					}
				} else {
					// Strip trailing inline comment on unquoted values.
					$value = trim( (string) preg_replace( '/\s+#.*$/', '', $value ) );
				}
			}

			$vars[ $key ] = $value;
		}

		return $vars;
	}
}

<?php
/**
 * Sync the locale registry from the Crowdin project.
 *
 * Crowdin is the single source of truth for which languages exist. The source
 * language comes from the project's sourceLanguageId, so the plugin never offers a
 * "default locale" picker that could disagree with Crowdin.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Crowdin;

use CrowdinL10n\Settings\Options;
use CrowdinL10n\Store\Locales;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Languages {

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Locales
	 */
	private $locales;

	/**
	 * @var Options
	 */
	private $options;

	public function __construct( Client $client, Locales $locales, Options $options ) {
		$this->client  = $client;
		$this->locales = $locales;
		$this->options = $options;
	}

	/**
	 * Pull languages from Crowdin and reconcile the local table.
	 *
	 * @return array|WP_Error Summary counts, or an error.
	 */
	public function sync() {
		$project = $this->client->get_project();

		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$source_id  = isset( $project['sourceLanguageId'] ) ? (string) $project['sourceLanguageId'] : '';
		$target_ids = isset( $project['targetLanguageIds'] ) ? (array) $project['targetLanguageIds'] : array();

		if ( '' === $source_id ) {
			return new WP_Error(
				'crl_no_source_language',
				__( 'The Crowdin project did not report a source language.', 'crowdin-l10n' )
			);
		}

		$languages = $this->collect_language_objects( $project, $source_id, $target_ids );

		if ( is_wp_error( $languages ) ) {
			return $languages;
		}

		// Everything not returned by Crowdin becomes inactive rather than deleted, so
		// existing translations survive a language being temporarily removed.
		$this->locales->deactivate_all();

		$order = 0;

		foreach ( $languages as $language ) {
			$this->upsert_language( $language, $source_id, $order++ );
		}

		$this->resolve_slugs();

		$this->options->update(
			array(
				'source_language_id' => $source_id,
				'last_language_sync' => current_time( 'mysql', true ),
			)
		);

		$this->locales->flush();

		// A project can list its source language in targetLanguageIds too, so count
		// distinct targets rather than the raw array.
		$distinct_targets = array_diff( array_unique( $target_ids ), array( $source_id ) );

		return array(
			'source'    => $source_id,
			'targets'   => count( $distinct_targets ),
			'conflicts' => count( $this->locales->conflicted() ),
		);
	}

	/**
	 * Resolve full language objects for the source and every target.
	 *
	 * The project payload may include expanded targetLanguages; when it does not we
	 * fall back to the global /languages registry and filter it.
	 *
	 * @param array  $project    Project payload.
	 * @param string $source_id  Source language ID.
	 * @param array  $target_ids Target language IDs.
	 * @return array|WP_Error
	 */
	private function collect_language_objects( array $project, $source_id, array $target_ids ) {
		$wanted = array_values( array_unique( array_merge( array( $source_id ), $target_ids ) ) );
		$found  = array();

		foreach ( array( 'targetLanguages', 'sourceLanguage' ) as $key ) {
			if ( empty( $project[ $key ] ) ) {
				continue;
			}

			$entries = isset( $project[ $key ]['id'] ) ? array( $project[ $key ] ) : (array) $project[ $key ];

			foreach ( $entries as $entry ) {
				if ( is_array( $entry ) && isset( $entry['id'] ) ) {
					$found[ (string) $entry['id'] ] = $entry;
				}
			}
		}

		$missing = array_diff( $wanted, array_keys( $found ) );

		if ( $missing ) {
			$registry = $this->client->list_languages();

			if ( is_wp_error( $registry ) ) {
				return $registry;
			}

			foreach ( (array) $registry as $entry ) {
				if ( is_array( $entry ) && isset( $entry['id'] ) && in_array( (string) $entry['id'], $missing, true ) ) {
					$found[ (string) $entry['id'] ] = $entry;
				}
			}
		}

		$ordered = array();

		foreach ( $wanted as $id ) {
			if ( isset( $found[ $id ] ) ) {
				$ordered[] = $found[ $id ];
			}
		}

		if ( ! $ordered ) {
			return new WP_Error(
				'crl_no_languages',
				__( 'Could not resolve any language definitions from Crowdin.', 'crowdin-l10n' )
			);
		}

		return $ordered;
	}

	/**
	 * Write one language row, preserving any slug already assigned.
	 *
	 * @param array  $language  Crowdin language object.
	 * @param string $source_id Source language ID.
	 * @param int    $order     Display order.
	 */
	private function upsert_language( array $language, $source_id, $order ) {
		$crowdin_id = (string) $language['id'];
		$existing   = $this->locales->by_crowdin_id( $crowdin_id );

		$data = array(
			'crowdin_id'     => $crowdin_id,
			'name'           => isset( $language['name'] ) ? (string) $language['name'] : $crowdin_id,
			'two_letters'    => isset( $language['twoLettersCode'] ) ? (string) $language['twoLettersCode'] : '',
			'wp_locale'      => $this->map_wp_locale( $language ),
			'text_direction' => ( isset( $language['textDirection'] ) && 'rtl' === $language['textDirection'] ) ? 'rtl' : 'ltr',
			'is_source'      => $crowdin_id === $source_id ? 1 : 0,
			'is_active'      => 1,
			'sort_order'     => $order,
		);

		// Only propose a slug for rows that do not have one yet; never churn a slug an
		// admin has already resolved, since URLs would break.
		if ( ! $existing || empty( $existing['url_slug'] ) ) {
			$data['url_slug'] = null;
		}

		$this->locales->upsert( $data );
	}

	/**
	 * After all rows exist, assign two-letter slugs where they are unambiguous.
	 *
	 * pt-BR and pt-PT both yield "pt". Rather than letting one shadow the other we
	 * leave both unassigned and flag the conflict for an admin to resolve.
	 */
	private function resolve_slugs() {
		$rows  = $this->locales->all();
		$taken = array();

		foreach ( $rows as $row ) {
			if ( ! empty( $row['url_slug'] ) ) {
				$taken[ strtolower( $row['url_slug'] ) ] = true;
			}
		}

		$counts = array();

		foreach ( $rows as $row ) {
			if ( empty( $row['is_active'] ) || ! empty( $row['url_slug'] ) ) {
				continue;
			}

			$candidate = strtolower( (string) $row['two_letters'] );

			if ( '' === $candidate ) {
				continue;
			}

			$counts[ $candidate ] = isset( $counts[ $candidate ] ) ? $counts[ $candidate ] + 1 : 1;
		}

		foreach ( $rows as $row ) {
			if ( empty( $row['is_active'] ) || ! empty( $row['url_slug'] ) ) {
				continue;
			}

			$candidate = strtolower( (string) $row['two_letters'] );
			$conflict  = '' === $candidate
				|| isset( $taken[ $candidate ] )
				|| ( isset( $counts[ $candidate ] ) && $counts[ $candidate ] > 1 );

			if ( $conflict ) {
				$this->locales->upsert(
					array(
						'crowdin_id'        => $row['crowdin_id'],
						'url_slug'          => null,
						'has_slug_conflict' => 1,
					)
				);

				continue;
			}

			$taken[ $candidate ] = true;

			$this->locales->upsert(
				array(
					'crowdin_id'        => $row['crowdin_id'],
					'url_slug'          => $candidate,
					'has_slug_conflict' => 0,
				)
			);
		}
	}

	/**
	 * Map a Crowdin language to a WordPress locale (de-DE => de_DE).
	 *
	 * @param array $language Crowdin language object.
	 * @return string
	 */
	private function map_wp_locale( array $language ) {
		$locale = isset( $language['locale'] ) ? (string) $language['locale'] : '';

		if ( '' === $locale && isset( $language['twoLettersCode'] ) ) {
			$locale = (string) $language['twoLettersCode'];
		}

		$wp_locale = str_replace( '-', '_', $locale );

		/**
		 * Filter the Crowdin language to WordPress locale mapping.
		 *
		 * WordPress locale slugs do not always match BCP-47 (e.g. Crowdin's "zh-CN"
		 * against WordPress's "zh_CN", or regional variants that WordPress ships under
		 * a different name). Use this to correct any that do not line up.
		 *
		 * @param string $wp_locale Derived WordPress locale.
		 * @param array  $language  Crowdin language object.
		 */
		return (string) apply_filters( 'crl_wp_locale', $wp_locale, $language );
	}
}

<?php
/**
 * Per-locale translations for a post's title and excerpt.
 *
 * Source text comes from the post itself and is registered by Post_Sync; this box
 * only edits the translations. Keeping the two separate means the title can be
 * changed normally in the editor without this box having to be involved.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Admin;

use CrowdinL10n\Crowdin\Pusher;
use CrowdinL10n\Store\Locales;
use CrowdinL10n\Store\Mirror;
use WP_Post;

defined( 'ABSPATH' ) || exit;

class Post_Fields_Metabox {

	const NONCE  = 'crl_post_fields';
	const FIELDS = array( 'title', 'excerpt' );

	/**
	 * @var Mirror
	 */
	private $mirror;

	/**
	 * @var Locales
	 */
	private $locales;

	public function __construct( Mirror $mirror, Locales $locales ) {
		$this->mirror  = $mirror;
		$this->locales = $locales;
	}

	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );

		// Priority 20: after Post_Sync has registered the source strings on the same
		// hook, so there is a row to attach translations to.
		add_action( 'wp_after_insert_post', array( $this, 'save' ), 20, 2 );
	}

	public function add() {
		$types = (array) apply_filters(
			'crl_translatable_post_types',
			get_post_types( array( 'public' => true ) )
		);

		foreach ( $types as $type ) {
			add_meta_box(
				'crl-post-fields',
				__( 'Translations', 'crowdin-l10n' ),
				array( $this, 'render' ),
				$type,
				'normal',
				'default'
			);
		}
	}

	/**
	 * @param WP_Post $post Post.
	 */
	public function render( $post ) {
		$targets = $this->locales->targets();

		wp_nonce_field( self::NONCE, self::NONCE );

		if ( ! $targets ) {
			printf(
				'<p>%s</p>',
				esc_html__( 'No target languages yet. Sync languages in the plugin settings.', 'crowdin-l10n' )
			);

			return;
		}

		$sources = array(
			'title'   => (string) $post->post_title,
			'excerpt' => (string) $post->post_excerpt,
		);

		$labels = array(
			'title'   => __( 'Title', 'crowdin-l10n' ),
			'excerpt' => __( 'Excerpt', 'crowdin-l10n' ),
		);

		echo '<p class="description">';
		esc_html_e(
			'Source text comes from the post itself. Changes are sent to Crowdin in the background.',
			'crowdin-l10n'
		);
		echo '</p>';

		foreach ( self::FIELDS as $field ) {
			$row = $this->mirror->get_string_by_identifier( "post.{$post->ID}.{$field}" );
			$values = $row ? $this->mirror->get_translations( (int) $row['id'] ) : array();

			printf( '<h4 style="margin-bottom:.25em;">%s</h4>', esc_html( $labels[ $field ] ) );

			if ( '' === trim( $sources[ $field ] ) ) {
				printf(
					'<p class="description" style="margin-top:0;">%s</p>',
					esc_html__( 'Nothing to translate yet — add this field to the post first, then save.', 'crowdin-l10n' )
				);

				continue;
			}

			printf(
				'<p class="description" style="margin-top:0;">%s</p>',
				esc_html( $sources[ $field ] )
			);

			echo '<table class="form-table" role="presentation"><tbody>';

			foreach ( $targets as $locale ) {
				$id    = sprintf( 'crl-%s-%s', $field, sanitize_key( $locale['crowdin_id'] ) );
				$value = isset( $values[ $locale['crowdin_id'] ] ) ? $values[ $locale['crowdin_id'] ] : '';

				echo '<tr>';
				printf(
					'<th scope="row" style="width:12em;"><label for="%1$s">%2$s</label></th>',
					esc_attr( $id ),
					esc_html( sprintf( '%s (%s)', $locale['name'], $locale['crowdin_id'] ) )
				);
				printf(
					'<td><textarea id="%1$s" name="crl_meta[%2$s][%3$s]" rows="2" class="large-text" dir="%4$s">%5$s</textarea></td>',
					esc_attr( $id ),
					esc_attr( $field ),
					esc_attr( $locale['crowdin_id'] ),
					esc_attr( $locale['text_direction'] ),
					esc_textarea( $value )
				);
				echo '</tr>';
			}

			echo '</tbody></table>';
		}
	}

	/**
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post.
	 */
	public function save( $post_id, $post = null ) {
		$post_id = (int) $post_id;

		// The block editor saves via REST first, without this form. Bailing when the
		// nonce is absent stops that request from being read as "all fields cleared".
		if ( ! isset( $_POST[ self::NONCE ] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) ) {
			return;
		}

		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$submitted = isset( $_POST['crl_meta'] ) ? wp_unslash( $_POST['crl_meta'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( ! is_array( $submitted ) ) {
			return;
		}

		$valid  = wp_list_pluck( $this->locales->targets(), 'crowdin_id' );
		$queued = false;

		foreach ( self::FIELDS as $field ) {
			if ( empty( $submitted[ $field ] ) || ! is_array( $submitted[ $field ] ) ) {
				continue;
			}

			$row = $this->mirror->get_string_by_identifier( "post.{$post_id}.{$field}" );

			if ( ! $row ) {
				continue;
			}

			foreach ( $submitted[ $field ] as $locale => $value ) {
				if ( ! in_array( $locale, $valid, true ) ) {
					continue;
				}

				$value   = sanitize_textarea_field( (string) $value );
				$current = $this->mirror->get_translation( (int) $row['id'], $locale );

				// Only queue genuine changes; otherwise every post save would re-push
				// every translation on it.
				if ( $current && (string) $current['value'] === $value ) {
					continue;
				}

				if ( ! $current && '' === $value ) {
					continue;
				}

				$this->mirror->set_translation( (int) $row['id'], $locale, $value, array( 'push_state' => 'pending' ) );
				$queued = true;
			}
		}

		if ( $queued ) {
			Pusher::queue();
		}
	}
}

<?php
/**
 * Reconcile source strings from post content on save.
 *
 * The span's text in post_content is the authority for source language text — it is
 * literally what renders for the source locale. Authors edit it inline like any other
 * text, without opening the popover, so the mirror has to follow post_content rather
 * than expect the editor UI to report changes.
 *
 * Without this, a string could only ever be changed through the popover, and an
 * ordinary inline edit would silently diverge from Crowdin forever.
 *
 * @package CrowdinL10n
 */

namespace CrowdinL10n\Content;

use CrowdinL10n\Crowdin\Pusher;
use CrowdinL10n\Render\Content_Translator;
use CrowdinL10n\Store\Mirror;
use WP_HTML_Tag_Processor;
use WP_Post;

defined( 'ABSPATH' ) || exit;

class Post_Sync {

	/**
	 * @var Mirror
	 */
	private $mirror;

	public function __construct( Mirror $mirror ) {
		$this->mirror = $mirror;
	}

	public function register() {
		// wp_after_insert_post rather than save_post: it fires once the post and all of
		// its metadata are final, so post_content is what will actually be served.
		add_action( 'wp_after_insert_post', array( $this, 'sync' ), 10, 2 );
	}

	/**
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 */
	public function sync( $post_id, $post = null ) {
		$post_id = (int) $post_id;

		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return;
		}

		$context = $this->context_for( $post );
		$queued  = false;

		foreach ( $this->post_fields( $post ) as $field => $text ) {
			if ( $this->register_string( "post.{$post->ID}.{$field}", $text, $context, (int) $post->ID, $field ) ) {
				$queued = true;
			}
		}

		$pairs = $this->extract( (string) $post->post_content );

		foreach ( $pairs as $identifier => $text ) {
			if ( $this->register_string( $identifier, $text, $context, $post_id, null ) ) {
				$queued = true;
			}
		}

		if ( $queued ) {
			Pusher::queue();
		}
	}

	/**
	 * Upsert one string, leaving it alone when nothing actually changed.
	 *
	 * @param string      $identifier Identifier.
	 * @param string      $text       Source text.
	 * @param string      $context    Translator context.
	 * @param int         $post_id    Owning post.
	 * @param string|null $field      Post field name, or null for inline strings.
	 * @return bool Whether a push was queued.
	 */
	private function register_string( $identifier, $text, $context, $post_id, $field ) {
		$existing = $this->mirror->get_string_by_identifier( $identifier );

		// Nothing changed: leave push_state alone so re-saving a post does not re-push
		// every string it contains.
		if (
			$existing
			&& (string) $existing['source_text'] === $text
			&& (string) $existing['context'] === $context
			&& (int) $existing['post_id'] === $post_id
		) {
			return false;
		}

		$data = array(
			'identifier'  => $identifier,
			'source_text' => $text,
			'context'     => $context,
			'post_id'     => $post_id,
			'push_state'  => 'pending',
		);

		if ( null !== $field ) {
			$data['field'] = $field;
		}

		$this->mirror->upsert_string( $data );

		return true;
	}

	/**
	 * Translatable post fields, skipping empties.
	 *
	 * Registering a string for every post's title creates one Crowdin string per post,
	 * which is the intent — but only for post types that are actually public, and only
	 * where there is something to translate.
	 *
	 * @param WP_Post $post Post.
	 * @return array field => text
	 */
	private function post_fields( WP_Post $post ) {
		/**
		 * Filter which post types have their title and excerpt translated.
		 *
		 * @param string[] $types Post type names.
		 */
		$types = (array) apply_filters(
			'crl_translatable_post_types',
			get_post_types( array( 'public' => true ) )
		);

		if ( ! in_array( $post->post_type, $types, true ) ) {
			return array();
		}

		$fields = array(
			'title'   => (string) $post->post_title,
			'excerpt' => (string) $post->post_excerpt,
		);

		return array_filter(
			$fields,
			static function ( $text ) {
				return '' !== trim( $text );
			}
		);
	}

	/**
	 * Pull identifier => source text out of rendered post content.
	 *
	 * @param string $content Post content.
	 * @return array
	 */
	private function extract( $content ) {
		if ( '' === $content || false === strpos( $content, Content_Translator::ATTR_KEY ) ) {
			return array();
		}

		$processor = new WP_HTML_Tag_Processor( $content );
		$pairs     = array();
		$expecting = null;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( null !== $expecting ) {
				if ( '#text' === $type ) {
					// get_modifiable_text() returns decoded text, which is what belongs in
					// the mirror and in Crowdin — not the escaped HTML form.
					$pairs[ $expecting ] = $processor->get_modifiable_text();
				}

				$expecting = null;
			}

			if ( '#tag' !== $type || 'SPAN' !== $processor->get_tag() || $processor->is_tag_closer() ) {
				continue;
			}

			$key = $processor->get_attribute( Content_Translator::ATTR_KEY );

			if ( is_string( $key ) && '' !== $key ) {
				$expecting = $key;
			}
		}

		return array_filter(
			$pairs,
			static function ( $text ) {
				return '' !== trim( (string) $text );
			}
		);
	}

	/**
	 * Translator context for strings owned by a post.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private function context_for( WP_Post $post ) {
		$parts = array_filter(
			array(
				$post->post_title,
				get_permalink( $post ),
			)
		);

		/**
		 * Filter the Crowdin context recorded for a post's strings.
		 *
		 * @param string  $context Context text.
		 * @param WP_Post $post    Post.
		 */
		return (string) apply_filters( 'crl_post_context', implode( "\n", $parts ), $post );
	}
}

<?php
/**
 * Reads posts the way a logged-out visitor sees them.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads posts the way a logged-out visitor sees them.
 */
final class AISCB_Content {
	/**
	 * A source post is available only while it could still be returned by the
	 * public site search: published, not password protected, and of a public,
	 * searchable post type.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_source_post_available( int $post_id ): bool {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post
			|| 'publish' !== $post->post_status
			|| '' !== (string) $post->post_password
			|| ! in_array( $post->post_type, AISCB_Search::get_searchable_post_types(), true )
		) {
			return false;
		}

		/**
		 * Filters whether the chatbot may use a public post. Return false to keep
		 * a post out of search results, answers, and saved knowledge, for example
		 * when a membership plugin restricts it.
		 *
		 * @param bool    $searchable Whether the post may be used.
		 * @param WP_Post $post       The post.
		 */
		return (bool) apply_filters( 'aiscb_is_post_searchable', true, $post );
	}

	/**
	 * Collects the readable text of a post's configured custom fields. Arrays,
	 * serialized values, and JSON are flattened; URLs and empty values are
	 * dropped. Each field is labelled with its key so values such as prices
	 * keep their meaning.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function get_post_meta_search_text( int $post_id ): string {
		$settings = AISCB_Settings::get_settings();
		$patterns = (array) ( $settings['search_meta_keys'] ?? array() );

		if ( empty( $patterns ) ) {
			return '';
		}

		$lines = array();

		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			$key = (string) $key;

			if ( AISCB_Settings::is_internal_meta_key( $key ) || ! self::meta_key_matches_patterns( $key, $patterns ) ) {
				continue;
			}

			$texts = array();

			foreach ( (array) $values as $value ) {
				$texts = array_merge( $texts, self::flatten_meta_value( $value ) );
			}

			$texts = array_values( array_unique( array_filter( $texts ) ) );

			if ( ! empty( $texts ) ) {
				$lines[] = sprintf( '%s: %s', trim( str_replace( array( '_', '-' ), ' ', $key ) ), implode( ' / ', $texts ) );
			}
		}

		$text = implode( "\n", $lines );

		if ( AISCB_Text::unicode_length( $text ) > AISite_Search_Chatbot::META_TEXT_LIMIT ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, AISite_Search_Chatbot::META_TEXT_LIMIT, 'UTF-8' ) : substr( $text, 0, AISite_Search_Chatbot::META_TEXT_LIMIT );
		}

		return $text;
	}

	/**
	 * Whether a custom field key matches a configured key, which may end in "*".
	 *
	 * @param string $key      Custom field key.
	 * @param array  $patterns Configured keys.
	 * @return bool
	 */
	private static function meta_key_matches_patterns( string $key, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			$pattern = (string) $pattern;

			if ( '*' === substr( $pattern, -1 ) ? 0 === strpos( $key, substr( $pattern, 0, -1 ) ) : $key === $pattern ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Collects the readable text inside a custom field value.
	 *
	 * @param mixed $value Value to process.
	 * @param int   $depth Current nesting depth.
	 * @return array
	 */
	private static function flatten_meta_value( $value, int $depth = 0 ): array {
		if ( $depth > 5 ) {
			return array();
		}

		if ( is_string( $value ) ) {
			$value = maybe_unserialize( $value );
		}

		if ( is_string( $value ) ) {
			$trimmed = trim( $value );

			if ( '' !== $trimmed && in_array( $trimmed[0], array( '[', '{' ), true ) ) {
				$decoded = json_decode( $trimmed, true );

				if ( is_array( $decoded ) ) {
					return self::flatten_meta_value( $decoded, $depth + 1 );
				}
			}

			$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( self::strip_unregistered_shortcodes( $trimmed ) ) ) );

			return ( '' === $text || preg_match( '#^(https?:)?//\S+$#i', $text ) ) ? array() : array( $text );
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return array( (string) $value );
		}

		if ( is_array( $value ) ) {
			$texts = array();

			foreach ( $value as $item ) {
				$texts = array_merge( $texts, self::flatten_meta_value( $item, $depth + 1 ) );
			}

			return $texts;
		}

		return array();
	}

	/**
	 * Returns the visible text of posts with dynamic output, keyed by post ID.
	 *
	 * @param array $post_types Post type names.
	 * @return array
	 */
	public static function get_shortcode_search_texts( array $post_types ): array {
		static $texts_by_types = array();

		$settings = AISCB_Settings::get_settings();

		if ( empty( $settings['search_shortcode_output'] ) || empty( $post_types ) ) {
			return array();
		}

		$cache_key = implode( ',', $post_types );

		if ( isset( $texts_by_types[ $cache_key ] ) ) {
			return $texts_by_types[ $cache_key ];
		}

		global $wpdb;

		$type_placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		// Core blocks are serialized without a namespace ("<!-- wp:paragraph"),
		// so a "namespace/name" block comment identifies a plugin block.
		$params = array_merge( $post_types, array( '%' . $wpdb->esc_like( '[' ) . '%', '<!-- wp:[a-z0-9-]+/[a-z0-9-]+', AISite_Search_Chatbot::SHORTCODE_SEARCH_CANDIDATE_LIMIT ) );
		// Only placeholder scaffolding is concatenated; every value is passed through prepare().
		$sql      = "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$type_placeholders}) AND post_status = 'publish' AND post_password = '' AND ( post_content LIKE %s OR post_content REGEXP %s ) ORDER BY post_date_gmt DESC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$post_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

		if ( ! empty( $post_ids ) ) {
			_prime_post_caches( $post_ids, false, true );
		}

		$texts        = array();
		$renders_left = AISite_Search_Chatbot::SHORTCODE_RENDERS_PER_REQUEST;

		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post instanceof WP_Post || ! self::is_source_post_available( $post_id ) || ! self::content_has_dynamic_output( (string) $post->post_content ) ) {
				continue;
			}

			$cached   = get_post_meta( $post_id, AISite_Search_Chatbot::SHORTCODE_TEXT_META_KEY, true );
			$is_fresh = is_array( $cached )
				&& isset( $cached['version'], $cached['modified'], $cached['rendered_at'], $cached['text'] )
				&& AISite_Search_Chatbot::SHORTCODE_TEXT_VERSION === $cached['version']
				&& $cached['modified'] === $post->post_modified_gmt
				&& ( time() - (int) $cached['rendered_at'] ) < AISite_Search_Chatbot::SHORTCODE_TEXT_TTL;

			if ( ! $is_fresh && $renders_left > 0 ) {
				--$renders_left;
				$text = trim( preg_replace( '/\s+/u', ' ', self::render_post_content_text( $post ) ) );

				if ( AISCB_Text::unicode_length( $text ) > AISite_Search_Chatbot::SHORTCODE_TEXT_LIMIT ) {
					$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, AISite_Search_Chatbot::SHORTCODE_TEXT_LIMIT, 'UTF-8' ) : substr( $text, 0, AISite_Search_Chatbot::SHORTCODE_TEXT_LIMIT );
				}

				$cached = array(
					'version'     => AISite_Search_Chatbot::SHORTCODE_TEXT_VERSION,
					'modified'    => $post->post_modified_gmt,
					'rendered_at' => time(),
					'text'        => $text,
				);
				update_post_meta( $post_id, AISite_Search_Chatbot::SHORTCODE_TEXT_META_KEY, $cached );
			}

			// A stale copy is still better than skipping the post; it is
			// refreshed on a later request once the render budget allows. Copies
			// from before the text was always rendered as a visitor are not used.
			if ( is_array( $cached ) && AISite_Search_Chatbot::SHORTCODE_TEXT_VERSION === ( $cached['version'] ?? 0 ) && ! empty( $cached['text'] ) ) {
				$texts[ $post_id ] = (string) $cached['text'];
			}
		}

		$texts_by_types[ $cache_key ] = $texts;

		return $texts;
	}

	/**
	 * Whether content has a registered shortcode or a dynamic block from a
	 * plugin.
	 *
	 * @param string $content Text to process.
	 * @return bool
	 */
	private static function content_has_dynamic_output( string $content ): bool {
		if ( false !== strpos( $content, '[' ) && preg_match( '/' . get_shortcode_regex() . '/', $content ) ) {
			return true;
		}

		if ( ! preg_match_all( '#<!-- wp:([a-z0-9-]+/[a-z0-9-]+)#', $content, $matches ) ) {
			return false;
		}

		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( array_unique( $matches[1] ) as $block_name ) {
			$block_type = $registry->get_registered( $block_name );

			if ( $block_type && $block_type->is_dynamic() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the text a visitor who is not logged in sees on the post's page.
	 * Running "the_content" lets plugins that restrict or replace content there
	 * do the same here, and always rendering as a visitor keeps member-only text
	 * out of caches, saved knowledge, and other people's answers.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function render_post_content_text( WP_Post $post ): string {
		static $rendered = array();

		if ( '' === trim( (string) $post->post_content ) ) {
			return '';
		}

		$key = $post->ID . ':' . md5( $post->post_content );

		if ( ! isset( $rendered[ $key ] ) ) {
			$rendered[ $key ] = self::render_as_visitor(
				$post,
				static function () use ( $post ): string {
					return (string) apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
				}
			);
		}

		return $rendered[ $key ];
	}

	/**
	 * Returns the excerpt a visitor who is not logged in sees.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public static function get_visitor_excerpt( WP_Post $post ): string {
		if ( ! has_excerpt( $post ) ) {
			return wp_trim_words( self::render_post_content_text( $post ), 55 );
		}

		return self::render_as_visitor(
			$post,
			static function () use ( $post ): string {
				return do_shortcode( get_the_excerpt( $post ) );
			}
		);
	}

	/**
	 * Removes shortcode tags that nothing handles, which WordPress leaves in the
	 * page as they are. This happens when the plugin that adds them is inactive.
	 * Text between an opening and a closing tag is kept, and so are code
	 * examples and ordinary text in brackets such as "[note]".
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public static function strip_unregistered_shortcodes( string $html ): string {
		if ( false === strpos( $html, '[' ) ) {
			return $html;
		}

		preg_match_all( '~\[/([a-z][a-z0-9_-]*)\]~i', $html, $closing_tags );
		$closed_names = array_flip( $closing_tags[1] );
		$stripped     = preg_replace_callback(
			'~(?:<(pre|code)\b.*?</\1>|<!--.*?-->|<[^>]*>|\[\[[^\[\]]*\]\])(*SKIP)(*FAIL)|([a-z0-9_$\]]?)\[(/?)([a-z][a-z0-9_-]*)(\s[^\[\]<>]*)?/?\]~isu',
			static function ( array $matches ) use ( $closed_names ): string {
				$name       = $matches[4];
				$has_values = isset( $matches[5] ) && 1 === preg_match( '/[\w-]\s*=\s*\S/u', $matches[5] );
				// An underscore name alone may also be code, such as $row[user_name].
				$is_shortcode = '/' === $matches[3]
					|| $has_values
					|| isset( $closed_names[ $name ] )
					|| ( '' === $matches[2] && 1 === preg_match( '/^[a-z0-9]+(?:_[a-z0-9]+)+$/', $name ) );

				return $is_shortcode && ! shortcode_exists( $name ) ? $matches[2] . ' ' : $matches[0];
			},
			$html
		);

		return is_string( $stripped ) ? $stripped : $html;
	}

	/**
	 * Runs a callback that outputs post HTML as a logged-out visitor with the
	 * post set up as the current one, and returns the result as plain text.
	 *
	 * @param WP_Post  $post     The post.
	 * @param callable $callback Outputs the HTML.
	 * @return string
	 */
	private static function render_as_visitor( WP_Post $post, callable $callback ): string {
		$user_id       = get_current_user_id();
		$previous_post = $GLOBALS['post'] ?? null;

		if ( $user_id > 0 ) {
			wp_set_current_user( 0 );
		}

		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
		setup_postdata( $post );
		ob_start();

		try {
			$html = $callback();
		} finally {
			// Anything a filter prints directly would break the JSON response.
			ob_end_clean();
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the earlier value.

			if ( $previous_post instanceof WP_Post ) {
				setup_postdata( $previous_post );
			}

			if ( $user_id > 0 ) {
				wp_set_current_user( $user_id );
			}
		}

		$text = html_entity_decode( wp_strip_all_tags( self::strip_unregistered_shortcodes( (string) $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// "the_content" curls quotes; undo it so the text matches what visitors type.
		return trim( str_replace( array( '‘', '’', '′', '“', '”', '″' ), array( "'", "'", "'", '"', '"', '"' ), $text ) );
	}
}

<?php
/**
 * Searches the site content.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Searches the site content.
 */
final class AISCB_Search {
	/**
	 * Returns the unique post IDs of search results.
	 *
	 * @param array $results Search results.
	 * @return array
	 */
	public static function get_result_ids( array $results ): array {
		$ids = array();

		foreach ( $results as $result ) {
			$post_id = isset( $result['id'] ) ? absint( $result['id'] ) : 0;

			if ( $post_id > 0 ) {
				$ids[] = $post_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Post types the chatbot may read: public ones that the site itself also
	 * includes in its search.
	 *
	 * @return array
	 */
	public static function get_searchable_post_types(): array {
		$post_types = get_post_types(
			array(
				'public'              => true,
				'exclude_from_search' => false,
			),
			'names'
		);
		unset( $post_types['attachment'] );

		/**
		 * Filters the post types the chatbot searches.
		 *
		 * @param string[] $post_types Post type names.
		 */
		return array_values( (array) apply_filters( 'aiscb_searchable_post_types', array_values( $post_types ) ) );
	}

	/**
	 * Searches the site for a visitor message and drops outdated versions of the
	 * same page.
	 *
	 * @param string                          $message           Visitor message.
	 * @param array                           $settings          Plugin settings.
	 * @param array                           $route             Result of analyze_message_route().
	 * @param AISCB_AI_Usage_Accumulator|null $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	public static function search_site_content( string $message, array $settings = array(), array $route = array(), ?AISCB_AI_Usage_Accumulator $usage_accumulator = null ): array {
		$post_types = self::get_searchable_post_types();
		$queries    = AISCB_Search_Query::resolve_search_queries( $message, $settings, $route, $usage_accumulator );
		$results    = self::search_site_content_by_queries( $queries, $post_types );

		if ( empty( $results ) ) {
			$results = self::search_site_content_by_like_matching( $queries, $post_types );
		}

		return self::drop_superseded_results( $results );
	}

	/**
	 * Removes numbers, date units, brackets, and spaces from a text so versions
	 * of it compare as equal.
	 *
	 * @param string $text  Text to process.
	 * @param int    $limit Upper limit.
	 * @return string
	 */
	private static function normalize_text_for_supersede_check( string $text, int $limit ): string {
		$text = (string) preg_replace( '/[0-9０-９]+\s*[年月日時分]?|[()（）【】\[\]「」]|\s+/u', '', wp_strip_all_tags( $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit, 'UTF-8' ) : substr( $text, 0, $limit );
	}

	/**
	 * Title, opening body text and publish time of a post, with dates and
	 * numbers removed so that successive versions of the same notice (e.g.
	 * "Hours change from Oct 1" / "Hours change from Nov 1") compare as equal.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private static function get_supersede_signature( int $post_id ): array {
		static $cache = array();

		if ( isset( $cache[ $post_id ] ) ) {
			return $cache[ $post_id ];
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			$cache[ $post_id ] = array();
			return array();
		}

		$cache[ $post_id ] = array(
			'title' => self::normalize_text_for_supersede_check( get_the_title( $post ), 100 ),
			'body'  => self::normalize_text_for_supersede_check( strip_shortcodes( (string) $post->post_content ), 300 ),
			'time'  => (int) get_post_time( 'U', true, $post ),
		);

		return $cache[ $post_id ];
	}

	/**
	 * A post is superseded by a newer post whose title and opening text are
	 * nearly identical once dates and numbers are ignored. Requiring the body
	 * to match as well keeps series posts ("Part 1" / "Part 2") and monthly
	 * reports, which share a title pattern but differ in content.
	 *
	 * @param array $older Signature of the older post.
	 * @param array $newer Signature of the newer post.
	 * @return bool
	 */
	private static function is_superseded_by( array $older, array $newer ): bool {
		if ( empty( $older ) || empty( $newer ) || $newer['time'] <= $older['time'] || '' === $older['title'] ) {
			return false;
		}

		return AISCB_Knowledge_Matcher::calculate_question_similarity_score( $older['title'], $newer['title'] ) >= 0.7
			&& AISCB_Knowledge_Matcher::calculate_question_similarity_score( $older['body'], $newer['body'] ) >= 0.6;
	}

	/**
	 * Whether one of the results is a newer version of a post.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $results Search results.
	 * @return bool
	 */
	public static function is_post_superseded_by_results( int $post_id, array $results ): bool {
		$signature = self::get_supersede_signature( $post_id );

		foreach ( $results as $result ) {
			$result_id = isset( $result['id'] ) ? (int) $result['id'] : 0;

			if ( $result_id !== $post_id && self::is_superseded_by( $signature, self::get_supersede_signature( $result_id ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drops search results that a newer result supersedes, so outdated
	 * versions of the same information are neither sent to the AI nor listed
	 * as sources. Runs locally on the search results with no AI cost.
	 *
	 * @param array $results Search results.
	 * @return array
	 */
	private static function drop_superseded_results( array $results ): array {
		return array_values(
			array_filter(
				$results,
				static function ( array $result ) use ( $results ): bool {
					return ! self::is_post_superseded_by_results( (int) $result['id'], $results );
				}
			)
		);
	}

	/**
	 * Time-dependent candidates are still saved as drafts (never discarded, so
	 * lasting facts like "supported since 2020" are not lost) but are marked for
	 * review before approval. The AI verdict comes free with the generation
	 * call; the local date check is a no-cost backstop.
	 *
	 * @param array $candidate Generated knowledge.
	 * @return bool
	 */
	public static function needs_date_review( array $candidate ): bool {
		return ! empty( $candidate['time_sensitive'] ) || self::contains_specific_date( (string) $candidate['question_generalized'] . ' ' . (string) $candidate['answer_generalized'] );
	}

	/**
	 * Adds the date review marker to a note.
	 *
	 * @param string $note Note text.
	 * @return string
	 */
	public static function prepend_date_review_note( string $note ): string {
		return trim( __( 'Needs review: this answer may contain dates or time-limited information. Check that it will stay valid before approving.', 'ai-site-search-chatbot' ) . ' ' . $note );
	}

	/**
	 * Whether a text mentions a specific day.
	 *
	 * @param string $text Text to process.
	 * @return bool
	 */
	public static function contains_specific_date( string $text ): bool {
		return 1 === preg_match( '/[0-9０-９]{1,2}\s*月\s*[0-9０-９]{1,2}\s*日|(?<!\d)\d{4}[\/.-]\d{1,2}[\/.-]\d{1,2}(?!\d)/u', $text );
	}

	/**
	 * Searches titles, content, custom fields, and dynamic output for each query.
	 *
	 * @param array $queries    Search queries.
	 * @param array $post_types Post type names.
	 * @return array
	 */
	private static function search_site_content_by_queries( array $queries, array $post_types ): array {
		$results  = array();
		$seen_ids = array();

		foreach ( $queries as $query_string ) {
			if ( count( $results ) >= 10 ) {
				break;
			}

			$query = new WP_Query(
				array(
					's'                   => $query_string,
					'post_type'           => $post_types,
					'post_status'         => 'publish',
					'posts_per_page'      => 10,
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
					'has_password'        => false, // Core hides these only from visitors who are not logged in.
				)
			);

			$posts = array_merge(
				$query->posts,
				array_map( 'get_post', self::search_post_ids_by_meta( $query_string, $post_types ) ),
				array_map( 'get_post', self::search_post_ids_by_shortcode_output( $query_string, $post_types ) )
			);

			foreach ( $posts as $post ) {
				if ( ! $post instanceof WP_Post || ! AISCB_Content::is_source_post_available( (int) $post->ID ) ) {
					continue;
				}

				$post_id = (int) $post->ID;

				if ( isset( $seen_ids[ $post_id ] ) ) {
					continue;
				}

				$seen_ids[ $post_id ] = true;
				$results[]            = self::build_search_result_item( $post, $queries );

				if ( count( $results ) >= 10 ) {
					break;
				}
			}
		}

		wp_reset_postdata();

		return $results;
	}

	/**
	 * Builds the SQL condition for the configured custom field keys.
	 *
	 * @param string $column SQL column that holds the key.
	 * @return array
	 */
	private static function get_search_meta_key_conditions( string $column ): array {
		global $wpdb;

		$settings  = AISCB_Settings::get_settings();
		$sql_parts = array();
		$params    = array();

		foreach ( (array) ( $settings['search_meta_keys'] ?? array() ) as $key ) {
			$key = (string) $key;

			if ( '*' === substr( $key, -1 ) ) {
				$sql_parts[] = "{$column} LIKE %s";
				$params[]    = $wpdb->esc_like( substr( $key, 0, -1 ) ) . '%';
			} else {
				$sql_parts[] = "{$column} = %s";
				$params[]    = $key;
			}
		}

		return array(
			'sql'    => empty( $sql_parts ) ? '' : '(' . implode( ' OR ', $sql_parts ) . ')',
			'params' => $params,
		);
	}

	/**
	 * Finds published, non-password-protected posts whose configured custom
	 * fields contain the query. Values are matched as stored, which covers
	 * plain text as well as serialized arrays and JSON saved with unescaped
	 * Unicode.
	 *
	 * @param string $query_string Search query.
	 * @param array  $post_types   Post type names.
	 * @param int    $limit        Upper limit.
	 * @return array
	 */
	private static function search_post_ids_by_meta( string $query_string, array $post_types, int $limit = 10 ): array {
		global $wpdb;

		$key_conditions = self::get_search_meta_key_conditions( 'pm.meta_key' );

		if ( '' === $key_conditions['sql'] || '' === trim( $query_string ) || empty( $post_types ) ) {
			return array();
		}

		$type_placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$params            = array_merge( $post_types, $key_conditions['params'], array( '%' . $wpdb->esc_like( $query_string ) . '%', $limit ) );
		// Only placeholder scaffolding is concatenated; every value is passed through prepare().
		$sql = "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE p.post_type IN ({$type_placeholders}) AND p.post_status = 'publish' AND p.post_password = '' AND {$key_conditions['sql']} AND pm.meta_value LIKE %s ORDER BY p.post_date_gmt DESC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * WordPress search only sees the raw "[shortcode]" tag or block comment,
	 * so text that a shortcode or a plugin's dynamic block outputs cannot be
	 * found by it. Posts containing a registered shortcode or a dynamic block
	 * from a plugin are expanded and matched here instead.
	 *
	 * To keep searches fast, the expanded text is cached in post meta and only
	 * re-rendered when the post changes or the cache is older than
	 * SHORTCODE_TEXT_TTL, at most SHORTCODE_RENDERS_PER_REQUEST posts are
	 * rendered per request, and only the newest SHORTCODE_SEARCH_CANDIDATE_LIMIT
	 * posts with shortcodes are considered.
	 *
	 * @param string $query_string Search query.
	 * @param array  $post_types   Post type names.
	 * @return array
	 */
	private static function search_post_ids_by_shortcode_output( string $query_string, array $post_types ): array {
		$terms = array_filter( (array) preg_split( '/\s+/u', trim( $query_string ) ) );

		if ( empty( $terms ) ) {
			return array();
		}

		$matched = array();

		foreach ( AISCB_Content::get_shortcode_search_texts( $post_types ) as $post_id => $text ) {
			foreach ( $terms as $term ) {
				if ( false === ( function_exists( 'mb_stripos' ) ? mb_stripos( $text, $term, 0, 'UTF-8' ) : stripos( $text, $term ) ) ) {
					continue 2;
				}
			}

			$matched[] = (int) $post_id;

			if ( count( $matched ) >= 10 ) {
				break;
			}
		}

		return $matched;
	}

	/**
	 * Searches for partial matches when the normal search finds nothing.
	 *
	 * @param array $queries    Search queries.
	 * @param array $post_types Post type names.
	 * @return array
	 */
	private static function search_site_content_by_like_matching( array $queries, array $post_types ): array {
		global $wpdb;

		if ( empty( $queries ) || empty( $post_types ) ) {
			return array();
		}

		$type_placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$score_parts       = array();
		$where_parts       = array();
		// Values must follow the placeholder order in the SQL below: the score
		// expressions in SELECT come first, then the post types, then WHERE.
		$score_params = array();
		$where_params = array();

		foreach ( $queries as $query_string ) {
			$like = '%' . $wpdb->esc_like( $query_string ) . '%';

			$score_parts[] = '(CASE WHEN post_title LIKE %s THEN 12 ELSE 0 END + CASE WHEN post_excerpt LIKE %s THEN 6 ELSE 0 END + CASE WHEN post_content LIKE %s THEN 3 ELSE 0 END)';
			array_push( $score_params, $like, $like, $like );

			$where_parts[] = '(post_title LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s)';
			array_push( $where_params, $like, $like, $like );
		}

		$meta_conditions = self::get_search_meta_key_conditions( 'meta_key' );

		if ( '' !== $meta_conditions['sql'] ) {
			$meta_like_parts = array();

			foreach ( $queries as $query_string ) {
				$meta_like_parts[]           = 'meta_value LIKE %s';
				$meta_conditions['params'][] = '%' . $wpdb->esc_like( $query_string ) . '%';
			}

			$where_parts[] = "ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE {$meta_conditions['sql']} AND (" . implode( ' OR ', $meta_like_parts ) . '))';
			$where_params  = array_merge( $where_params, $meta_conditions['params'] );
		}

		$params = array_merge( $score_params, $post_types, $where_params );

		// Only placeholder scaffolding (%s tokens and the static structure below) is concatenated here;
		// every actual value goes through $wpdb->prepare() via $params before the query runs.
		$sql          = 'SELECT ID, (' . implode( ' + ', $score_parts ) . ") AS relevance_score FROM {$wpdb->posts} WHERE post_type IN ({$type_placeholders}) AND post_status = 'publish' AND post_password = '' AND (" . implode( ' OR ', $where_parts ) . ') ORDER BY relevance_score DESC, post_modified_gmt DESC LIMIT 10'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$prepared_sql = $wpdb->prepare( $sql, $params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$post_rows    = $wpdb->get_results( $prepared_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above; WP_Query cannot rank by relevance across these fields.

		if ( empty( $post_rows ) ) {
			return array();
		}

		$results = array();

		foreach ( $post_rows as $post_row ) {
			$post = get_post( (int) $post_row->ID );

			if ( ! $post instanceof WP_Post || ! AISCB_Content::is_source_post_available( (int) $post->ID ) ) {
				continue;
			}

			$results[] = self::build_search_result_item( $post, $queries );
		}

		return $results;
	}

	/**
	 * Builds a search result from a post, using only text visitors can read.
	 *
	 * @param WP_Post $post    The post.
	 * @param array   $queries Search queries.
	 * @return array
	 */
	private static function build_search_result_item( WP_Post $post, array $queries = array() ): array {
		$rendered_content = AISCB_Content::render_post_content_text( $post );
		$content          = trim( $rendered_content . "\n" . AISCB_Content::get_post_meta_search_text( (int) $post->ID ) );
		$excerpt          = AISCB_Content::get_visitor_excerpt( $post );
		$content_snippet  = self::build_matching_content_snippet( $content, $queries, 320 );

		if ( '' === trim( $excerpt ) ) {
			$excerpt = wp_trim_words( $content, 36 );
		}

		return array(
			'id'              => (int) $post->ID,
			'title'           => get_the_title( $post ),
			'url'             => get_permalink( $post ),
			'date'            => get_the_date( 'Y-m-d', $post ),
			'excerpt'         => $excerpt,
			'content_snippet' => $content_snippet,
		);
	}

	/**
	 * Returns the part of the content around the longest matching query.
	 *
	 * @param string $content Text to process.
	 * @param array  $queries Search queries.
	 * @param int    $limit   Upper limit.
	 * @return string
	 */
	private static function build_matching_content_snippet( string $content, array $queries, int $limit = 320 ): string {
		$content = trim( preg_replace( '/\s+/u', ' ', $content ) );

		if ( '' === $content ) {
			return '';
		}

		$best_position = null;
		$best_length   = null;

		foreach ( $queries as $query ) {
			if ( ! is_string( $query ) ) {
				continue;
			}

			$query = trim( $query );

			if ( '' === $query ) {
				continue;
			}

			$position = function_exists( 'mb_stripos' ) ? mb_stripos( $content, $query, 0, 'UTF-8' ) : stripos( $content, $query );

			if ( false === $position ) {
				continue;
			}

			$query_length = AISCB_Text::unicode_length( $query );

			if ( null === $best_position || $query_length > (int) $best_length ) {
				$best_position = (int) $position;
				$best_length   = $query_length;
			}
		}

		if ( null === $best_position ) {
			return AISCB_Text::trim_text_for_prompt( $content, $limit );
		}

		$window_start = max( 0, $best_position - 70 );
		$snippet      = function_exists( 'mb_substr' ) ? mb_substr( $content, $window_start, $limit, 'UTF-8' ) : substr( $content, $window_start, $limit );
		$snippet      = trim( (string) $snippet );

		if ( $window_start > 0 ) {
			$snippet = '...' . ltrim( $snippet );
		}

		$content_length = AISCB_Text::unicode_length( $content );
		$snippet_length = AISCB_Text::unicode_length( $snippet );

		if ( ( $window_start + $snippet_length ) < $content_length ) {
			$snippet = rtrim( $snippet, '. ' ) . '...';
		}

		return $snippet;
	}
}

<?php
/**
 * Suggests other search terms when a search finds little.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suggests other search terms when a search finds little.
 */
final class AISCB_Search_Suggestions {
	/**
	 * Clears the cached suggestions after content changes.
	 */
	public static function clear_search_suggestion_pool(): void {
		delete_transient( AISite_Search_Chatbot::SEARCH_SUGGESTION_POOL_TRANSIENT );
	}

	/**
	 * Builds the list of keywords that are known to return results in the
	 * site search, so the AI can suggest re-search terms that actually work
	 * instead of inventing plausible-sounding ones. Candidates come from
	 * public taxonomy term names and from keywords in recent post titles, and
	 * each one is verified with a real search before it is kept.
	 *
	 * @return array
	 */
	private static function get_search_suggestion_pool(): array {
		$cached = get_transient( AISite_Search_Chatbot::SEARCH_SUGGESTION_POOL_TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$post_types    = AISCB_Search::get_searchable_post_types();
		$weights       = array();
		$type_counts   = array();
		$add_candidate = static function ( string $term, int $weight, string $type_label = '' ) use ( &$weights, &$type_counts ): void {
			$term = AISCB_Search_Query::canonicalize_search_query( $term );

			if ( ! AISCB_Search_Query::is_reasonable_search_query( $term ) || AISCB_Search_Query::is_noise_search_query( $term ) || self::is_unhelpful_suggestion_term( $term ) ) {
				return;
			}

			$weights[ $term ] = ( $weights[ $term ] ?? 0 ) + $weight;

			if ( '' !== $type_label ) {
				$type_counts[ $term ][ $type_label ] = ( $type_counts[ $term ][ $type_label ] ?? 0 ) + 1;
			}
		};

		$query = new WP_Query(
			array(
				'post_type'           => $post_types,
				'post_status'         => 'publish',
				'posts_per_page'      => 100,
				'fields'              => 'ids',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
				'has_password'        => false,
			)
		);

		foreach ( array_filter( $query->posts, array( 'AISCB_Content', 'is_source_post_available' ) ) as $post_id ) {
			$title = wp_strip_all_tags( get_the_title( (int) $post_id ) );
			// Series titles such as "Shadow Detective - Casebook" share their
			// leading part, which makes a good search term on its own.
			$parts    = preg_split( '/\s*[―—–|｜:：]\s*|\s+-\s+/u', $title );
			$segments = is_array( $parts ) && count( $parts ) > 1 ? $parts : array();

			foreach ( is_array( $parts ) ? $parts : array( $title ) as $part ) {
				$segments = array_merge( $segments, AISCB_Search_Query::extract_japanese_search_segments( (string) $part ) );
			}

			if ( empty( $segments ) ) {
				$segments = array( $title );
			}

			$type_label = self::get_suggestion_post_type_label( (string) get_post_type( (int) $post_id ) );

			foreach ( array_unique( $segments ) as $segment ) {
				$add_candidate( (string) $segment, 1, $type_label );
			}
		}

		$taxonomies = array_diff( get_taxonomies( array( 'public' => true ), 'names' ), array( 'post_format' ) );

		if ( ! empty( $taxonomies ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => array_values( $taxonomies ),
					'hide_empty' => true,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 51,
				)
			);

			if ( is_array( $terms ) ) {
				$default_category = (int) get_option( 'default_category' );

				foreach ( $terms as $term ) {
					// "Uncategorized" says nothing about the content.
					if ( $term instanceof WP_Term && (int) $term->term_id !== $default_category ) {
						$add_candidate( $term->name, 1 + (int) $term->count );
					}
				}
			}
		}

		// Splitting titles on particles leaves cut-off fragments such as
		// "Reasoning II: Life" next to "Reasoning II: Life or Death"; keep the
		// longer phrase when it is found at least as often.
		foreach ( array_keys( $weights ) as $term ) {
			foreach ( $weights as $other => $other_weight ) {
				if ( $other !== $term && 0 === strpos( (string) $other, (string) $term ) && $other_weight >= $weights[ $term ] ) {
					unset( $weights[ $term ] );
					break;
				}
			}
		}

		arsort( $weights );
		$pool = array();

		foreach ( array_slice( $weights, 0, 40, true ) as $term => $weight ) {
			$check = new WP_Query(
				array(
					's'                   => (string) $term,
					'post_type'           => $post_types,
					'post_status'         => 'publish',
					'posts_per_page'      => 1,
					'fields'              => 'ids',
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
					'has_password'        => false,
				)
			);

			if ( ! empty( $check->posts ) ) {
				$type_label = '';

				if ( ! empty( $type_counts[ $term ] ) ) {
					arsort( $type_counts[ $term ] );
					$type_label = (string) array_key_first( $type_counts[ $term ] );
				}

				$pool[] = array(
					'term'   => (string) $term,
					'weight' => (int) $weight,
					'type'   => $type_label,
				);
			}
		}

		set_transient( AISite_Search_Chatbot::SEARCH_SUGGESTION_POOL_TRANSIENT, $pool, HOUR_IN_SECONDS );

		return $pool;
	}

	/**
	 * Custom content type labels ("Novel games", "Products") tell the AI what a
	 * suggested term is about; the built-in post and page types add nothing.
	 *
	 * @param string $post_type Post type name.
	 * @return string
	 */
	private static function get_suggestion_post_type_label( string $post_type ): string {
		if ( in_array( $post_type, array( '', 'post', 'page' ), true ) ) {
			return '';
		}

		$object = get_post_type_object( $post_type );

		return $object ? wp_strip_all_tags( (string) $object->labels->name ) : '';
	}

	/**
	 * Whether a term is only a date, a number, or part of a verb.
	 *
	 * @param string $term Term to check.
	 * @return bool
	 */
	private static function is_unhelpful_suggestion_term( string $term ): bool {
		// Dates and sequence numbers ("2026年9月", "11月1日", "第2回") and verb
		// fragments left over from title segmentation ("変更し") are poor search terms.
		return (bool) preg_match( '/^第?[0-9０-９]+[年月日回号話章部巻]*(?:[0-9０-９]+[年月日回号話章部巻]*)*$|(?:し|します|しました|する|ます|ました|です|でした)$/u', $term );
	}

	/**
	 * Returns verified site search terms ordered by how closely they relate to
	 * the visitor message, skipping terms that were already searched. Each
	 * item has the term and the content type label of the pages it finds.
	 *
	 * @param string $message          Visitor message.
	 * @param array  $searched_queries Queries that were already searched.
	 * @param int    $limit            Upper limit.
	 * @return array
	 */
	public static function get_search_suggestions( string $message, array $searched_queries = array(), int $limit = 15 ): array {
		$searched = array_map( array( 'AISCB_Text', 'normalize_message_for_cache' ), $searched_queries );
		$ranked   = array();

		foreach ( self::get_search_suggestion_pool() as $index => $item ) {
			$term = (string) $item['term'];

			if ( in_array( AISCB_Text::normalize_message_for_cache( $term ), $searched, true ) ) {
				continue;
			}

			$type_label = isset( $item['type'] ) ? (string) $item['type'] : '';
			$ranked[]   = array(
				'term'      => $term,
				'type'      => $type_label,
				'relevance' => max(
					AISCB_Knowledge_Matcher::calculate_question_similarity_score( $message, $term ),
					'' !== $type_label ? AISCB_Knowledge_Matcher::calculate_question_similarity_score( $message, $type_label ) : 0.0
				),
				'weight'    => (int) $item['weight'],
				'index'     => $index,
			);
		}

		usort(
			$ranked,
			static function ( array $left, array $right ): int {
				return array( $right['relevance'], $right['weight'], $left['index'] ) <=> array( $left['relevance'], $left['weight'], $right['index'] );
			}
		);

		return array_map(
			static function ( array $item ): array {
				return array(
					'term' => $item['term'],
					'type' => $item['type'],
				);
			},
			array_slice( $ranked, 0, $limit )
		);
	}

	/**
	 * Lists the suggestions for a prompt.
	 *
	 * @param array $suggestions Search suggestions.
	 * @return array
	 */
	public static function build_search_suggestion_prompt_lines( array $suggestions ): array {
		if ( empty( $suggestions ) ) {
			return array();
		}

		$items = array_map(
			static function ( array $suggestion ): string {
				return '' !== $suggestion['type'] ? sprintf( '%s (%s)', $suggestion['term'], $suggestion['type'] ) : $suggestion['term'];
			},
			$suggestions
		);

		return array(
			'Search terms confirmed to return pages in this site search (most related first; text in parentheses is the content type of the matching pages, not part of the term):',
			implode( ', ', $items ),
			'',
		);
	}

	/**
	 * Tells the AI how to use the suggestions.
	 *
	 * @return string
	 */
	public static function get_search_suggestion_instruction(): string {
		return 'Suggest search terms only when the results above do not fully answer the visitor. When you suggest searching again, trying another keyword, or narrowing down, name only search terms from the confirmed list above, written exactly as listed, and pick the ones that best fit the visitor need. Never suggest any other search term, title, genre, or example word, because it may return nothing on this site. If no confirmed term fits the visitor need, say the site does not seem to cover it and mention a few confirmed terms as topics the site does cover. Do not ask the visitor for more details to narrow down when no search result is relevant. Present them simply as keywords to search; do not mention the confirmed list, the content type labels, or how the terms were checked. If no confirmed list is given, do not suggest specific search terms.';
	}
}

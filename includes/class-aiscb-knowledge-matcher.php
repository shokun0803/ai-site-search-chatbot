<?php
/**
 * Finds an approved knowledge base entry that answers a question.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds an approved knowledge base entry that answers a question.
 */
final class AISCB_Knowledge_Matcher {
	/**
	 * Splits a text into words.
	 *
	 * @param string $value Value to process.
	 * @return array
	 */
	private static function extract_text_tokens( string $value ): array {
		$normalized = AISCB_Text::normalize_message_for_cache( $value );
		preg_match_all( '/[\p{L}\p{N}_-]+/u', $normalized, $matches );

		if ( empty( $matches[0] ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'trim', $matches[0] ) ) ) );
	}

	/**
	 * Splits a text into overlapping character sequences, for languages without
	 * spaces.
	 *
	 * @param string $value Value to process.
	 * @param int    $size  Characters per sequence.
	 * @return array
	 */
	private static function extract_character_ngrams( string $value, int $size = 2 ): array {
		$value = preg_replace( '/\s+/u', '', AISCB_Text::normalize_message_for_cache( $value ) );

		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}

		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );

		if ( $length <= $size ) {
			return array( $value );
		}

		$ngrams = array();

		for ( $index = 0; $index <= ( $length - $size ); ++$index ) {
			$ngrams[] = function_exists( 'mb_substr' ) ? mb_substr( $value, $index, $size, 'UTF-8' ) : substr( $value, $index, $size );
		}

		return array_values( array_unique( array_filter( $ngrams ) ) );
	}

	/**
	 * Returns how much two lists overlap, from 0 to 1.
	 *
	 * @param array $left  First set.
	 * @param array $right Second set.
	 * @return float
	 */
	private static function calculate_set_similarity( array $left, array $right ): float {
		if ( empty( $left ) || empty( $right ) ) {
			return 0.0;
		}

		$intersection = count( array_intersect( $left, $right ) );
		$union        = count( array_unique( array_merge( $left, $right ) ) );

		if ( 0 === $union ) {
			return 0.0;
		}

		return $intersection / $union;
	}

	/**
	 * Returns how similar two questions are, from 0 to 1.
	 *
	 * @param string $message            Visitor message.
	 * @param string $candidate_question Question of the entry.
	 * @return float
	 */
	public static function calculate_question_similarity_score( string $message, string $candidate_question ): float {
		$normalized_message   = AISCB_Text::normalize_message_for_cache( $message );
		$normalized_candidate = AISCB_Text::normalize_message_for_cache( $candidate_question );

		if ( '' === $normalized_message || '' === $normalized_candidate ) {
			return 0.0;
		}

		if ( $normalized_message === $normalized_candidate ) {
			return 1.0;
		}

		$contains_bonus   = ( false !== strpos( $normalized_message, $normalized_candidate ) || false !== strpos( $normalized_candidate, $normalized_message ) ) ? 0.2 : 0.0;
		$token_similarity = self::calculate_set_similarity( self::extract_text_tokens( $normalized_message ), self::extract_text_tokens( $normalized_candidate ) );
		$ngram_similarity = self::calculate_set_similarity( self::extract_character_ngrams( $normalized_message ), self::extract_character_ngrams( $normalized_candidate ) );

		return min( 1.0, ( $token_similarity * 0.4 ) + ( $ngram_similarity * 0.6 ) + $contains_bonus );
	}

	/**
	 * Returns how much the sources of an entry overlap the search results, from 0
	 * to 1.
	 *
	 * @param array $candidate_source_ids Source post IDs of the entry.
	 * @param array $current_result_ids   Post IDs of the search results.
	 * @return float
	 */
	private static function calculate_source_overlap_score( array $candidate_source_ids, array $current_result_ids ): float {
		if ( empty( $candidate_source_ids ) || empty( $current_result_ids ) ) {
			return 0.0;
		}

		return self::calculate_set_similarity( array_map( 'strval', $candidate_source_ids ), array_map( 'strval', $current_result_ids ) );
	}

	/**
	 * Finds the approved entries closest to the question, however many entries
	 * the site has. Every entry is first ranked from its question and source IDs
	 * alone. The costlier source post checks then run from the best match down,
	 * and stop once no remaining entry could still reach the top.
	 *
	 * @param string $message Visitor message.
	 * @param array  $results Search results.
	 * @param int    $limit   Upper limit.
	 * @return array
	 */
	private static function get_approved_knowledge_base_candidates( string $message, array $results, int $limit = 5 ): array {
		$current_result_ids = AISCB_Search::get_result_ids( $results );
		$matches            = self::rank_approved_knowledge_base_entries( $message, $current_result_ids );
		$candidates         = array();

		foreach ( array_chunk( $matches, 50 ) as $chunk ) {
			if ( self::has_enough_knowledge_candidates( $candidates, $limit, $chunk[0]['max_score'] ) ) {
				break;
			}

			_prime_post_caches( array_values( array_unique( array_merge( ...array_column( $chunk, 'source_post_ids' ) ) ) ), false, false );

			foreach ( $chunk as $match ) {
				if ( self::has_enough_knowledge_candidates( $candidates, $limit, $match['max_score'] ) ) {
					break 2;
				}

				// Entries whose source posts are no longer public must not be reused:
				// drop the unavailable sources, and skip the entry once none remain.
				// Entries written without any source posts are left as they are.
				if ( ! empty( $match['source_post_ids'] ) ) {
					$match['source_post_ids'] = AISCB_Knowledge_Sources::get_available_source_post_ids( $match['source_post_ids'] );

					if ( empty( $match['source_post_ids'] ) ) {
						continue;
					}
				}

				$text_score   = $match['text_score'];
				$source_score = self::calculate_source_overlap_score( $match['source_post_ids'], $current_result_ids );

				if ( $text_score < 0.18 && $source_score <= 0.0 ) {
					continue;
				}

				// A source replaced by a newer post in the current results means the
				// saved answer may be outdated, so let a fresh answer be generated.
				foreach ( $match['source_post_ids'] as $source_id ) {
					if ( AISCB_Search::is_post_superseded_by_results( (int) $source_id, $results ) ) {
						continue 2;
					}
				}

				$match['source_score'] = $source_score;
				$match['score']        = self::combine_knowledge_match_scores( $text_score, $source_score );
				$candidates[]          = $match;
			}
		}

		$selected = array();

		foreach ( array_slice( self::sort_knowledge_matches( $candidates, 'score' ), 0, $limit ) as $candidate ) {
			$entry = AISCB_Knowledge_Base::get_knowledge_base_entry( $candidate['id'] );

			if ( empty( $entry ) ) {
				continue;
			}

			$entry['source_post_ids'] = $candidate['source_post_ids'];
			$selected[]               = array(
				'entry'        => $entry,
				'score'        => $candidate['score'],
				'text_score'   => $candidate['text_score'],
				'source_score' => $candidate['source_score'],
			);
		}

		return $selected;
	}

	/**
	 * Scores every approved entry without loading any posts. max_score is the
	 * highest score an entry can still have once its unavailable sources are
	 * dropped, so sorting by it never hides a better match.
	 *
	 * @param string $message            Visitor message.
	 * @param array  $current_result_ids Post IDs of the search results.
	 * @return array
	 */
	private static function rank_approved_knowledge_base_entries( string $message, array $current_result_ids ): array {
		global $wpdb;

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$batch_size = 500;
		$last_id    = 0;
		$matches    = array();

		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's own table; approvals and edits must apply at once.
				$wpdb->prepare(
					'SELECT id, question_generalized, source_post_ids, use_count, updated_at
					FROM %i
					WHERE status = %s AND pii_flag = 0 AND id > %d
					ORDER BY id ASC
					LIMIT %d',
					$table_name,
					'approved',
					$last_id,
					$batch_size
				),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();

			foreach ( $rows as $row ) {
				$last_id    = (int) $row['id'];
				$source_ids = json_decode( (string) $row['source_post_ids'], true );
				$source_ids = is_array( $source_ids ) ? array_values( array_map( 'absint', $source_ids ) ) : array();
				$text_score = self::calculate_question_similarity_score( $message, (string) $row['question_generalized'] );
				$shared_ids = array_intersect( $source_ids, $current_result_ids );

				if ( $text_score < 0.18 && empty( $shared_ids ) ) {
					continue;
				}

				$matches[] = array(
					'id'              => $last_id,
					'source_post_ids' => $source_ids,
					'use_count'       => (int) $row['use_count'],
					'updated_at'      => (string) $row['updated_at'],
					'text_score'      => $text_score,
					'max_score'       => self::combine_knowledge_match_scores( $text_score, self::calculate_source_overlap_score( $shared_ids, $current_result_ids ) ),
				);
			}

			$has_more = count( $rows ) === $batch_size;
		} while ( $has_more );

		return self::sort_knowledge_matches( $matches, 'max_score' );
	}

	/**
	 * Combines the question and source scores.
	 *
	 * @param float $text_score   Question similarity.
	 * @param float $source_score Source overlap.
	 * @return float
	 */
	private static function combine_knowledge_match_scores( float $text_score, float $source_score ): float {
		return max( $text_score, ( $text_score * 0.75 ) + ( $source_score * 0.25 ) );
	}

	/**
	 * Whether $limit confirmed candidates already score above $max_score, the
	 * best any remaining entry can reach. Ties are still checked.
	 *
	 * @param array $candidates Candidate entries.
	 * @param int   $limit      Upper limit.
	 * @param float $max_score  Highest score the remaining entries can reach.
	 * @return bool
	 */
	private static function has_enough_knowledge_candidates( array $candidates, int $limit, float $max_score ): bool {
		$better = 0;

		foreach ( $candidates as $candidate ) {
			if ( $candidate['score'] > $max_score && ++$better >= $limit ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sorts matches by a score, best first.
	 *
	 * @param array  $matches   Matches to sort.
	 * @param string $score_key Key that holds the score.
	 * @return array
	 */
	private static function sort_knowledge_matches( array $matches, string $score_key ): array {
		usort(
			$matches,
			static function ( array $left, array $right ) use ( $score_key ): int {
				return array( $right[ $score_key ], $right['use_count'], $right['updated_at'], $right['id'] )
					<=> array( $left[ $score_key ], $left['use_count'], $left['updated_at'], $left['id'] );
			}
		);

		return $matches;
	}

	/**
	 * Returns the system prompt for choosing a matching entry.
	 *
	 * @return string
	 */
	private static function build_knowledge_base_match_system_prompt(): string {
		return __( 'You decide whether a saved generalized knowledge entry matches a visitor question for a WordPress site assistant. Use only the provided visitor question, current search results, and saved knowledge candidates. Return JSON only in the form {"match":true|false,"entry_id":123,"reason":"short reason"}. Set match to false and entry_id to 0 when no saved entry is reliable enough. Never invent IDs.', 'ai-site-search-chatbot' );
	}

	/**
	 * Builds the prompt for choosing a matching entry.
	 *
	 * @param string $message    Visitor message.
	 * @param array  $results    Search results.
	 * @param array  $candidates Candidate entries.
	 * @return string
	 */
	private static function build_knowledge_base_match_prompt( string $message, array $results, array $candidates ): string {
		$lines = array(
			'Visitor question:',
			$message,
			'',
			'Current site search results:',
		);

		foreach ( array_slice( $results, 0, 5 ) as $result ) {
			$lines[] = sprintf( '- [%d] %s', isset( $result['id'] ) ? absint( $result['id'] ) : 0, $result['title'] );
			$lines[] = sprintf( '  Excerpt: %s', $result['excerpt'] );
		}

		$lines[] = '';
		$lines[] = 'Saved knowledge candidates:';

		foreach ( $candidates as $candidate ) {
			$entry   = $candidate['entry'];
			$lines[] = sprintf( '- ID %d', absint( $entry['id'] ) );
			$lines[] = sprintf( '  Question: %s', $entry['question_generalized'] );
			$lines[] = sprintf( '  Answer: %s', $entry['answer_generalized'] );
			$lines[] = sprintf( '  Source IDs: %s', implode( ',', $entry['source_post_ids'] ) );
		}

		$lines[] = '';
		$lines[] = 'Choose a saved entry only if it directly answers the visitor question and still fits the current search results. Return JSON only.';

		return implode( "\n", $lines );
	}

	/**
	 * Reads the chosen entry from the AI response.
	 *
	 * @param string $content Text to process.
	 * @return array
	 */
	private static function parse_knowledge_base_match_response( string $content ): array {
		$result = array(
			'match'    => false,
			'entry_id' => 0,
			'reason'   => '',
		);

		$trimmed = trim( $content );

		if ( preg_match( '/\{[\s\S]*\}/', $trimmed, $matches ) ) {
			$decoded = json_decode( $matches[0], true );

			if ( is_array( $decoded ) ) {
				$result['match']    = ! empty( $decoded['match'] );
				$result['entry_id'] = isset( $decoded['entry_id'] ) ? absint( $decoded['entry_id'] ) : 0;
				$result['reason']   = isset( $decoded['reason'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $decoded['reason'], 300 ) : '';
			}
		}

		return $result;
	}

	/**
	 * Asks the AI which candidate answers the question.
	 *
	 * @param array                           $settings          Plugin settings.
	 * @param string                          $message           Visitor message.
	 * @param array                           $results           Search results.
	 * @param array                           $candidates        Candidate entries.
	 * @param AISCB_AI_Usage_Accumulator|null $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	private static function choose_knowledge_base_entry_with_ai( array $settings, string $message, array $results, array $candidates, ?AISCB_AI_Usage_Accumulator $usage_accumulator = null ): array {
		if ( empty( $candidates ) ) {
			return array();
		}

		$response = AISCB_AI_Client::request_ai_answer(
			$settings,
			$message,
			$results,
			array(
				'purpose'       => 'knowledge_selection',
				'system_prompt' => self::build_knowledge_base_match_system_prompt(),
				'user_prompt'   => self::build_knowledge_base_match_prompt( $message, $results, $candidates ),
			),
			$usage_accumulator
		);

		if ( is_wp_error( $response ) || empty( $response['success'] ) || empty( $response['content'] ) ) {
			return array();
		}

		$decision = self::parse_knowledge_base_match_response( (string) $response['content'] );

		if ( empty( $decision['match'] ) || empty( $decision['entry_id'] ) ) {
			return array();
		}

		foreach ( $candidates as $candidate ) {
			if ( absint( $candidate['entry']['id'] ) === absint( $decision['entry_id'] ) ) {
				$candidate['selection_reason'] = $decision['reason'];
				return $candidate;
			}
		}

		return array();
	}

	/**
	 * Returns an approved entry that answers the question, or an empty array.
	 *
	 * @param array                           $settings          Plugin settings.
	 * @param string                          $message           Visitor message.
	 * @param array                           $results           Search results.
	 * @param AISCB_AI_Usage_Accumulator|null $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	public static function maybe_get_reusable_knowledge_base_entry( array $settings, string $message, array $results, ?AISCB_AI_Usage_Accumulator $usage_accumulator = null ): array {
		if ( empty( $settings['knowledge_base_enabled'] ) ) {
			return array();
		}

		$candidates = self::get_approved_knowledge_base_candidates( $message, $results, 5 );

		if ( empty( $candidates ) ) {
			return array();
		}

		$mode          = isset( $settings['knowledge_base_match_mode'] ) ? (string) $settings['knowledge_base_match_mode'] : AISite_Search_Chatbot::KNOWLEDGE_BASE_MATCH_MODE_HYBRID;
		$top_candidate = $candidates[0];
		$next_score    = isset( $candidates[1]['score'] ) ? (float) $candidates[1]['score'] : 0.0;
		$score_margin  = (float) $top_candidate['score'] - $next_score;

		if ( AISite_Search_Chatbot::KNOWLEDGE_BASE_MATCH_MODE_HYBRID === $mode && $top_candidate['score'] >= 0.88 && $score_margin >= 0.1 ) {
			return array(
				'entry'             => $top_candidate['entry'],
				'used_ai_selection' => false,
				'match_score'       => $top_candidate['score'],
			);
		}

		if ( AISCB_Rate_Limiter::is_ai_usage_limited() ) {
			return array();
		}

		$selected = self::choose_knowledge_base_entry_with_ai( $settings, $message, $results, $candidates, $usage_accumulator );

		if ( empty( $selected['entry'] ) ) {
			return array();
		}

		return array(
			'entry'             => $selected['entry'],
			'used_ai_selection' => true,
			'match_score'       => isset( $selected['score'] ) ? (float) $selected['score'] : 0.0,
		);
	}
}

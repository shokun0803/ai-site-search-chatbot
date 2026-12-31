<?php
/**
 * Creates knowledge base drafts from chat answers.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates knowledge base drafts from chat answers.
 */
final class AISCB_Knowledge_Drafts {
	/**
	 * Returns the system prompt for turning an answer into reusable knowledge.
	 *
	 * @return string
	 */
	public static function build_knowledge_candidate_generation_system_prompt(): string {
		return __( 'You turn a visitor question and its answer into a reusable generalized knowledge entry for a WordPress site assistant. Remove personal information, company-specific private details, order numbers, contact details, account details, and one-off case facts. Keep only a general question and a general answer that would be safe to reuse for another visitor. Public facts that are explicitly stated on the current site pages may be saved even when they include named places, page titles, product names, character names, or pet names, as long as they are public site content and not private personal data. Do not reject an entry only because the original visitor phrasing was specific; rewrite it into a reusable fact-based question and answer when the fact is clearly stated in the provided public search results. Return JSON only in the form {"should_save":true|false,"question_generalized":"...","answer_generalized":"...","confidence_note":"...","pii_flag":true|false,"time_sensitive":true|false}. Set should_save to false only when the exchange is truly private, one-off, unsafe, or not reusable. Set time_sensitive to true when the answer describes temporary or time-limited information that will become outdated (announcements, events, campaigns, temporary schedule or price changes, deadlines); lasting facts that merely include a date, such as "supported since 2020", are not time-sensitive. Do not set should_save to false just because the answer is time-sensitive.', 'ai-site-search-chatbot' );
	}

	/**
	 * Builds the prompt for turning an answer into reusable knowledge.
	 *
	 * @param string $message Visitor message.
	 * @param string $answer  Answer text.
	 * @param array  $results Search results.
	 * @return string
	 */
	public static function build_knowledge_candidate_generation_prompt( string $message, string $answer, array $results ): string {
		$lines = array(
			'Original visitor question:',
			$message,
			'',
			'Assistant answer:',
			$answer,
			'',
			'Current search results:',
		);

		foreach ( array_slice( $results, 0, 5 ) as $result ) {
			$lines[] = ! empty( $result['date'] ) ? sprintf( '- %s (%s)', $result['title'], $result['date'] ) : sprintf( '- %s', $result['title'] );
			$lines[] = sprintf( '  Excerpt: %s', $result['excerpt'] );

			if ( ! empty( $result['content_snippet'] ) ) {
				$lines[] = sprintf( '  Content: %s', $result['content_snippet'] );
			}
		}

		$lines[] = '';
		$lines[] = 'If the answer is a public fact explicitly supported by the provided search results, prefer rewriting it into a reusable generalized question and answer instead of rejecting it as too specific. Return JSON only.';

		return implode( "\n", $lines );
	}

	/**
	 * Reads the generated knowledge from the AI response.
	 *
	 * @param string $content Text to process.
	 * @return array
	 */
	public static function parse_knowledge_candidate_generation_response( string $content ): array {
		$result = array(
			'should_save'          => false,
			'question_generalized' => '',
			'answer_generalized'   => '',
			'confidence_note'      => '',
			'pii_flag'             => false,
			'time_sensitive'       => false,
		);

		$trimmed = trim( $content );

		if ( preg_match( '/\{[\s\S]*\}/', $trimmed, $matches ) ) {
			$decoded = json_decode( $matches[0], true );

			if ( is_array( $decoded ) ) {
				$result['should_save']          = ! empty( $decoded['should_save'] );
				$result['question_generalized'] = isset( $decoded['question_generalized'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $decoded['question_generalized'], 2000 ) : '';
				$result['answer_generalized']   = isset( $decoded['answer_generalized'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $decoded['answer_generalized'], 8000 ) : '';
				$result['confidence_note']      = isset( $decoded['confidence_note'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $decoded['confidence_note'], 1000 ) : '';
				$result['pii_flag']             = ! empty( $decoded['pii_flag'] );
				$result['time_sensitive']       = ! empty( $decoded['time_sensitive'] );
			}
		}

		return $result;
	}

	/**
	 * Whether a text may hold personal data or links, such as email addresses or
	 * phone numbers.
	 *
	 * @param string $value Value to process.
	 * @return bool
	 */
	public static function contains_sensitive_pattern( string $value ): bool {
		if ( '' === trim( $value ) ) {
			return false;
		}

		$patterns = array(
			'/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
			'/\b\d{2,4}[-\s]?\d{2,4}[-\s]?\d{3,4}\b/',
			'/https?:\/\//i',
			'/\b[A-Z]{2,}\d{4,}\b/',
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Saves a reusable version of an AI answer as a draft.
	 *
	 * @param array                           $settings          Plugin settings.
	 * @param string                          $message           Visitor message.
	 * @param string                          $answer            Answer text.
	 * @param array                           $results           Search results.
	 * @param AISCB_AI_Usage_Accumulator|null $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	public static function maybe_store_generated_knowledge_candidate( array $settings, string $message, string $answer, array $results, ?AISCB_AI_Usage_Accumulator $usage_accumulator = null ): array {
		$status = array(
			'attempted' => false,
			'status'    => '',
			'note'      => '',
			'pii_flag'  => false,
		);

		if ( empty( $settings['knowledge_base_auto_draft'] ) || '' === trim( $answer ) ) {
			$status['status'] = 'disabled';
			$status['note']   = __( 'Knowledge candidate draft saving is disabled.', 'ai-site-search-chatbot' );
			return $status;
		}

		$status['attempted'] = true;

		$response = AISCB_AI_Client::request_ai_answer(
			$settings,
			$message,
			$results,
			array(
				'purpose'       => 'knowledge_candidate_generation',
				'system_prompt' => self::build_knowledge_candidate_generation_system_prompt(),
				'user_prompt'   => self::build_knowledge_candidate_generation_prompt( $message, $answer, $results ),
			),
			$usage_accumulator
		);

		if ( is_wp_error( $response ) || empty( $response['success'] ) || empty( $response['content'] ) ) {
			$status['status'] = 'provider-error';
			$status['note']   = __( 'The knowledge candidate could not be evaluated because the AI follow-up request failed.', 'ai-site-search-chatbot' );
			return $status;
		}

		$candidate          = self::parse_knowledge_candidate_generation_response( (string) $response['content'] );
		$status['note']     = $candidate['confidence_note'];
		$status['pii_flag'] = ! empty( $candidate['pii_flag'] );

		if ( empty( $candidate['should_save'] ) || '' === $candidate['question_generalized'] || '' === $candidate['answer_generalized'] ) {
			$status['status'] = 'rejected';

			if ( '' === $status['note'] ) {
				$status['note'] = __( 'The generated answer was not considered reusable enough to save as draft knowledge.', 'ai-site-search-chatbot' );
			}

			return $status;
		}

		if ( self::contains_sensitive_pattern( $candidate['question_generalized'] ) || self::contains_sensitive_pattern( $candidate['answer_generalized'] ) ) {
			$candidate['pii_flag'] = true;
			$status['pii_flag']    = true;
		}

		$needs_date_review = AISCB_Search::needs_date_review( $candidate );

		$payload = array(
			'status'               => 'draft',
			'question_generalized' => $candidate['question_generalized'],
			'answer_generalized'   => $candidate['answer_generalized'],
			'source_post_ids'      => AISCB_Search::get_result_ids( $results ),
			'matching_method_hint' => $needs_date_review ? AISite_Search_Chatbot::KNOWLEDGE_DATE_REVIEW_HINT : 'ai_generated',
			'confidence_note'      => $needs_date_review ? AISCB_Search::prepend_date_review_note( $candidate['confidence_note'] ) : $candidate['confidence_note'],
			'pii_flag'             => ! empty( $candidate['pii_flag'] ) ? 1 : 0,
		);

		$question_fingerprint = hash( 'sha256', AISCB_Text::normalize_message_for_cache( $candidate['question_generalized'] ) );
		$existing             = AISCB_Knowledge_Base::get_knowledge_base_entry_by_question_fingerprint( $question_fingerprint );

		if ( ! empty( $existing ) ) {
			if ( 'approved' === $existing['status'] ) {
				$status['status'] = 'kept-approved';

				if ( '' === $status['note'] ) {
					$status['note'] = __( 'A matching approved knowledge entry already exists, so it was left unchanged.', 'ai-site-search-chatbot' );
				}

				return $status;
			}

			AISCB_Knowledge_Base::update_knowledge_base_entry( (int) $existing['id'], $payload );
			$status['status'] = 'updated';

			if ( '' === $status['note'] ) {
				$status['note'] = __( 'The matching draft knowledge entry was updated.', 'ai-site-search-chatbot' );
			}

			return $status;
		}

		AISCB_Knowledge_Base::insert_knowledge_base_entry( $payload );
		$status['status'] = 'saved';

		if ( '' === $status['note'] ) {
			$status['note'] = __( 'A new draft knowledge entry was created.', 'ai-site-search-chatbot' );
		}

		return $status;
	}

	/**
	 * Seeds an empty-answer knowledge draft from a visitor question that the AI
	 * still could not answer after a manual retry, so the question is not lost
	 * even when no AI-generated answer is available to base a draft on. An
	 * admin can then write the answer by hand from the "Saved Knowledge Base"
	 * screen instead of the question simply staying stuck in the chat log.
	 *
	 * @param array  $settings Plugin settings.
	 * @param string $message  Visitor message.
	 * @param array  $results  Search results.
	 * @return array
	 */
	public static function maybe_store_manual_knowledge_stub( array $settings, string $message, array $results ): array {
		$status = array(
			'attempted' => false,
			'status'    => '',
			'note'      => '',
			'pii_flag'  => false,
		);

		if ( empty( $settings['knowledge_base_enabled'] ) || '' === trim( $message ) ) {
			$status['status'] = 'disabled';
			$status['note']   = __( 'The saved knowledge base is disabled, so no draft stub was created.', 'ai-site-search-chatbot' );
			return $status;
		}

		$status['attempted'] = true;

		$question             = AISCB_Chat_Log::trim_chat_log_text( $message, 2000 );
		$question_fingerprint = hash( 'sha256', AISCB_Text::normalize_message_for_cache( $question ) );
		$existing             = AISCB_Knowledge_Base::get_knowledge_base_entry_by_question_fingerprint( $question_fingerprint );

		if ( ! empty( $existing ) ) {
			$status['status'] = 'kept-existing';
			$status['note']   = __( 'A saved knowledge entry for this question already exists, so no new draft stub was created.', 'ai-site-search-chatbot' );
			return $status;
		}

		$pii_flag = self::contains_sensitive_pattern( $question );

		$payload = array(
			'status'               => 'draft',
			'question_generalized' => $question,
			'answer_generalized'   => '',
			'source_post_ids'      => AISCB_Search::get_result_ids( $results ),
			'matching_method_hint' => 'manual_needed',
			'confidence_note'      => __( 'Created from a visitor question the AI could not answer. Review and write an answer before approving.', 'ai-site-search-chatbot' ),
			'pii_flag'             => $pii_flag ? 1 : 0,
		);

		$entry = AISCB_Knowledge_Base::insert_knowledge_base_entry( $payload );

		if ( empty( $entry ) ) {
			$status['status'] = 'provider-error';
			$status['note']   = __( 'The knowledge draft stub could not be saved.', 'ai-site-search-chatbot' );
			return $status;
		}

		$status['status']   = 'draft-stub-created';
		$status['note']     = __( 'A draft knowledge entry was created from this unanswered question so it can be answered manually.', 'ai-site-search-chatbot' );
		$status['pii_flag'] = $pii_flag;

		return $status;
	}
}

<?php
/**
 * Stores the recent chat log.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the recent chat log.
 */
final class AISCB_Chat_Log {
	/**
	 * Whether a logged question can be sent to the AI again.
	 *
	 * @param string $status Status to process.
	 * @return bool
	 */
	public static function is_chat_log_status_retryable( string $status ): bool {
		return in_array( $status, AISite_Search_Chatbot::CHAT_LOG_RETRYABLE_STATUSES, true );
	}

	/**
	 * Returns the stored chat log.
	 *
	 * @return array
	 */
	public static function get_chat_logs(): array {
		$logs = get_option( AISite_Search_Chatbot::CHAT_LOG_OPTION, array() );

		if ( ! is_array( $logs ) ) {
			return array();
		}

		$logs           = array_values( $logs );
		$needs_backfill = false;

		foreach ( $logs as $index => $log ) {
			if ( is_array( $log ) && empty( $log['log_id'] ) ) {
				$logs[ $index ]['log_id'] = wp_generate_uuid4();
				$needs_backfill           = true;
			}

			// Entries logged before 1.3.3 hold the full address.
			if ( is_array( $log ) && isset( $log['ip'] ) && self::mask_ip_address( (string) $log['ip'] ) !== $log['ip'] ) {
				$logs[ $index ]['ip'] = self::mask_ip_address( (string) $log['ip'] );
				$needs_backfill       = true;
			}
		}

		if ( $needs_backfill ) {
			update_option( AISite_Search_Chatbot::CHAT_LOG_OPTION, $logs, false );
		}

		return $logs;
	}

	/**
	 * Deletes the chat log.
	 */
	public static function delete_chat_logs(): void {
		delete_option( AISite_Search_Chatbot::CHAT_LOG_OPTION );
	}

	/**
	 * Hides the last part of an IP address.
	 *
	 * @param string $ip_address IP address.
	 * @return string
	 */
	public static function mask_ip_address( string $ip_address ): string {
		if ( '' === $ip_address ) {
			return '-';
		}

		if ( false !== strpos( $ip_address, ':' ) ) {
			$parts = explode( ':', $ip_address );

			if ( count( $parts ) > 2 ) {
				return implode( ':', array_slice( $parts, 0, 2 ) ) . ':*';
			}
		}

		if ( false !== strpos( $ip_address, '.' ) ) {
			$parts = explode( '.', $ip_address );

			if ( 4 === count( $parts ) ) {
				$parts[3] = '*';
				return implode( '.', $parts );
			}
		}

		return $ip_address;
	}

	/**
	 * Adds an entry to the chat log and drops the oldest ones over the limit.
	 *
	 * @param array $entry Chat log entry.
	 */
	public static function append_chat_log( array $entry ): void {
		$question = isset( $entry['question'] ) ? self::trim_chat_log_text( (string) $entry['question'], 700 ) : '';

		if ( '' === $question ) {
			return;
		}

		$logs = self::get_chat_logs();
		array_unshift(
			$logs,
			array(
				'log_id'                       => wp_generate_uuid4(),
				'time'                         => time(),
				'question'                     => $question,
				'original_question'            => isset( $entry['original_question'] ) ? self::trim_chat_log_text( (string) $entry['original_question'], 700 ) : '',
				'answer'                       => isset( $entry['answer'] ) ? self::trim_chat_log_text( (string) $entry['answer'], 4000 ) : '',
				'status'                       => isset( $entry['status'] ) ? sanitize_key( (string) $entry['status'] ) : 'unknown',
				'used_ai'                      => ! empty( $entry['used_ai'] ),
				'source_count'                 => isset( $entry['source_count'] ) ? absint( $entry['source_count'] ) : 0,
				'search_queries'               => isset( $entry['search_queries'] ) ? self::sanitize_chat_log_search_queries( (array) $entry['search_queries'] ) : array(),
				'knowledge_candidate_status'   => isset( $entry['knowledge_candidate_status'] ) ? sanitize_key( (string) $entry['knowledge_candidate_status'] ) : '',
				'knowledge_candidate_note'     => isset( $entry['knowledge_candidate_note'] ) ? self::trim_chat_log_text( (string) $entry['knowledge_candidate_note'], 1000 ) : '',
				'knowledge_candidate_pii_flag' => ! empty( $entry['knowledge_candidate_pii_flag'] ),
				'ai_usage_summary'             => isset( $entry['ai_usage_summary'] ) ? self::sanitize_ai_usage_summary_for_log( (array) $entry['ai_usage_summary'] ) : array(),
				'ip'                           => self::mask_ip_address( AISCB_Rate_Limiter::get_client_ip_address() ),
			)
		);

		if ( count( $logs ) > AISite_Search_Chatbot::CHAT_LOG_LIMIT ) {
			$logs = array_slice( $logs, 0, AISite_Search_Chatbot::CHAT_LOG_LIMIT );
		}

		update_option( AISite_Search_Chatbot::CHAT_LOG_OPTION, $logs, false );
		AISCB_Usage_Metrics::record_daily_usage_from_log_entry( $entry );
	}

	/**
	 * Strips tags from a text and limits its length in characters.
	 *
	 * @param string $text  Text to process.
	 * @param int    $limit Upper limit.
	 * @return string
	 */
	public static function trim_chat_log_text( string $text, int $limit ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );

		if ( '' === $text ) {
			return '';
		}

		if ( AISCB_Text::unicode_length( $text ) > $limit ) {
			$text = mb_substr( $text, 0, $limit, 'UTF-8' ) . '...';
		}

		return $text;
	}

	/**
	 * Cleans the search queries stored with a log entry.
	 *
	 * @param array $queries Search queries.
	 * @return array
	 */
	public static function sanitize_chat_log_search_queries( array $queries ): array {
		$sanitized = array();

		foreach ( $queries as $query ) {
			if ( ! is_scalar( $query ) ) {
				continue;
			}

			$trimmed = self::trim_chat_log_text( (string) $query, 80 );

			if ( '' === $trimmed || in_array( $trimmed, $sanitized, true ) ) {
				continue;
			}

			$sanitized[] = $trimmed;

			if ( count( $sanitized ) >= 12 ) {
				break;
			}
		}

		return $sanitized;
	}

	/**
	 * Cleans the AI usage totals stored with a log entry.
	 *
	 * @param array $summary AI usage totals.
	 * @return array
	 */
	public static function sanitize_ai_usage_summary_for_log( array $summary ): array {
		$sanitized = array(
			'total_requests'                => isset( $summary['total_requests'] ) ? absint( $summary['total_requests'] ) : 0,
			'completed_requests'            => isset( $summary['completed_requests'] ) ? absint( $summary['completed_requests'] ) : 0,
			'failed_requests'               => isset( $summary['failed_requests'] ) ? absint( $summary['failed_requests'] ) : 0,
			'total_input_tokens'            => isset( $summary['total_input_tokens'] ) ? absint( $summary['total_input_tokens'] ) : 0,
			'total_output_tokens'           => isset( $summary['total_output_tokens'] ) ? absint( $summary['total_output_tokens'] ) : 0,
			'total_thinking_tokens'         => isset( $summary['total_thinking_tokens'] ) ? absint( $summary['total_thinking_tokens'] ) : 0,
			'total_cache_creation_tokens'   => isset( $summary['total_cache_creation_tokens'] ) ? absint( $summary['total_cache_creation_tokens'] ) : 0,
			'total_cache_read_tokens'       => isset( $summary['total_cache_read_tokens'] ) ? absint( $summary['total_cache_read_tokens'] ) : 0,
			'total_request_characters_in'   => isset( $summary['total_request_characters_in'] ) ? absint( $summary['total_request_characters_in'] ) : 0,
			'total_response_characters_out' => isset( $summary['total_response_characters_out'] ) ? absint( $summary['total_response_characters_out'] ) : 0,
			'usage_sources'                 => array(),
			'providers'                     => array(),
			'purposes'                      => array(),
		);

		foreach ( array( 'actual', 'estimated', 'unavailable' ) as $source ) {
			if ( isset( $summary['usage_sources'][ $source ] ) ) {
				$sanitized['usage_sources'][ $source ] = absint( $summary['usage_sources'][ $source ] );
			}
		}

		foreach ( array( 'providers', 'purposes' ) as $group_key ) {
			if ( empty( $summary[ $group_key ] ) || ! is_array( $summary[ $group_key ] ) ) {
				continue;
			}

			foreach ( $summary[ $group_key ] as $key => $bucket ) {
				if ( ! is_array( $bucket ) ) {
					continue;
				}

				$sanitized[ $group_key ][ sanitize_key( (string) $key ) ] = array(
					'requests'                => isset( $bucket['requests'] ) ? absint( $bucket['requests'] ) : 0,
					'completed_requests'      => isset( $bucket['completed_requests'] ) ? absint( $bucket['completed_requests'] ) : 0,
					'failed_requests'         => isset( $bucket['failed_requests'] ) ? absint( $bucket['failed_requests'] ) : 0,
					'input_tokens'            => isset( $bucket['input_tokens'] ) ? absint( $bucket['input_tokens'] ) : 0,
					'output_tokens'           => isset( $bucket['output_tokens'] ) ? absint( $bucket['output_tokens'] ) : 0,
					'thinking_tokens'         => isset( $bucket['thinking_tokens'] ) ? absint( $bucket['thinking_tokens'] ) : 0,
					'cache_creation_tokens'   => isset( $bucket['cache_creation_tokens'] ) ? absint( $bucket['cache_creation_tokens'] ) : 0,
					'cache_read_tokens'       => isset( $bucket['cache_read_tokens'] ) ? absint( $bucket['cache_read_tokens'] ) : 0,
					'request_characters_in'   => isset( $bucket['request_characters_in'] ) ? absint( $bucket['request_characters_in'] ) : 0,
					'response_characters_out' => isset( $bucket['response_characters_out'] ) ? absint( $bucket['response_characters_out'] ) : 0,
					'usage_sources'           => array(),
				);

				foreach ( array( 'actual', 'estimated', 'unavailable' ) as $source ) {
					if ( isset( $bucket['usage_sources'][ $source ] ) ) {
						$sanitized[ $group_key ][ sanitize_key( (string) $key ) ]['usage_sources'][ $source ] = absint( $bucket['usage_sources'][ $source ] );
					}
				}
			}
		}

		return $sanitized;
	}
}

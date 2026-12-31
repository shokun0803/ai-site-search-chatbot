<?php
/**
 * REST API routes and their request handlers.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API routes and their request handlers.
 */
final class AISCB_REST_API {
	/**
	 * Registers the REST API routes.
	 */
	public static function register_rest_routes(): void {
		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/chat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_chat_request' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'message' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $value ) {
							if ( ! is_string( $value ) ) {
								return false;
							}

							$trimmed = trim( $value );

							if ( '' === $trimmed ) {
								return false;
							}

							return AISCB_Text::unicode_length( $trimmed ) <= AISite_Search_Chatbot::MESSAGE_LENGTH_LIMIT;
						},
					),
					'history' => array(
						'required'          => false,
						'type'              => 'array',
						'default'           => array(),
						'maxItems'          => 50,
						'items'             => array(
							'type'       => 'object',
							'properties' => array(
								'role' => array(
									'type' => 'string',
									'enum' => array( 'user', 'assistant' ),
								),
								'text' => array(
									'type' => 'string',
								),
							),
						),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( __CLASS__, 'sanitize_conversation_history_arg' ),
					),
				),
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/validate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_validate_request' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/test-chat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_test_chat_request' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/knowledge-base',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'handle_knowledge_base_list_request' ),
					'permission_callback' => array( 'AISite_Search_Chatbot', 'is_knowledge_editor_or_admin' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle_knowledge_base_create_request' ),
					'permission_callback' => array( 'AISite_Search_Chatbot', 'is_knowledge_editor_or_admin' ),
				),
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/knowledge-base/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'handle_knowledge_base_get_request' ),
					'permission_callback' => array( 'AISite_Search_Chatbot', 'is_knowledge_editor_or_admin' ),
				),
				array(
					'methods'             => 'POST,PUT,PATCH',
					'callback'            => array( __CLASS__, 'handle_knowledge_base_update_request' ),
					'permission_callback' => array( 'AISite_Search_Chatbot', 'is_knowledge_editor_or_admin' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'handle_knowledge_base_delete_request' ),
					'permission_callback' => function () {
						return current_user_can( 'manage_options' );
					},
				),
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/knowledge-base/source-posts',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_knowledge_base_source_posts_request' ),
				'permission_callback' => array( 'AISite_Search_Chatbot', 'is_knowledge_editor_or_admin' ),
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/chat-logs/(?P<log_id>[A-Za-z0-9-]+)/retry',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_chat_log_retry_request' ),
				'permission_callback' => array( 'AISite_Search_Chatbot', 'is_knowledge_editor_or_admin' ),
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/knowledge-base/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_knowledge_base_export_request' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			AISite_Search_Chatbot::REST_NAMESPACE,
			'/knowledge-base/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_knowledge_base_import_request' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	/**
	 * Returns one page of entries.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_list_request( WP_REST_Request $request ) {
		return rest_ensure_response(
			AISCB_Knowledge_Base::list_knowledge_base_entries(
				array(
					'page'     => $request->get_param( 'page' ),
					'per_page' => $request->get_param( 'per_page' ),
					'status'   => $request->get_param( 'status' ),
					'search'   => $request->get_param( 'search' ),
				)
			)
		);
	}

	/**
	 * Returns details of the requested source posts.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_source_posts_request( WP_REST_Request $request ) {
		$ids   = array_slice( AISCB_Knowledge_Base::normalize_source_post_ids( (string) $request->get_param( 'ids' ) ), 0, 50 );
		$items = array();

		foreach ( $ids as $id ) {
			$items[] = AISCB_Knowledge_Sources::describe_knowledge_source_post( $id );
		}

		return rest_ensure_response( array( 'items' => $items ) );
	}

	/**
	 * Returns one entry.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_get_request( WP_REST_Request $request ) {
		$entry = AISCB_Knowledge_Base::get_knowledge_base_entry( absint( $request['id'] ) );

		if ( empty( $entry ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'The knowledge entry could not be found.', 'ai-site-search-chatbot' ),
				),
				404
			);
		}

		return rest_ensure_response( $entry );
	}

	/**
	 * Creates an entry.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_create_request( WP_REST_Request $request ) {
		$entry = AISCB_Knowledge_Base::insert_knowledge_base_entry( (array) $request->get_json_params() );

		if ( empty( $entry ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'The knowledge entry could not be created.', 'ai-site-search-chatbot' ),
				),
				500
			);
		}

		return new WP_REST_Response( $entry, 201 );
	}

	/**
	 * Updates an entry.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_update_request( WP_REST_Request $request ) {
		$entry = AISCB_Knowledge_Base::update_knowledge_base_entry( absint( $request['id'] ), (array) $request->get_json_params() );

		if ( empty( $entry ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'The knowledge entry could not be updated.', 'ai-site-search-chatbot' ),
				),
				500
			);
		}

		return rest_ensure_response( $entry );
	}

	/**
	 * Deletes an entry.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_delete_request( WP_REST_Request $request ) {
		$deleted = AISCB_Knowledge_Base::delete_knowledge_base_entry( absint( $request['id'] ) );

		if ( ! $deleted ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'The knowledge entry could not be deleted.', 'ai-site-search-chatbot' ),
				),
				500
			);
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Returns all entries as CSV.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_export_request( WP_REST_Request $request ) {
		unset( $request );

		return rest_ensure_response(
			array(
				'filename' => 'aiscb-knowledge-base-' . gmdate( 'Ymd-His' ) . '.csv',
				'content'  => AISCB_Knowledge_CSV::export_knowledge_base_as_csv(),
			)
		);
	}

	/**
	 * Imports entries from CSV.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_knowledge_base_import_request( WP_REST_Request $request ) {
		$content = (string) $request->get_param( 'content' );

		if ( '' === trim( $content ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Paste the CSV content before importing.', 'ai-site-search-chatbot' ),
				),
				400
			);
		}

		return rest_ensure_response( AISCB_Knowledge_CSV::import_knowledge_base_from_csv( $content ) );
	}

	/**
	 * Tests the provider settings being edited.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_validate_request( WP_REST_Request $request ) {
		$system_prompt = sanitize_textarea_field( (string) $request->get_param( 'system_prompt' ) );
		$settings      = wp_parse_args(
			array(
				'ai_provider'   => AISCB_Settings::get_valid_provider( sanitize_text_field( (string) $request->get_param( 'ai_provider' ) ) ),
				'model'         => sanitize_text_field( (string) $request->get_param( 'model' ) ),
				'system_prompt' => '' !== $system_prompt ? $system_prompt : AISCB_Settings::get_default_system_prompt(),
				'max_sources'   => 1,
			),
			AISCB_Settings::default_settings()
		);

		if ( '' === trim( (string) $settings['model'] ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Enter a model ID before running validation.', 'ai-site-search-chatbot' ),
				),
				400
			);
		}

		$result = AISCB_AI_Client::validate_provider_settings( $settings );

		$status = ! empty( $result['success'] ) ? 200 : 400;

		return new WP_REST_Response( $result, $status );
	}

	/**
	 * Answers a test question with the settings being edited.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_test_chat_request( WP_REST_Request $request ) {
		$system_prompt = sanitize_textarea_field( (string) $request->get_param( 'system_prompt' ) );
		$settings      = wp_parse_args(
			array(
				'ai_provider'   => AISCB_Settings::get_valid_provider( sanitize_text_field( (string) $request->get_param( 'ai_provider' ) ) ),
				'model'         => sanitize_text_field( (string) $request->get_param( 'model' ) ),
				'system_prompt' => '' !== $system_prompt ? $system_prompt : AISCB_Settings::get_default_system_prompt(),
				'max_sources'   => max( 1, min( 10, absint( $request->get_param( 'max_sources' ) ) ) ),
			),
			AISCB_Settings::default_settings()
		);
		$message       = self::sanitize_message( (string) $request->get_param( 'message' ) );

		if ( '' === trim( (string) $settings['model'] ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Enter a model ID before running the admin chat test.', 'ai-site-search-chatbot' ),
				),
				400
			);
		}

		if ( '' === $message ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Enter a test question before running the admin chat test.', 'ai-site-search-chatbot' ),
				),
				400
			);
		}

		$route = AISCB_Search_Query::analyze_message_route( $message, $settings );

		if ( 'reject' === $route['intent'] ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => $route['message'],
				),
				400
			);
		}

		$results = AISCB_Search::search_site_content( $message, $settings, $route );
		$answer  = AISCB_Answer::generate_answer( $message, $results, $route );

		if ( ! empty( $answer['used_ai'] ) || 0 === strpos( $answer['log_status'], 'fallback-' ) ) {
			return new WP_REST_Response(
				array(
					'success'  => true,
					'answer'   => $answer['answer'],
					'used_ai'  => ! empty( $answer['used_ai'] ),
					'sources'  => $answer['sources'],
					'searches' => $results,
				),
				200
			);
		}

		return new WP_REST_Response(
			array(
				'success'  => false,
				'message'  => __( 'The admin chat test failed.', 'ai-site-search-chatbot' ),
				'searches' => $results,
			),
			400
		);
	}

	/**
	 * Answers a visitor message from the public chat.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_chat_request( WP_REST_Request $request ) {
		// Turning the chatbot off must also stop direct calls that would use AI.
		if ( empty( AISCB_Settings::get_settings()['widget_enabled'] ) ) {
			return new WP_REST_Response(
				array(
					'answer' => __( 'The chatbot is currently turned off.', 'ai-site-search-chatbot' ),
				),
				403
			);
		}

		$message = self::sanitize_message( (string) $request->get_param( 'message' ) );

		if ( AISCB_Rate_Limiter::is_rate_limited() ) {
			$answer = __( 'Too many requests. Please wait a moment and try again.', 'ai-site-search-chatbot' );
			AISCB_Chat_Log::append_chat_log(
				array(
					'question'     => $message,
					'answer'       => $answer,
					'status'       => 'request-blocked',
					'used_ai'      => false,
					'source_count' => 0,
				)
			);

			return new WP_REST_Response(
				array(
					'answer' => $answer,
				),
				429
			);
		}

		if ( '' === $message ) {
			$answer = __( 'Please enter a question.', 'ai-site-search-chatbot' );
			return new WP_REST_Response(
				array(
					'answer' => $answer,
				),
				400
			);
		}

		$settings          = AISCB_Settings::get_settings();
		$history           = self::sanitize_conversation_history( $request->get_param( 'history' ) );
		$usage_accumulator = new AISCB_AI_Usage_Accumulator();
		$route             = AISCB_Search_Query::analyze_message_route( $message, $settings, $usage_accumulator, $history );

		if ( 'reject' === $route['intent'] ) {
			AISCB_Chat_Log::append_chat_log(
				array(
					'question'         => $message,
					'answer'           => $route['message'],
					'status'           => 'rejected-pre-ai',
					'used_ai'          => false,
					'source_count'     => 0,
					'ai_usage_summary' => $usage_accumulator->export_summary(),
				)
			);

			return new WP_REST_Response(
				array(
					'query'    => $message,
					'answer'   => $route['message'],
					'used_ai'  => false,
					'sources'  => array(),
					'searches' => array(),
				),
				400
			);
		}

		// A follow-up such as "the Tokyo one" is rewritten into a standalone
		// question so search, caching, knowledge reuse, and logs all see the
		// full intent rather than the bare fragment.
		$question         = AISCB_Search_Query::resolve_standalone_question( $message, $route );
		$search_queries   = AISCB_Search_Query::resolve_search_queries( $question, $settings, $route );
		$route['queries'] = $search_queries;
		$results          = AISCB_Search::search_site_content( $question, $settings, $route, $usage_accumulator );
		$answer           = AISCB_Answer::generate_answer( $question, $results, $route, $usage_accumulator, $history );
		AISCB_Chat_Log::append_chat_log(
			array(
				'question'                     => $question,
				'original_question'            => $question !== $message ? $message : '',
				'answer'                       => $answer['answer'],
				'status'                       => $answer['log_status'],
				'used_ai'                      => ! empty( $answer['used_ai'] ),
				'source_count'                 => count( $answer['sources'] ),
				'search_queries'               => $search_queries,
				'knowledge_candidate_status'   => isset( $answer['knowledge_candidate']['status'] ) ? (string) $answer['knowledge_candidate']['status'] : '',
				'knowledge_candidate_note'     => isset( $answer['knowledge_candidate']['note'] ) ? (string) $answer['knowledge_candidate']['note'] : '',
				'knowledge_candidate_pii_flag' => ! empty( $answer['knowledge_candidate']['pii_flag'] ),
				'ai_usage_summary'             => $usage_accumulator->export_summary(),
			)
		);

		return rest_ensure_response(
			array(
				'query'    => $message,
				'answer'   => $answer['answer'],
				'used_ai'  => $answer['used_ai'],
				'sources'  => $answer['sources'],
				'searches' => $results,
			)
		);
	}

	/**
	 * Re-runs a stored chat log question through the normal answer pipeline so
	 * an admin can retry a visitor question that previously fell back to a
	 * non-AI answer (missing config, provider error, no search results, or a
	 * hit AI usage limit). Site content or provider availability may have
	 * changed since the question was first logged, so a retry can succeed even
	 * when the original attempt could not.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_chat_log_retry_request( WP_REST_Request $request ) {
		$log_id = sanitize_text_field( (string) $request['log_id'] );
		$logs   = AISCB_Chat_Log::get_chat_logs();
		$index  = null;

		foreach ( $logs as $i => $log ) {
			if ( is_array( $log ) && isset( $log['log_id'] ) && hash_equals( (string) $log['log_id'], $log_id ) ) {
				$index = $i;
				break;
			}
		}

		if ( null === $index ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'The chat log entry could not be found.', 'ai-site-search-chatbot' ),
				),
				404
			);
		}

		$log_entry = $logs[ $index ];
		$question  = isset( $log_entry['question'] ) ? (string) $log_entry['question'] : '';

		if ( '' === trim( $question ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'This log entry has no visitor question to retry.', 'ai-site-search-chatbot' ),
				),
				400
			);
		}

		$logs[ $index ] = self::retry_chat_log_entry( $log_entry );
		update_option( AISite_Search_Chatbot::CHAT_LOG_OPTION, $logs, false );

		return rest_ensure_response( $logs[ $index ] );
	}

	/**
	 * Answers a logged question again and returns the updated log entry.
	 *
	 * @param array $log_entry Chat log entry.
	 * @return array
	 */
	private static function retry_chat_log_entry( array $log_entry ): array {
		$message           = isset( $log_entry['question'] ) ? (string) $log_entry['question'] : '';
		$settings          = AISCB_Settings::get_settings();
		$usage_accumulator = new AISCB_AI_Usage_Accumulator();
		$route             = AISCB_Search_Query::analyze_message_route( $message, $settings, $usage_accumulator );
		$knowledge_stub    = array();

		if ( 'reject' === $route['intent'] ) {
			$results = array();
			$answer  = array(
				'answer'     => $route['message'],
				'used_ai'    => false,
				'sources'    => array(),
				'log_status' => 'rejected-pre-ai',
			);
		} else {
			$route['queries'] = AISCB_Search_Query::resolve_search_queries( $message, $settings, $route );
			$results          = AISCB_Search::search_site_content( $message, $settings, $route, $usage_accumulator );
			$answer           = AISCB_Answer::generate_answer( $message, $results, $route, $usage_accumulator );
		}

		$log_status = isset( $answer['log_status'] ) ? sanitize_key( (string) $answer['log_status'] ) : (string) ( $log_entry['status'] ?? 'unknown' );

		if ( empty( $answer['used_ai'] ) && AISCB_Chat_Log::is_chat_log_status_retryable( $log_status ) ) {
			$knowledge_stub = AISCB_Knowledge_Drafts::maybe_store_manual_knowledge_stub( $settings, $message, $results );
		}

		$log_entry['answer']                       = AISCB_Chat_Log::trim_chat_log_text( (string) ( $answer['answer'] ?? '' ), 4000 );
		$log_entry['status']                       = $log_status;
		$log_entry['used_ai']                      = ! empty( $answer['used_ai'] );
		$log_entry['source_count']                 = isset( $answer['sources'] ) ? count( (array) $answer['sources'] ) : 0;
		$log_entry['search_queries']               = AISCB_Chat_Log::sanitize_chat_log_search_queries( (array) ( $route['queries'] ?? array() ) );
		$log_entry['knowledge_candidate_status']   = isset( $answer['knowledge_candidate']['status'] ) ? (string) $answer['knowledge_candidate']['status'] : (string) ( $knowledge_stub['status'] ?? '' );
		$log_entry['knowledge_candidate_note']     = isset( $answer['knowledge_candidate']['note'] ) ? (string) $answer['knowledge_candidate']['note'] : (string) ( $knowledge_stub['note'] ?? '' );
		$log_entry['knowledge_candidate_pii_flag'] = ! empty( $answer['knowledge_candidate']['pii_flag'] ) || ! empty( $knowledge_stub['pii_flag'] );
		$log_entry['ai_usage_summary']             = AISCB_Chat_Log::sanitize_ai_usage_summary_for_log( $usage_accumulator->export_summary() );
		$log_entry['retry_count']                  = isset( $log_entry['retry_count'] ) ? absint( $log_entry['retry_count'] ) + 1 : 1;
		$log_entry['retried_at']                   = time();
		$log_entry['retried_by']                   = get_current_user_id();

		AISCB_Usage_Metrics::record_daily_usage_from_log_entry( array( 'ai_usage_summary' => $log_entry['ai_usage_summary'] ) );

		return $log_entry;
	}

	/**
	 * Strips tags from a visitor message and limits its length.
	 *
	 * @param string $message Visitor message.
	 * @return string
	 */
	public static function sanitize_message( string $message ): string {
		$message = trim( wp_strip_all_tags( $message ) );

		return mb_substr( $message, 0, AISite_Search_Chatbot::MESSAGE_LENGTH_LIMIT, 'UTF-8' );
	}

	/**
	 * Normalizes the recent conversation turns sent by the chat widget. The
	 * history comes from the visitor's browser, so it is treated as untrusted
	 * context: only the latest few user/assistant turns are kept, each one is
	 * stripped to plain text and capped in length.
	 *
	 * @param mixed $history Earlier conversation turns.
	 * @return array
	 */
	public static function sanitize_conversation_history_arg( $history ): array {
		return self::sanitize_conversation_history( $history );
	}

	/**
	 * Reduces the submitted history to the latest valid turns within the
	 * configured limit.
	 *
	 * @param mixed $history Earlier conversation turns.
	 * @return array
	 */
	private static function sanitize_conversation_history( $history ): array {
		if ( ! is_array( $history ) ) {
			return array();
		}

		$sanitized = array();

		// The widget already trims to this limit, but the request comes from the
		// browser, so the cap is enforced again here to bound token use.
		foreach ( array_slice( array_values( $history ), -AISCB_Settings::get_conversation_history_limit() ) as $turn ) {
			if ( ! is_array( $turn ) || ! isset( $turn['role'], $turn['text'] ) || ! is_string( $turn['text'] ) ) {
				continue;
			}

			$role = (string) $turn['role'];

			if ( ! in_array( $role, array( 'user', 'assistant' ), true ) ) {
				continue;
			}

			$text = trim( preg_replace( '/\s+/u', ' ', sanitize_textarea_field( $turn['text'] ) ) );

			if ( '' === $text ) {
				continue;
			}

			if ( AISCB_Text::unicode_length( $text ) > AISite_Search_Chatbot::CONVERSATION_HISTORY_TEXT_LIMIT ) {
				$text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, AISite_Search_Chatbot::CONVERSATION_HISTORY_TEXT_LIMIT, 'UTF-8' ) : substr( $text, 0, AISite_Search_Chatbot::CONVERSATION_HISTORY_TEXT_LIMIT ) ) . '...';
			}

			$sanitized[] = array(
				'role' => $role,
				'text' => $text,
			);
		}

		return $sanitized;
	}
}

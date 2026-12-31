<?php
/**
 * Calls the AI provider through the WordPress AI client.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calls the AI provider through the WordPress AI client.
 */
final class AISCB_AI_Client {
	/**
	 * Requests a visitor answer from the AI provider.
	 *
	 * @param array                           $settings          Plugin settings.
	 * @param string                          $message           Visitor message.
	 * @param array                           $results           Search results.
	 * @param array                           $options           Prompts that replace the default ones.
	 * @param AISCB_AI_Usage_Accumulator|null $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	public static function request_ai_answer( array $settings, string $message, array $results, array $options = array(), ?AISCB_AI_Usage_Accumulator $usage_accumulator = null ): array {
		$purpose = isset( $options['purpose'] ) ? sanitize_key( (string) $options['purpose'] ) : 'answer_generation';

		return self::request_ai_completion( $settings, $message, $results, $purpose, $options, $usage_accumulator );
	}

	/**
	 * Sends a request to the AI provider and records its usage. Every AI call
	 * except the settings check goes through here, so the site-wide daily limit
	 * covers them.
	 *
	 * @param array                           $settings          Plugin settings.
	 * @param string                          $message           Visitor message.
	 * @param array                           $results           Search results.
	 * @param string                          $purpose           Purpose of the request, used in the usage totals.
	 * @param array                           $options           Prompts that replace the default ones.
	 * @param AISCB_AI_Usage_Accumulator|null $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	public static function request_ai_completion( array $settings, string $message, array $results, string $purpose, array $options = array(), ?AISCB_AI_Usage_Accumulator $usage_accumulator = null ): array {
		$request_payload                   = self::resolve_ai_request_payload( $settings, $message, $results, $options );
		$options['resolved_system_prompt'] = $request_payload['system_prompt'];
		$options['resolved_user_prompt']   = $request_payload['user_prompt'];

		// Hard site-wide backstop against runaway API spend (distributed or
		// spoofed abuse) before any paid provider call is made.
		if ( AISCB_Rate_Limiter::is_ai_usage_globally_limited() ) {
			return array(
				'success' => false,
				'content' => '',
				'error'   => __( 'The daily AI usage limit for this site has been reached.', 'ai-site-search-chatbot' ),
			);
		}

		$response = self::call_ai_client_api( $settings, $message, $results, $options );

		// Count every real outbound provider call toward the site-wide daily cap.
		if ( ! empty( $response['success'] ) ) {
			AISCB_Rate_Limiter::register_global_ai_usage();
		}

		$response['usage_summary'] = self::build_ai_usage_summary( $settings, $purpose, $request_payload, $response );

		if ( $usage_accumulator instanceof AISCB_AI_Usage_Accumulator ) {
			$usage_accumulator->add_call( $response['usage_summary'] );
		}

		return $response;
	}

	/**
	 * Picks the system and user prompts for a request, falling back to the
	 * defaults.
	 *
	 * @param array  $settings Plugin settings.
	 * @param string $message  Visitor message.
	 * @param array  $results  Search results.
	 * @param array  $options  Prompts that replace the default ones.
	 * @return array
	 */
	private static function resolve_ai_request_payload( array $settings, string $message, array $results, array $options = array() ): array {
		return array(
			'system_prompt' => array_key_exists( 'system_prompt', $options ) ? (string) $options['system_prompt'] : (string) $settings['system_prompt'],
			'user_prompt'   => isset( $options['user_prompt'] ) ? (string) $options['user_prompt'] : AISCB_Answer::build_ai_prompt( $message, $results, (int) $settings['max_sources'] ),
		);
	}

	/**
	 * Summarizes the tokens one request used, estimating them when the provider
	 * reports none.
	 *
	 * @param array  $settings        Plugin settings.
	 * @param string $purpose         Purpose of the request, used in the usage totals.
	 * @param array  $request_payload Prompts that were sent.
	 * @param array  $response        Provider response.
	 * @return array
	 */
	private static function build_ai_usage_summary( array $settings, string $purpose, array $request_payload, array $response ): array {
		$request_text     = trim( $request_payload['system_prompt'] . "\n" . $request_payload['user_prompt'] );
		$response_text    = isset( $response['content'] ) ? (string) $response['content'] : '';
		$usage            = isset( $response['usage'] ) && is_array( $response['usage'] ) ? $response['usage'] : array();
		$has_actual_usage = self::response_has_usage_values( $usage );

		$summary = array(
			'provider'                => AISCB_Settings::get_valid_provider( (string) ( $settings['ai_provider'] ?? 'openai' ) ),
			'model'                   => trim( (string) ( $settings['model'] ?? '' ) ),
			'purpose'                 => sanitize_key( $purpose ),
			'success'                 => ! empty( $response['success'] ),
			'usage_source'            => 'unavailable',
			'input_tokens'            => 0,
			'output_tokens'           => 0,
			'thinking_tokens'         => 0,
			'cache_creation_tokens'   => 0,
			'cache_read_tokens'       => 0,
			'request_characters_in'   => AISCB_Text::unicode_length( $request_text ),
			'response_characters_out' => AISCB_Text::unicode_length( $response_text ),
			'estimation_version'      => AISite_Search_Chatbot::TOKEN_ESTIMATION_VERSION,
		);

		if ( $has_actual_usage ) {
			$summary['usage_source']          = 'actual';
			$summary['input_tokens']          = self::usage_value( $usage, array( 'input_tokens', 'inputTokens', 'prompt_tokens', 'promptTokenCount' ) );
			$summary['output_tokens']         = self::usage_value( $usage, array( 'output_tokens', 'outputTokens', 'completion_tokens', 'candidatesTokenCount' ) );
			$summary['thinking_tokens']       = self::usage_value( $usage, array( 'thinking_tokens', 'thoughtsTokenCount' ) );
			$summary['cache_creation_tokens'] = self::usage_value( $usage, array( 'cache_creation_tokens', 'cacheCreationInputTokens' ) );
			$summary['cache_read_tokens']     = self::usage_value( $usage, array( 'cache_read_tokens', 'cacheReadInputTokens', 'cachedContentTokenCount' ) );
		} elseif ( ! empty( $response['success'] ) ) {
			$summary['usage_source']  = 'estimated';
			$summary['input_tokens']  = self::estimate_text_token_count( $request_text );
			$summary['output_tokens'] = self::estimate_text_token_count( $response_text );
		}

		return $summary;
	}

	/**
	 * Whether the provider reported any token counts.
	 *
	 * @param array $usage Token usage.
	 * @return bool
	 */
	private static function response_has_usage_values( array $usage ): bool {
		foreach ( array( 'input_tokens', 'inputTokens', 'prompt_tokens', 'promptTokenCount', 'output_tokens', 'outputTokens', 'completion_tokens', 'candidatesTokenCount', 'cacheCreationInputTokens', 'cacheReadInputTokens', 'cachedContentTokenCount' ) as $key ) {
			if ( array_key_exists( $key, $usage ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the first token count found under any of the given keys.
	 *
	 * @param array $usage Token usage.
	 * @param array $keys  Keys to try, in order.
	 * @return int
	 */
	private static function usage_value( array $usage, array $keys ): int {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $usage ) ) {
				return max( 0, absint( $usage[ $key ] ) );
			}
		}

		return 0;
	}

	/**
	 * Estimates how many tokens a text uses.
	 *
	 * @param string $text Text to process.
	 * @return int
	 */
	private static function estimate_text_token_count( string $text ): int {
		$text = trim( $text );

		if ( '' === $text ) {
			return 0;
		}

		$total_characters = AISCB_Text::unicode_length( $text );
		$ascii_characters = preg_match_all( '/[\x00-\x7F]/', $text, $matches );

		if ( false === $ascii_characters ) {
			$ascii_characters = 0;
		}

		$non_ascii_characters = max( 0, $total_characters - (int) $ascii_characters );

		return (int) ceil( $ascii_characters / 4 ) + (int) ceil( $non_ascii_characters / 1.5 );
	}

	/**
	 * Checks with a short request that the provider and model work.
	 *
	 * @param array $settings Plugin settings.
	 * @return array
	 */
	public static function validate_provider_settings( array $settings ): array {
		$probe_message = 'Reply with OK only.';
		$probe_results = array();

		$result = self::call_ai_client_api(
			$settings,
			$probe_message,
			$probe_results,
			array(
				'system_prompt' => '',
				'user_prompt'   => $probe_message,
			)
		);

		if ( empty( $result['success'] ) ) {
			return array(
				'success' => false,
				'message' => ! empty( $result['message'] ) ? $result['message'] : __( 'Validation failed.', 'ai-site-search-chatbot' ),
			);
		}

		$message = sprintf(
			/* translators: 1: provider name, 2: model id */
			__( 'Validation succeeded for %1$s using model %2$s.', 'ai-site-search-chatbot' ),
			AISCB_Settings::get_provider_label( (string) $settings['ai_provider'] ),
			(string) $settings['model']
		);

		if ( ! empty( $result['model_mismatch'] ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: the model ID actually used by the provider */
				__( 'Note: the connected provider actually used model %s instead of the exact model requested.', 'ai-site-search-chatbot' ),
				(string) $result['model_mismatch']
			);
		}

		return array(
			'success' => true,
			'message' => $message,
		);
	}

	/**
	 * Turns an AI client error into the result format of this class.
	 *
	 * @param WP_Error $error            Error from the AI client.
	 * @param string   $fallback_message Message to use when the error has none.
	 * @return array
	 */
	private static function ai_client_error_to_result( WP_Error $error, string $fallback_message ): array {
		$message = trim( (string) $error->get_error_message() );

		return array(
			'success' => false,
			'message' => '' !== $message
				? sprintf(
					/* translators: 1: fallback message, 2: detailed error message */
					__( '%1$s Details: %2$s', 'ai-site-search-chatbot' ),
					$fallback_message,
					$message
				)
				: $fallback_message,
		);
	}

	/**
	 * Requests a text completion through the WordPress 7.0 Connectors API / AI Client
	 * (wp_ai_client_prompt()), scoped to the connector belonging to the configured
	 * provider so that a missing exact model falls back only within that same
	 * provider's catalog rather than to an unrelated connected provider.
	 *
	 * @param array  $settings Plugin settings.
	 * @param string $message  Visitor message.
	 * @param array  $results  Search results.
	 * @param array  $options  Prompts that replace the default ones.
	 * @return array
	 */
	private static function call_ai_client_api( array $settings, string $message, array $results, array $options = array() ): array {
		$prompt        = isset( $options['resolved_user_prompt'] ) ? (string) $options['resolved_user_prompt'] : ( isset( $options['user_prompt'] ) ? (string) $options['user_prompt'] : AISCB_Answer::build_ai_prompt( $message, $results, (int) $settings['max_sources'] ) );
		$system_prompt = isset( $options['resolved_system_prompt'] ) ? (string) $options['resolved_system_prompt'] : ( array_key_exists( 'system_prompt', $options ) ? (string) $options['system_prompt'] : (string) $settings['system_prompt'] );
		$provider      = AISCB_Settings::get_valid_provider( (string) ( $settings['ai_provider'] ?? 'openai' ) );
		$connector_id  = AISCB_Settings::get_provider_connector_id( $provider );
		$model         = trim( (string) $settings['model'] );

		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return array(
				'success' => false,
				'message' => __( 'The WordPress AI Client is not available. WordPress 7.0 or later with a connected AI provider plugin is required.', 'ai-site-search-chatbot' ),
			);
		}

		$builder = wp_ai_client_prompt( $prompt )->using_system_instruction( $system_prompt );

		if ( '' !== $connector_id ) {
			$builder = $builder->using_provider( $connector_id );
		}

		if ( '' !== $model ) {
			$builder = $builder->using_model_preference( $model );
		}

		$result = $builder->generate_text_result();

		if ( is_wp_error( $result ) ) {
			return self::ai_client_error_to_result(
				$result,
				sprintf(
					/* translators: %s: AI provider label */
					__( '%s request failed.', 'ai-site-search-chatbot' ),
					AISCB_Settings::get_provider_label( $provider )
				)
			);
		}

		$content = '';

		try {
			$content = trim( $result->toText() );
		} catch ( \Exception $e ) {
			$content = '';
		}

		if ( '' === $content ) {
			return array(
				'success' => false,
				'message' => __( 'The AI provider returned an empty response.', 'ai-site-search-chatbot' ),
			);
		}

		$token_usage = $result->getTokenUsage();
		$response    = array(
			'success' => true,
			'content' => $content,
			'usage'   => array(
				'input_tokens'    => max( 0, $token_usage->getPromptTokens() ),
				'output_tokens'   => max( 0, $token_usage->getCompletionTokens() ),
				'thinking_tokens' => max( 0, (int) $token_usage->getThoughtTokens() ),
			),
		);

		$used_model = $result->getModelMetadata()->getId();

		if ( '' !== $model && $used_model !== $model ) {
			$response['model_mismatch'] = $used_model;
		}

		return $response;
	}
}

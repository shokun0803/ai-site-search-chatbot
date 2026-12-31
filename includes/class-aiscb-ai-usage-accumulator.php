<?php
/**
 * Collects the AI usage of one chat request.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects the AI usage of one chat request.
 */
final class AISCB_AI_Usage_Accumulator {
	/**
	 * Totals collected so far.
	 *
	 * @var array
	 */
	private $summary;

	/**
	 * Starts with empty totals.
	 */
	public function __construct() {
		$this->summary = array(
			'total_requests'                => 0,
			'completed_requests'            => 0,
			'failed_requests'               => 0,
			'total_input_tokens'            => 0,
			'total_output_tokens'           => 0,
			'total_thinking_tokens'         => 0,
			'total_cache_creation_tokens'   => 0,
			'total_cache_read_tokens'       => 0,
			'total_request_characters_in'   => 0,
			'total_response_characters_out' => 0,
			'usage_sources'                 => array(),
			'providers'                     => array(),
			'purposes'                      => array(),
		);
	}

	/**
	 * Adds the usage of one AI request.
	 *
	 * @param array $usage Token usage.
	 */
	public function add_call( array $usage ): void {
		$provider              = isset( $usage['provider'] ) ? sanitize_key( (string) $usage['provider'] ) : 'unknown';
		$purpose               = isset( $usage['purpose'] ) ? sanitize_key( (string) $usage['purpose'] ) : 'unknown';
		$source                = isset( $usage['usage_source'] ) ? sanitize_key( (string) $usage['usage_source'] ) : 'unavailable';
		$success               = ! empty( $usage['success'] );
		$input_tokens          = isset( $usage['input_tokens'] ) ? max( 0, absint( $usage['input_tokens'] ) ) : 0;
		$output_tokens         = isset( $usage['output_tokens'] ) ? max( 0, absint( $usage['output_tokens'] ) ) : 0;
		$thinking_tokens       = isset( $usage['thinking_tokens'] ) ? max( 0, absint( $usage['thinking_tokens'] ) ) : 0;
		$cache_creation_tokens = isset( $usage['cache_creation_tokens'] ) ? max( 0, absint( $usage['cache_creation_tokens'] ) ) : 0;
		$cache_read_tokens     = isset( $usage['cache_read_tokens'] ) ? max( 0, absint( $usage['cache_read_tokens'] ) ) : 0;
		$request_characters    = isset( $usage['request_characters_in'] ) ? max( 0, absint( $usage['request_characters_in'] ) ) : 0;
		$response_characters   = isset( $usage['response_characters_out'] ) ? max( 0, absint( $usage['response_characters_out'] ) ) : 0;

		++$this->summary['total_requests'];
		$this->summary['completed_requests']            += $success ? 1 : 0;
		$this->summary['failed_requests']               += $success ? 0 : 1;
		$this->summary['total_input_tokens']            += $input_tokens;
		$this->summary['total_output_tokens']           += $output_tokens;
		$this->summary['total_thinking_tokens']         += $thinking_tokens;
		$this->summary['total_cache_creation_tokens']   += $cache_creation_tokens;
		$this->summary['total_cache_read_tokens']       += $cache_read_tokens;
		$this->summary['total_request_characters_in']   += $request_characters;
		$this->summary['total_response_characters_out'] += $response_characters;

		if ( ! isset( $this->summary['usage_sources'][ $source ] ) ) {
			$this->summary['usage_sources'][ $source ] = 0;
		}

		++$this->summary['usage_sources'][ $source ];

		if ( ! isset( $this->summary['providers'][ $provider ] ) ) {
			$this->summary['providers'][ $provider ] = $this->create_bucket();
		}

		if ( ! isset( $this->summary['purposes'][ $purpose ] ) ) {
			$this->summary['purposes'][ $purpose ] = $this->create_bucket();
		}

		$this->add_to_bucket( $this->summary['providers'][ $provider ], $success, $source, $input_tokens, $output_tokens, $thinking_tokens, $cache_creation_tokens, $cache_read_tokens, $request_characters, $response_characters );
		$this->add_to_bucket( $this->summary['purposes'][ $purpose ], $success, $source, $input_tokens, $output_tokens, $thinking_tokens, $cache_creation_tokens, $cache_read_tokens, $request_characters, $response_characters );
	}

	/**
	 * Returns the totals collected so far.
	 *
	 * @return array
	 */
	public function export_summary(): array {
		return $this->summary;
	}

	/**
	 * Returns empty totals for one provider or purpose.
	 *
	 * @return array
	 */
	private function create_bucket(): array {
		return array(
			'requests'                => 0,
			'completed_requests'      => 0,
			'failed_requests'         => 0,
			'input_tokens'            => 0,
			'output_tokens'           => 0,
			'thinking_tokens'         => 0,
			'cache_creation_tokens'   => 0,
			'cache_read_tokens'       => 0,
			'request_characters_in'   => 0,
			'response_characters_out' => 0,
			'usage_sources'           => array(),
		);
	}

	/**
	 * Adds the usage of one request to the totals of a provider or purpose.
	 *
	 * @param array  $bucket                Totals to add to.
	 * @param bool   $success               Whether the request succeeded.
	 * @param string $source                Where the token counts came from.
	 * @param int    $input_tokens          Input tokens.
	 * @param int    $output_tokens         Output tokens.
	 * @param int    $thinking_tokens       Thinking tokens.
	 * @param int    $cache_creation_tokens Tokens written to the provider cache.
	 * @param int    $cache_read_tokens     Tokens read from the provider cache.
	 * @param int    $request_characters    Characters sent.
	 * @param int    $response_characters   Characters received.
	 */
	private function add_to_bucket( array &$bucket, bool $success, string $source, int $input_tokens, int $output_tokens, int $thinking_tokens, int $cache_creation_tokens, int $cache_read_tokens, int $request_characters, int $response_characters ): void {
		++$bucket['requests'];
		$bucket['completed_requests']      += $success ? 1 : 0;
		$bucket['failed_requests']         += $success ? 0 : 1;
		$bucket['input_tokens']            += $input_tokens;
		$bucket['output_tokens']           += $output_tokens;
		$bucket['thinking_tokens']         += $thinking_tokens;
		$bucket['cache_creation_tokens']   += $cache_creation_tokens;
		$bucket['cache_read_tokens']       += $cache_read_tokens;
		$bucket['request_characters_in']   += $request_characters;
		$bucket['response_characters_out'] += $response_characters;

		if ( ! isset( $bucket['usage_sources'][ $source ] ) ) {
			$bucket['usage_sources'][ $source ] = 0;
		}

		++$bucket['usage_sources'][ $source ];
	}
}

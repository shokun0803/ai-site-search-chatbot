<?php
/**
 * Chat rate limits and AI usage limits.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chat rate limits and AI usage limits.
 */
final class AISCB_Rate_Limiter {
	/**
	 * Counts a request from the current visitor and tells whether it is over the
	 * limit.
	 *
	 * @return bool
	 */
	public static function is_rate_limited(): bool {
		$ip    = self::get_client_ip_address();
		$key   = 'aiscb_rate_' . md5( $ip );
		$now   = time();
		$state = get_transient( $key );

		if ( ! is_array( $state ) ) {
			$state = array(
				'timestamps'    => array(),
				'blocked_until' => 0,
			);
		}

		$state = wp_parse_args(
			$state,
			array(
				'timestamps'    => array(),
				'blocked_until' => 0,
			)
		);

		if ( $state['blocked_until'] > $now ) {
			set_transient( $key, $state, max( 1, $state['blocked_until'] - $now ) );

			return true;
		}

		$timestamps = array_values(
			array_filter(
				array_map( 'absint', (array) $state['timestamps'] ),
				static function ( int $timestamp ) use ( $now ): bool {
					return $timestamp >= ( $now - MINUTE_IN_SECONDS );
				}
			)
		);

		$recent_burst_count = 0;

		foreach ( $timestamps as $timestamp ) {
			if ( $timestamp >= ( $now - 10 ) ) {
				++$recent_burst_count;
			}
		}

		if ( $recent_burst_count >= 3 || count( $timestamps ) >= 20 ) {
			$state['timestamps']    = $timestamps;
			$state['blocked_until'] = $now + 60;
			set_transient( $key, $state, 60 );

			return true;
		}

		$timestamps[]           = $now;
		$state['timestamps']    = $timestamps;
		$state['blocked_until'] = 0;
		set_transient( $key, $state, MINUTE_IN_SECONDS );

		return false;
	}

	/**
	 * Returns the visitor's IP address, reading only the proxy header chosen in
	 * the settings.
	 *
	 * @return string
	 */
	public static function get_client_ip_address(): string {
		/*
		 * Forwarded headers are trivially spoofable by the client, so one is only
		 * honored when the site owner declares which header their proxy overwrites.
		 * Reading any other header would let visitors bypass the per-IP rate
		 * limiter and AI spend throttle by sending a fresh fake IP every time.
		 */
		$headers        = array(
			'cf-connecting-ip' => array( 'HTTP_CF_CONNECTING_IP' ),
			'x-real-ip'        => array( 'HTTP_X_REAL_IP' ),
			'x-forwarded-for'  => array( 'HTTP_X_FORWARDED_FOR' ),
			'auto'             => array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ),
		);
		$trusted_header = AISCB_Settings::sanitize_trusted_proxy_header( AISCB_Settings::get_settings()['trusted_proxy_header'] );
		$candidates     = array_merge( $headers[ $trusted_header ] ?? array(), array( 'REMOTE_ADDR' ) );

		foreach ( $candidates as $server_key ) {
			if ( empty( $_SERVER[ $server_key ] ) ) {
				continue;
			}

			$raw_value = sanitize_text_field( wp_unslash( (string) $_SERVER[ $server_key ] ) );
			$parts     = array_map( 'trim', explode( ',', $raw_value ) );

			// Proxies append to X-Forwarded-For, so only the last address is theirs.
			if ( 'x-forwarded-for' === $trusted_header ) {
				$parts = array_reverse( $parts );
			}

			foreach ( $parts as $part ) {
				if ( '' === $part ) {
					continue;
				}

				if ( false !== filter_var( $part, FILTER_VALIDATE_IP ) ) {
					return $part;
				}
			}
		}

		return 'unknown';
	}

	/**
	 * Site-wide daily ceiling on outbound AI provider calls.
	 *
	 * The per-IP throttle can be spread across many source addresses (a botnet,
	 * or spoofed forwarded headers when a proxy is trusted). This global cap is
	 * the hard backstop that bounds total paid API spend regardless of source.
	 * It counts every real provider call (routing, query extraction, and answer
	 * generation), enforced centrally in request_ai_completion().
	 *
	 * @return int
	 */
	private static function get_global_ai_usage_daily_limit(): int {
		$settings = AISCB_Settings::get_settings();

		return max( 0, min( 100000, absint( $settings['ai_limit_global_daily'] ?? 500 ) ) );
	}

	/**
	 * Returns today's site-wide count of AI calls.
	 *
	 * @return array
	 */
	private static function get_global_ai_usage_state(): array {
		$today = gmdate( 'Ymd' );
		$state = get_option( AISite_Search_Chatbot::GLOBAL_AI_USAGE_OPTION, array() );

		if ( ! is_array( $state ) || ! isset( $state['day'] ) || $state['day'] !== $today ) {
			$state = array(
				'day'   => $today,
				'count' => 0,
			);
		}

		$state['count'] = isset( $state['count'] ) ? absint( $state['count'] ) : 0;

		return $state;
	}

	/**
	 * Whether the site has reached its daily limit of AI calls.
	 *
	 * @return bool
	 */
	public static function is_ai_usage_globally_limited(): bool {
		$limit = self::get_global_ai_usage_daily_limit();

		if ( $limit <= 0 ) {
			return false;
		}

		$state = self::get_global_ai_usage_state();

		return $state['count'] >= $limit;
	}

	/**
	 * Counts an AI call towards the site-wide daily limit.
	 */
	public static function register_global_ai_usage(): void {
		$state = self::get_global_ai_usage_state();
		++$state['count'];
		update_option( AISite_Search_Chatbot::GLOBAL_AI_USAGE_OPTION, $state, false );
	}

	/**
	 * Whether the current visitor has reached an AI usage limit.
	 *
	 * @return bool
	 */
	public static function is_ai_usage_limited(): bool {
		$limits             = self::get_ai_usage_limits();
		$state              = self::get_ai_usage_state();
		$now                = time();
		$recent_ten_minutes = 0;
		$recent_hour        = count( $state['timestamps'] );

		foreach ( $state['timestamps'] as $timestamp ) {
			if ( $timestamp >= ( $now - ( 10 * MINUTE_IN_SECONDS ) ) ) {
				++$recent_ten_minutes;
			}
		}

		return $recent_ten_minutes >= $limits['ten_minutes'] || $recent_hour >= $limits['one_hour'];
	}

	/**
	 * Returns how many AI answers a visitor may get in ten minutes and in an
	 * hour.
	 *
	 * @return array
	 */
	private static function get_ai_usage_limits(): array {
		$settings = AISCB_Settings::get_settings();

		return array(
			'ten_minutes' => max( 1, min( 30, absint( $settings['ai_limit_window_10m'] ?? 8 ) ) ),
			'one_hour'    => max( 1, min( 100, absint( $settings['ai_limit_window_1h'] ?? 24 ) ) ),
		);
	}

	/**
	 * Counts an AI answer for the current visitor.
	 */
	public static function register_ai_usage(): void {
		$state                 = self::get_ai_usage_state();
		$state['timestamps'][] = time();
		self::store_ai_usage_state( $state );
	}

	/**
	 * Returns when the current visitor got AI answers in the last hour.
	 *
	 * @return array
	 */
	private static function get_ai_usage_state(): array {
		$key   = self::get_ai_usage_key();
		$now   = time();
		$state = get_transient( $key );

		if ( ! is_array( $state ) ) {
			$state = array(
				'timestamps' => array(),
			);
		}

		$state = wp_parse_args(
			$state,
			array(
				'timestamps' => array(),
			)
		);

		$state['timestamps'] = array_values(
			array_filter(
				array_map( 'absint', (array) $state['timestamps'] ),
				static function ( int $timestamp ) use ( $now ): bool {
					return $timestamp >= ( $now - HOUR_IN_SECONDS );
				}
			)
		);

		set_transient( $key, $state, HOUR_IN_SECONDS );

		return $state;
	}

	/**
	 * Saves the AI usage of the current visitor.
	 *
	 * @param array $state Usage to save.
	 */
	private static function store_ai_usage_state( array $state ): void {
		set_transient( self::get_ai_usage_key(), $state, HOUR_IN_SECONDS );
	}

	/**
	 * Returns the transient name for the current visitor's AI usage.
	 *
	 * @return string
	 */
	private static function get_ai_usage_key(): string {
		return 'aiscb_ai_usage_' . md5( self::get_client_ip_address() );
	}
}

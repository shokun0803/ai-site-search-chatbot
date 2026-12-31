<?php
/**
 * Daily usage totals.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily usage totals.
 */
final class AISCB_Usage_Metrics {
	/**
	 * Deletes the usage totals.
	 */
	public static function delete_usage_metrics_data(): void {
		global $wpdb;

		delete_option( AISite_Search_Chatbot::DAILY_USAGE_CURRENT_OPTION );
		self::clear_usage_metrics_cache();

		$table_name = AISite_Search_Chatbot::get_daily_usage_table_name();
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- clears the plugin's own usage table.
	}

	/**
	 * Saves the buffered totals to the table once the day has changed.
	 */
	public static function maybe_flush_daily_usage_rollup(): void {
		$current = self::get_current_daily_usage_buffer();

		if ( empty( $current['local_day_key'] ) ) {
			return;
		}

		$today = self::get_daily_usage_period();

		if ( $current['local_day_key'] === $today['local_day_key'] ) {
			return;
		}

		self::flush_daily_usage_buffer( $current );
		delete_option( AISite_Search_Chatbot::DAILY_USAGE_CURRENT_OPTION );
	}

	/**
	 * Returns the usage totals for the admin screen.
	 *
	 * @param int $days Number of days.
	 * @return array
	 */
	public static function get_usage_metrics_overview( int $days = 30 ): array {
		$days = max( 1, min( 90, $days ) );
		self::maybe_flush_daily_usage_rollup();

		$cache_key = 'aiscb_usage_metrics_' . $days;
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$today   = self::get_daily_usage_period();
		$current = self::get_current_daily_usage_buffer();
		$rows    = self::get_daily_usage_rows( $days );
		$daily   = array();

		foreach ( $rows as $row ) {
			$key = isset( $row['local_day_key'] ) ? (string) $row['local_day_key'] : '';

			if ( '' === $key ) {
				continue;
			}

			$daily[ $key ] = self::normalize_daily_usage_row( $row );
		}

		if ( ! empty( $current['local_day_key'] ) ) {
			$daily[ $current['local_day_key'] ] = self::normalize_daily_usage_row( $current );
		}

		ksort( $daily );
		$series        = array();
		$today_summary = self::empty_daily_usage_row( $today );
		$month_summary = self::empty_daily_usage_row( $today );
		$current_month = substr( $today['local_day_key'], 0, 7 );

		foreach ( $daily as $key => $row ) {
			$series[] = $row;

			if ( $key === $today['local_day_key'] ) {
				$today_summary = $row;
			}

			if ( 0 === strpos( $key, $current_month ) ) {
				$month_summary = self::sum_daily_usage_rows( $month_summary, $row );
			}
		}

		$overview = array(
			'today'      => $today_summary,
			'this_month' => $month_summary,
			'daily'      => array_values( $series ),
		);

		set_transient( $cache_key, $overview, HOUR_IN_SECONDS );

		return $overview;
	}

	/**
	 * Adds a chat log entry to today's totals.
	 *
	 * @param array $entry Chat log entry.
	 */
	public static function record_daily_usage_from_log_entry( array $entry ): void {
		$summary = isset( $entry['ai_usage_summary'] ) && is_array( $entry['ai_usage_summary'] )
			? AISCB_Chat_Log::sanitize_ai_usage_summary_for_log( (array) $entry['ai_usage_summary'] )
			: array();

		$requests_count = isset( $summary['total_requests'] ) ? absint( $summary['total_requests'] ) : 0;

		if ( $requests_count <= 0 ) {
			return;
		}

		self::maybe_flush_daily_usage_rollup();

		$period  = self::get_daily_usage_period();
		$current = self::get_current_daily_usage_buffer();

		if ( empty( $current['local_day_key'] ) || $current['local_day_key'] !== $period['local_day_key'] ) {
			$current = self::empty_daily_usage_row( $period );
		}

		$current['requests_count'] += $requests_count;
		$current['input_tokens']   += isset( $summary['total_input_tokens'] ) ? absint( $summary['total_input_tokens'] ) : 0;
		$current['output_tokens']  += ( isset( $summary['total_output_tokens'] ) ? absint( $summary['total_output_tokens'] ) : 0 )
			+ ( isset( $summary['total_thinking_tokens'] ) ? absint( $summary['total_thinking_tokens'] ) : 0 );
		$current['total_tokens']    = $current['input_tokens'] + $current['output_tokens'];

		update_option( AISite_Search_Chatbot::DAILY_USAGE_CURRENT_OPTION, self::prepare_daily_usage_buffer_for_storage( $current ), false );
		self::clear_usage_metrics_cache();
	}

	/**
	 * Returns the buffered totals of the current day.
	 *
	 * @return array
	 */
	private static function get_current_daily_usage_buffer(): array {
		$current = get_option( AISite_Search_Chatbot::DAILY_USAGE_CURRENT_OPTION, array() );

		if ( ! is_array( $current ) ) {
			return array();
		}

		return self::normalize_daily_usage_row( $current );
	}

	/**
	 * Returns the site-local day that holds a time, with its start and end in
	 * UTC.
	 *
	 * @param int|null $timestamp Unix time, or null for now.
	 * @return array
	 */
	private static function get_daily_usage_period( ?int $timestamp = null ): array {
		$timestamp   = null === $timestamp ? time() : $timestamp;
		$timezone    = wp_timezone();
		$local_now   = new DateTimeImmutable( '@' . $timestamp );
		$local_now   = $local_now->setTimezone( $timezone );
		$local_day   = $local_now->format( 'Y-m-d' );
		$local_start = new DateTimeImmutable( $local_day . ' 00:00:00', $timezone );
		$local_end   = $local_start->modify( '+1 day' );

		return array(
			'local_day_key' => $local_day,
			'day_start_utc' => $local_start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			'day_end_utc'   => $local_end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Returns empty totals for a day.
	 *
	 * @param array $period Result of get_daily_usage_period().
	 * @return array
	 */
	private static function empty_daily_usage_row( array $period ): array {
		return array(
			'local_day_key'  => isset( $period['local_day_key'] ) ? (string) $period['local_day_key'] : '',
			'day_start_utc'  => isset( $period['day_start_utc'] ) ? (string) $period['day_start_utc'] : '',
			'day_end_utc'    => isset( $period['day_end_utc'] ) ? (string) $period['day_end_utc'] : '',
			'requests_count' => 0,
			'input_tokens'   => 0,
			'output_tokens'  => 0,
			'total_tokens'   => 0,
		);
	}

	/**
	 * Converts the totals of a day to the expected types.
	 *
	 * @param array $row Row to process.
	 * @return array
	 */
	private static function normalize_daily_usage_row( array $row ): array {
		$normalized                   = self::empty_daily_usage_row( $row );
		$normalized['requests_count'] = isset( $row['requests_count'] ) ? absint( $row['requests_count'] ) : 0;
		$normalized['input_tokens']   = isset( $row['input_tokens'] ) ? absint( $row['input_tokens'] ) : 0;
		$normalized['output_tokens']  = isset( $row['output_tokens'] ) ? absint( $row['output_tokens'] ) : 0;
		$normalized['total_tokens']   = isset( $row['total_tokens'] ) ? absint( $row['total_tokens'] ) : ( $normalized['input_tokens'] + $normalized['output_tokens'] );

		return $normalized;
	}

	/**
	 * Converts the totals of a day to the table format.
	 *
	 * @param array $row Row to process.
	 * @return array
	 */
	private static function prepare_daily_usage_buffer_for_storage( array $row ): array {
		$row = self::normalize_daily_usage_row( $row );

		return array(
			'local_day_key'  => $row['local_day_key'],
			'day_start_utc'  => $row['day_start_utc'],
			'day_end_utc'    => $row['day_end_utc'],
			'requests_count' => $row['requests_count'],
			'input_tokens'   => $row['input_tokens'],
			'output_tokens'  => $row['output_tokens'],
			'total_tokens'   => $row['total_tokens'],
		);
	}

	/**
	 * Adds the buffered totals to the table.
	 *
	 * @param array $buffer Buffered totals.
	 */
	private static function flush_daily_usage_buffer( array $buffer ): void {
		global $wpdb;

		$buffer = self::normalize_daily_usage_row( $buffer );

		if ( '' === $buffer['local_day_key'] ) {
			return;
		}

		$table_name  = AISite_Search_Chatbot::get_daily_usage_table_name();
		$now         = current_time( 'mysql', true );
		$existing_id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counter update below needs the current row of the plugin's own table.
			$wpdb->prepare(
				'SELECT id FROM %i WHERE local_day_key = %s LIMIT 1',
				$table_name,
				$buffer['local_day_key']
			)
		);

		if ( $existing_id > 0 ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic increment on the plugin's own table; the metrics cache is cleared below.
				$wpdb->prepare(
					'UPDATE %i
					SET requests_count = requests_count + %d,
						input_tokens = input_tokens + %d,
						output_tokens = output_tokens + %d,
						total_tokens = total_tokens + %d,
						updated_at = %s
					WHERE id = %d',
					$table_name,
					$buffer['requests_count'],
					$buffer['input_tokens'],
					$buffer['output_tokens'],
					$buffer['total_tokens'],
					$now,
					$existing_id
				)
			);

			self::clear_usage_metrics_cache();

			return;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- writes to the plugin's own table.
			$table_name,
			array(
				'local_day_key'  => $buffer['local_day_key'],
				'day_start_utc'  => $buffer['day_start_utc'],
				'day_end_utc'    => $buffer['day_end_utc'],
				'requests_count' => $buffer['requests_count'],
				'input_tokens'   => $buffer['input_tokens'],
				'output_tokens'  => $buffer['output_tokens'],
				'total_tokens'   => $buffer['total_tokens'],
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s' )
		);

		self::clear_usage_metrics_cache();
	}

	/**
	 * Returns the stored totals of recent days.
	 *
	 * @param int $days Number of days.
	 * @return array
	 */
	private static function get_daily_usage_rows( int $days ): array {
		global $wpdb;

		$table_name = AISite_Search_Chatbot::get_daily_usage_table_name();
		$limit      = max( 1, min( 90, $days ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's own table; get_usage_metrics_overview() caches the result.
			$wpdb->prepare(
				'SELECT local_day_key, day_start_utc, day_end_utc, requests_count, input_tokens, output_tokens, total_tokens
				FROM %i
				ORDER BY local_day_key DESC
				LIMIT %d',
				$table_name,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_reverse( $rows ) : array();
	}

	/**
	 * Adds up two sets of totals.
	 *
	 * @param array $left  First set.
	 * @param array $right Second set.
	 * @return array
	 */
	private static function sum_daily_usage_rows( array $left, array $right ): array {
		$left  = self::normalize_daily_usage_row( $left );
		$right = self::normalize_daily_usage_row( $right );

		$left['requests_count'] += $right['requests_count'];
		$left['input_tokens']   += $right['input_tokens'];
		$left['output_tokens']  += $right['output_tokens'];
		$left['total_tokens']   += $right['total_tokens'];

		return $left;
	}

	/**
	 * Clears the cached usage overview.
	 */
	public static function clear_usage_metrics_cache(): void {
		delete_transient( 'aiscb_usage_metrics_30' );
	}
}

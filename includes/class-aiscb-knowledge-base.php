<?php
/**
 * Storage of knowledge base entries.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage of knowledge base entries.
 */
final class AISCB_Knowledge_Base {
	/**
	 * Returns a valid entry status, or "draft".
	 *
	 * @param string $status Status to process.
	 * @return string
	 */
	private static function normalize_knowledge_base_status( string $status ): string {
		$status = sanitize_key( $status );

		if ( ! in_array( $status, AISite_Search_Chatbot::KNOWLEDGE_BASE_STATUSES, true ) ) {
			return 'draft';
		}

		return $status;
	}

	/**
	 * Turns a list or comma-separated string into unique post IDs.
	 *
	 * @param mixed $value Value to process.
	 * @return array
	 */
	public static function normalize_source_post_ids( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\s*,\s*/', trim( $value ) );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) );

		return $ids;
	}

	/**
	 * Cleans submitted entry fields, keeping existing values for missing ones.
	 *
	 * @param array $input    Submitted values.
	 * @param array $existing Current entry when updating.
	 * @return array
	 */
	private static function sanitize_knowledge_base_entry_input( array $input, array $existing = array() ): array {
		$source_post_ids      = self::normalize_source_post_ids( $input['source_post_ids'] ?? ( $existing['source_post_ids'] ?? array() ) );
		$question             = isset( $input['question_generalized'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $input['question_generalized'], 2000 ) : (string) ( $existing['question_generalized'] ?? '' );
		$answer               = isset( $input['answer_generalized'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $input['answer_generalized'], 8000 ) : (string) ( $existing['answer_generalized'] ?? '' );
		$status               = isset( $input['status'] ) ? self::normalize_knowledge_base_status( (string) $input['status'] ) : self::normalize_knowledge_base_status( (string) ( $existing['status'] ?? 'draft' ) );
		$matching_method_hint = isset( $input['matching_method_hint'] ) ? sanitize_key( (string) $input['matching_method_hint'] ) : (string) ( $existing['matching_method_hint'] ?? '' );
		$confidence_note      = isset( $input['confidence_note'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $input['confidence_note'], 1000 ) : (string) ( $existing['confidence_note'] ?? '' );
		$admin_notes          = isset( $input['admin_notes'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $input['admin_notes'], 4000 ) : (string) ( $existing['admin_notes'] ?? '' );

		return array(
			'export_uid'            => isset( $input['export_uid'] ) && '' !== trim( (string) $input['export_uid'] ) ? sanitize_text_field( (string) $input['export_uid'] ) : (string) ( $existing['export_uid'] ?? wp_generate_uuid4() ),
			'status'                => $status,
			'question_generalized'  => $question,
			'answer_generalized'    => $answer,
			'question_fingerprint'  => hash( 'sha256', AISCB_Text::normalize_message_for_cache( $question ) ),
			'source_post_ids'       => wp_json_encode( $source_post_ids ),
			'matching_method_hint'  => $matching_method_hint,
			'created_from_log_time' => isset( $input['created_from_log_time'] ) ? absint( $input['created_from_log_time'] ) : absint( $existing['created_from_log_time'] ?? 0 ),
			'confidence_note'       => $confidence_note,
			'admin_notes'           => $admin_notes,
			'pii_flag'              => isset( $input['pii_flag'] ) ? (int) ! empty( $input['pii_flag'] ) : (int) ( $existing['pii_flag'] ?? 0 ),
		);
	}

	/**
	 * Converts a database row to an entry.
	 *
	 * @param array $row Row to process.
	 * @return array
	 */
	public static function map_knowledge_base_row( array $row ): array {
		$source_post_ids = json_decode( (string) ( $row['source_post_ids'] ?? '[]' ), true );

		return array(
			'id'                    => isset( $row['id'] ) ? absint( $row['id'] ) : 0,
			'export_uid'            => (string) ( $row['export_uid'] ?? '' ),
			'status'                => self::normalize_knowledge_base_status( (string) ( $row['status'] ?? 'draft' ) ),
			'question_generalized'  => (string) ( $row['question_generalized'] ?? '' ),
			'answer_generalized'    => (string) ( $row['answer_generalized'] ?? '' ),
			'question_fingerprint'  => (string) ( $row['question_fingerprint'] ?? '' ),
			'source_post_ids'       => is_array( $source_post_ids ) ? array_values( array_map( 'absint', $source_post_ids ) ) : array(),
			'matching_method_hint'  => (string) ( $row['matching_method_hint'] ?? '' ),
			'created_from_log_time' => absint( $row['created_from_log_time'] ?? 0 ),
			'created_at'            => (string) ( $row['created_at'] ?? '' ),
			'created_at_iso'        => self::format_knowledge_base_datetime_iso( (string) ( $row['created_at'] ?? '' ) ),
			'updated_at'            => (string) ( $row['updated_at'] ?? '' ),
			'updated_at_iso'        => self::format_knowledge_base_datetime_iso( (string) ( $row['updated_at'] ?? '' ) ),
			'approved_at'           => (string) ( $row['approved_at'] ?? '' ),
			'approved_at_iso'       => self::format_knowledge_base_datetime_iso( (string) ( $row['approved_at'] ?? '' ) ),
			'last_used_at'          => (string) ( $row['last_used_at'] ?? '' ),
			'last_used_at_iso'      => self::format_knowledge_base_datetime_iso( (string) ( $row['last_used_at'] ?? '' ) ),
			'use_count'             => absint( $row['use_count'] ?? 0 ),
			'confidence_note'       => (string) ( $row['confidence_note'] ?? '' ),
			'admin_notes'           => (string) ( $row['admin_notes'] ?? '' ),
			'pii_flag'              => ! empty( $row['pii_flag'] ),
		);
	}

	/**
	 * Converts a UTC database date to ISO 8601.
	 *
	 * @param string $datetime Date from the database.
	 * @return string
	 */
	private static function format_knowledge_base_datetime_iso( string $datetime ): string {
		$datetime = trim( $datetime );

		if ( '' === $datetime ) {
			return '';
		}

		$parsed = date_create_immutable_from_format( 'Y-m-d H:i:s', $datetime, new DateTimeZone( 'UTC' ) );

		if ( false === $parsed ) {
			return '';
		}

		return $parsed->format( DATE_ATOM );
	}

	/**
	 * Returns an entry, or an empty array.
	 *
	 * @param int $id ID of the item.
	 * @return array
	 */
	public static function get_knowledge_base_entry( int $id ): array {
		global $wpdb;

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$row        = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table_name, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $row ) ) {
			return array();
		}

		return self::map_knowledge_base_row( $row );
	}

	/**
	 * Returns one page of entries with the total count.
	 *
	 * @param array $args Arguments that replace the defaults.
	 * @return array
	 */
	public static function list_knowledge_base_entries( array $args = array() ): array {
		global $wpdb;

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$page       = max( 1, absint( $args['page'] ?? 1 ) );
		$per_page   = max( 1, min( 100, absint( $args['per_page'] ?? 20 ) ) );
		$offset     = ( $page - 1 ) * $per_page;
		$status     = isset( $args['status'] ) ? trim( (string) $args['status'] ) : '';
		if ( '' !== $status ) {
			$status = self::normalize_knowledge_base_status( $status );
		}
		$search = isset( $args['search'] ) ? AISCB_Chat_Log::trim_chat_log_text( (string) $args['search'], 200 ) : '';

		$like = '%' . $wpdb->esc_like( $search ) . '%';

		// Each filter is skipped when its value is empty.
		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's own table; the admin list must be current.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE ( %s = '' OR status = %s )
					AND ( %s = '' OR question_generalized LIKE %s OR answer_generalized LIKE %s )",
				$table_name,
				$status,
				$status,
				$search,
				$like,
				$like
			)
		);
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's own table; the admin list must be current.
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %s = '' OR status = %s )
					AND ( %s = '' OR question_generalized LIKE %s OR answer_generalized LIKE %s )
				ORDER BY updated_at DESC, id DESC
				LIMIT %d OFFSET %d",
				$table_name,
				$status,
				$status,
				$search,
				$like,
				$like,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		return array(
			'items'    => array_map( array( __CLASS__, 'map_knowledge_base_row' ), is_array( $rows ) ? $rows : array() ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Returns a value that changes whenever approved knowledge changes. Cached
	 * answers depend on it, so they never hide newer knowledge.
	 *
	 * @return string
	 */
	public static function get_knowledge_base_revision(): string {
		return (string) get_option( AISite_Search_Chatbot::KNOWLEDGE_BASE_REVISION_OPTION, '' );
	}

	/**
	 * Records that approved knowledge has changed. Drafts are not recorded,
	 * because they are created after most AI answers and never used in answers.
	 */
	private static function renew_knowledge_base_revision(): void {
		update_option( AISite_Search_Chatbot::KNOWLEDGE_BASE_REVISION_OPTION, wp_generate_uuid4(), false );
	}

	/**
	 * Adds an entry.
	 *
	 * @param array $input Submitted values.
	 * @return array
	 */
	public static function insert_knowledge_base_entry( array $input ): array {
		global $wpdb;

		$data                = self::sanitize_knowledge_base_entry_input( $input );
		$now                 = current_time( 'mysql', true );
		$data['created_at']  = $now;
		$data['updated_at']  = $now;
		$data['approved_at'] = 'approved' === $data['status'] ? $now : null;

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- writes to the plugin's own table.
			AISite_Search_Chatbot::get_knowledge_base_table_name(),
			$data,
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return array();
		}

		$entry_id = (int) $wpdb->insert_id;

		if ( 'approved' === $data['status'] ) {
			self::renew_knowledge_base_revision();
		}

		return self::get_knowledge_base_entry( $entry_id );
	}

	/**
	 * Updates an entry.
	 *
	 * @param int   $id    ID of the item.
	 * @param array $input Submitted values.
	 * @return array
	 */
	public static function update_knowledge_base_entry( int $id, array $input ): array {
		global $wpdb;

		$existing = self::get_knowledge_base_entry( $id );

		if ( empty( $existing ) ) {
			return array();
		}

		$data               = self::sanitize_knowledge_base_entry_input( $input, $existing );
		$data['updated_at'] = current_time( 'mysql', true );

		if ( 'approved' === $data['status'] && empty( $existing['approved_at'] ) ) {
			$data['approved_at'] = current_time( 'mysql', true );
		} elseif ( 'approved' !== $data['status'] ) {
			$data['approved_at'] = null;
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- writes to the plugin's own table, whose rows are not cached.
			AISite_Search_Chatbot::get_knowledge_base_table_name(),
			$data,
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return array();
		}

		if ( 'approved' === $data['status'] || 'approved' === $existing['status'] ) {
			self::renew_knowledge_base_revision();
		}

		return self::get_knowledge_base_entry( $id );
	}

	/**
	 * Deletes an entry.
	 *
	 * @param int $id ID of the item.
	 * @return bool
	 */
	public static function delete_knowledge_base_entry( int $id ): bool {
		global $wpdb;

		$existing = self::get_knowledge_base_entry( $id );
		$deleted  = $wpdb->delete( AISite_Search_Chatbot::get_knowledge_base_table_name(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- writes to the plugin's own table, whose rows are not cached.

		if ( $deleted && 'approved' === ( $existing['status'] ?? '' ) ) {
			self::renew_knowledge_base_revision();
		}

		return false !== $deleted;
	}

	/**
	 * Finds an entry by the ID used in CSV files.
	 *
	 * @param string $export_uid ID used in CSV files.
	 * @return array
	 */
	public static function get_knowledge_base_entry_by_export_uid( string $export_uid ): array {
		global $wpdb;

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$row        = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE export_uid = %s', $table_name, sanitize_text_field( $export_uid ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $row ) ) {
			return array();
		}

		return self::map_knowledge_base_row( $row );
	}

	/**
	 * Finds the latest entry with the same normalized question.
	 *
	 * @param string $question_fingerprint Hash of the normalized question.
	 * @return array
	 */
	public static function get_knowledge_base_entry_by_question_fingerprint( string $question_fingerprint ): array {
		global $wpdb;

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$row        = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE question_fingerprint = %s ORDER BY updated_at DESC LIMIT 1', $table_name, sanitize_text_field( $question_fingerprint ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $row ) ) {
			return array();
		}

		return self::map_knowledge_base_row( $row );
	}

	/**
	 * Counts a use of an entry.
	 *
	 * @param int $id ID of the item.
	 */
	public static function mark_knowledge_base_entry_as_used( int $id ): void {
		global $wpdb;

		if ( $id <= 0 ) {
			return;
		}

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET use_count = use_count + 1, last_used_at = %s WHERE id = %d', $table_name, current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}

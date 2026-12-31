<?php
/**
 * CSV export and import of the knowledge base.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CSV export and import of the knowledge base.
 */
final class AISCB_Knowledge_CSV {
	/**
	 * Returns all entries as CSV.
	 *
	 * @return string
	 */
	public static function export_knowledge_base_as_csv(): string {
		// php://temp is an in-memory stream, not real filesystem I/O, so WP_Filesystem does not apply here.
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $stream ) {
			return '';
		}

		fwrite( $stream, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		self::write_csv_row( $stream, array( 'export_uid', 'status', 'question_generalized', 'answer_generalized', 'source_post_ids', 'matching_method_hint', 'updated_at' ) );

		$page = 1;

		// The list is capped at 100 entries per page, so walk every page.
		do {
			$entries = AISCB_Knowledge_Base::list_knowledge_base_entries(
				array(
					'page'     => $page,
					'per_page' => 100,
				)
			);

			foreach ( $entries['items'] as $entry ) {
				self::write_csv_row(
					$stream,
					array(
						$entry['export_uid'],
						$entry['status'],
						$entry['question_generalized'],
						$entry['answer_generalized'],
						implode( ',', $entry['source_post_ids'] ),
						$entry['matching_method_hint'],
						$entry['updated_at'],
					)
				);
			}

			$has_more = 100 === count( $entries['items'] );
			++$page;
		} while ( $has_more );

		rewind( $stream );
		$content = stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return is_string( $content ) ? $content : '';
	}

	/**
	 * Writes a CSV row that is safe to open in a spreadsheet. Questions come from
	 * visitors, and a cell starting with one of these characters would run as a
	 * formula, so it gets a leading apostrophe that the import removes again.
	 *
	 * @param resource $stream Open file handle.
	 * @param array    $cells  Cell values.
	 */
	private static function write_csv_row( $stream, array $cells ): void {
		$cells = array_map(
			static function ( $cell ): string {
				$cell = (string) $cell;

				return preg_match( "/^'*[=+\\-@\\t\\r＝＋－＠]/u", $cell ) ? "'" . $cell : $cell;
			},
			$cells
		);

		// An empty escape character keeps quotes after a backslash doubled, as spreadsheets expect.
		fputcsv( $stream, $cells, ',', '"', '' );
	}

	/**
	 * Parses CSV rows, including files written by earlier versions.
	 *
	 * @param string $csv_content  CSV data.
	 * @param int    $column_count Expected number of columns.
	 * @return array
	 */
	private static function read_csv_rows( string $csv_content, int $column_count ): array {
		// Files exported before 1.3.3 used a backslash as the escape character.
		foreach ( array( '', '\\' ) as $escape ) {
			$rows = array();
			// php://temp is an in-memory stream, not real filesystem I/O, so WP_Filesystem does not apply here.
			$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false === $stream ) {
				return array();
			}

			fwrite( $stream, $csv_content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			rewind( $stream );
			$row = fgetcsv( $stream, null, ',', '"', $escape );

			while ( false !== $row ) {
				$rows[] = array_map(
					static function ( $cell ): string {
						return (string) preg_replace( "/^'(?='*[=+\\-@\\t\\r＝＋－＠])/u", '', (string) $cell );
					},
					$row
				);
				$row    = fgetcsv( $stream, null, ',', '"', $escape );
			}

			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( array( $column_count ) === array_values( array_unique( array_map( 'count', $rows ) ) ) ) {
				return $rows;
			}

			$first_rows = $first_rows ?? $rows;
		}

		return $first_rows;
	}

	/**
	 * Adds or updates entries from CSV and returns the counts.
	 *
	 * @param string $csv_content CSV data.
	 * @return array
	 */
	public static function import_knowledge_base_from_csv( string $csv_content ): array {
		$csv_content      = preg_replace( '/^\xEF\xBB\xBF/', '', $csv_content );
		$required_headers = array( 'export_uid', 'status', 'question_generalized', 'answer_generalized', 'source_post_ids', 'matching_method_hint', 'updated_at' );
		$rows             = self::read_csv_rows( (string) $csv_content, count( $required_headers ) );
		$headers          = array_shift( $rows );

		if ( $required_headers !== $headers ) {
			return array(
				'created' => 0,
				'updated' => 0,
				'errors'  => array( __( 'The CSV header is invalid. Export a sample file from this plugin and use the same columns.', 'ai-site-search-chatbot' ) ),
			);
		}

		$created = 0;
		$updated = 0;
		$errors  = array();

		foreach ( $rows as $row ) {
			if ( count( $row ) !== count( $required_headers ) ) {
				$errors[] = __( 'One or more CSV rows are malformed.', 'ai-site-search-chatbot' );
				continue;
			}

			$record = array_combine( $required_headers, $row );

			if ( ! is_array( $record ) || '' === trim( (string) $record['export_uid'] ) ) {
				$errors[] = __( 'Each CSV row must contain a non-empty export_uid.', 'ai-site-search-chatbot' );
				continue;
			}

			$existing = AISCB_Knowledge_Base::get_knowledge_base_entry_by_export_uid( (string) $record['export_uid'] );
			$payload  = array(
				'export_uid'           => $record['export_uid'],
				'status'               => $record['status'],
				'question_generalized' => $record['question_generalized'],
				'answer_generalized'   => $record['answer_generalized'],
				'source_post_ids'      => $record['source_post_ids'],
				'matching_method_hint' => $record['matching_method_hint'],
			);

			if ( empty( $existing ) ) {
				if ( ! empty( AISCB_Knowledge_Base::insert_knowledge_base_entry( $payload ) ) ) {
					++$created;
					continue;
				}

				$errors[] = sprintf( /* translators: %s: CSV row export UID that failed to import. */ __( 'Could not import entry %s.', 'ai-site-search-chatbot' ), $record['export_uid'] );
				continue;
			}

			if ( ! empty( AISCB_Knowledge_Base::update_knowledge_base_entry( (int) $existing['id'], $payload ) ) ) {
				++$updated;
				continue;
			}

			$errors[] = sprintf( /* translators: %s: CSV row export UID that failed to update. */ __( 'Could not update entry %s.', 'ai-site-search-chatbot' ), $record['export_uid'] );
		}

		return array(
			'created' => $created,
			'updated' => $updated,
			'errors'  => $errors,
		);
	}
}

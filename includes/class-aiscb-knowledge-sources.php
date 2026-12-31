<?php
/**
 * Keeps knowledge base entries in step with the posts they cite.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps knowledge base entries in step with the posts they cite.
 */
final class AISCB_Knowledge_Sources {
	/**
	 * Keeps the IDs of posts that visitors can still read.
	 *
	 * @param array $ids Post IDs.
	 * @return array
	 */
	public static function get_available_source_post_ids( array $ids ): array {
		return array_values(
			array_filter(
				array_map( 'absint', $ids ),
				array( 'AISCB_Content', 'is_source_post_available' )
			)
		);
	}

	/**
	 * Returns the approved entries that cite a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private static function get_approved_knowledge_entry_ids_by_source_post( int $post_id ): array {
		global $wpdb;

		if ( $post_id <= 0 ) {
			return array();
		}

		$table_name = AISite_Search_Chatbot::get_knowledge_base_table_name();
		$rows       = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source_post_ids FROM %i WHERE status = %s AND source_post_ids LIKE %s', $table_name, 'approved', '%' . $wpdb->esc_like( (string) $post_id ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids        = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$source_ids = json_decode( (string) $row['source_post_ids'], true );

			// The LIKE prefilter also matches e.g. 12 inside 123, so confirm exactly.
			if ( is_array( $source_ids ) && in_array( $post_id, array_map( 'absint', $source_ids ), true ) ) {
				$ids[] = absint( $row['id'] );
			}
		}

		return $ids;
	}

	/**
	 * Schedules a source check for an entry unless one is already waiting.
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $delay    Seconds to wait.
	 * @param int $attempt  Number of earlier attempts.
	 */
	private static function schedule_knowledge_source_refresh( int $entry_id, int $delay, int $attempt = 0 ): void {
		$args = array( $entry_id, $attempt );

		if ( ! wp_next_scheduled( AISite_Search_Chatbot::KNOWLEDGE_SOURCE_REFRESH_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, AISite_Search_Chatbot::KNOWLEDGE_SOURCE_REFRESH_HOOK, $args );
		}
	}

	/**
	 * Schedules a source check for every approved entry that cites a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function queue_knowledge_source_checks_for_post( int $post_id ): void {
		foreach ( self::get_approved_knowledge_entry_ids_by_source_post( $post_id ) as $entry_id ) {
			self::schedule_knowledge_source_refresh( $entry_id, AISite_Search_Chatbot::KNOWLEDGE_SOURCE_REFRESH_DELAY );
		}
	}

	/**
	 * Checks the entries that cite a post once it is no longer published.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       The post.
	 */
	public static function handle_source_post_status_transition( $new_status, $old_status, $post ): void {
		if ( 'publish' === $old_status && 'publish' !== $new_status && $post instanceof WP_Post ) {
			self::queue_knowledge_source_checks_for_post( (int) $post->ID );
		}
	}

	/**
	 * Checks the entries that cite a post once it gets a password or another post
	 * type.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Post after the update.
	 * @param WP_Post $post_before Post before the update.
	 */
	public static function handle_source_post_updated( $post_id, $post_after, $post_before ): void {
		if ( ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post || 'publish' !== $post_after->post_status ) {
			return;
		}

		$password_added = '' === (string) $post_before->post_password && '' !== (string) $post_after->post_password;
		$type_changed   = $post_before->post_type !== $post_after->post_type;

		if ( $password_added || $type_changed ) {
			self::queue_knowledge_source_checks_for_post( (int) $post_id );
		}
	}

	/**
	 * Checks the entries that cite a deleted post.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    The post.
	 */
	public static function handle_source_post_deleted( $post_id, $post = null ): void {
		// Trashing already went through the status transition; only a direct
		// delete of a still-published post needs handling here.
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && 'revision' !== $post->post_type ) {
			self::queue_knowledge_source_checks_for_post( (int) $post_id );
		}
	}

	/**
	 * Daily safety net for sources that became unavailable without a hook we
	 * listen to (direct database edits, changed post type visibility, or
	 * changes made before this check existed).
	 */
	public static function sweep_orphaned_knowledge_entries(): void {
		$page      = 1;
		$scheduled = 0;

		do {
			$entries = AISCB_Knowledge_Base::list_knowledge_base_entries(
				array(
					'status'   => 'approved',
					'page'     => $page,
					'per_page' => 100,
				)
			);

			foreach ( $entries['items'] as $entry ) {
				if ( empty( $entry['source_post_ids'] ) || ! empty( self::get_available_source_post_ids( $entry['source_post_ids'] ) ) ) {
					continue;
				}

				// Stagger the refreshes so a large sweep does not fire many AI requests at once.
				self::schedule_knowledge_source_refresh( (int) $entry['id'], MINUTE_IN_SECONDS * ( 1 + $scheduled ) );
				++$scheduled;
			}

			$has_more = 100 === count( $entries['items'] );
			++$page;
		} while ( $has_more );
	}

	/**
	 * Runs after an approved entry may have lost its source posts. When at least
	 * one source is still public nothing is done (unavailable sources are already
	 * ignored at match time). When none remain, the entry is demoted to draft,
	 * and if a fresh site search finds content, its answer and sources are
	 * rewritten from that content so an admin can review and re-approve it.
	 *
	 * @param mixed $entry_id Entry ID.
	 * @param mixed $attempt  Number of earlier attempts.
	 */
	public static function refresh_orphaned_knowledge_entry( $entry_id, $attempt = 0 ): void {
		$entry_id = absint( $entry_id );
		$attempt  = absint( $attempt );
		$entry    = AISCB_Knowledge_Base::get_knowledge_base_entry( $entry_id );

		if ( empty( $entry ) || 'approved' !== $entry['status'] || empty( $entry['source_post_ids'] ) ) {
			return;
		}

		if ( ! empty( self::get_available_source_post_ids( $entry['source_post_ids'] ) ) ) {
			return;
		}

		$settings   = AISCB_Settings::get_settings();
		$can_use_ai = AISCB_Settings::has_active_provider_credential( $settings ) && '' !== trim( (string) ( $settings['model'] ?? '' ) );

		// Wait for the site-wide daily AI budget to reset rather than giving up.
		// Matching already ignores this entry, so waiting is safe.
		if ( $can_use_ai && AISCB_Rate_Limiter::is_ai_usage_globally_limited() && $attempt < AISite_Search_Chatbot::KNOWLEDGE_SOURCE_REFRESH_MAX_ATTEMPTS ) {
			self::schedule_knowledge_source_refresh( $entry_id, HOUR_IN_SECONDS, $attempt + 1 );
			return;
		}

		$lost_ids    = implode(
			', ',
			array_map(
				static function ( int $id ): string {
					return '#' . $id;
				},
				$entry['source_post_ids']
			)
		);
		$regenerated = $can_use_ai ? self::regenerate_knowledge_answer_from_site_search( $settings, (string) $entry['question_generalized'] ) : array( 'status' => 'no-ai' );
		$timestamp   = wp_date( 'Y-m-d H:i' );

		if ( 'answered' === $regenerated['status'] ) {
			$previous_answer = AISCB_Chat_Log::trim_chat_log_text( (string) $entry['answer_generalized'], 1500 );
			/* translators: 1: date and time, 2: list of source post IDs, 3: previous answer. */
			$history = sprintf( __( '[%1$s] Source posts %2$s are no longer public, so the answer was regenerated from a new site search. Previous answer: %3$s', 'ai-site-search-chatbot' ), $timestamp, $lost_ids, $previous_answer );

			AISCB_Knowledge_Base::update_knowledge_base_entry(
				$entry_id,
				array(
					'status'               => 'draft',
					'answer_generalized'   => $regenerated['answer'],
					'source_post_ids'      => $regenerated['source_post_ids'],
					'matching_method_hint' => ! empty( $regenerated['needs_date_review'] ) ? AISite_Search_Chatbot::KNOWLEDGE_DATE_REVIEW_HINT : 'source_refreshed',
					/* translators: %s: list of source post IDs. */
					'confidence_note'      => ( ! empty( $regenerated['needs_date_review'] ) ? AISCB_Search::prepend_date_review_note( '' ) . ' ' : '' ) . sprintf( __( 'Source posts %s are no longer public. The answer and sources were regenerated from a new site search and the entry was returned to draft. Review it before approving again.', 'ai-site-search-chatbot' ), $lost_ids ),
					'admin_notes'          => trim( $history . ' ' . (string) $entry['admin_notes'] ),
					'pii_flag'             => ( ! empty( $entry['pii_flag'] ) || ! empty( $regenerated['pii_flag'] ) ) ? 1 : 0,
				)
			);

			return;
		}

		$reasons = array(
			'no-results'     => __( 'A new site search found no matching public content.', 'ai-site-search-chatbot' ),
			'not-reusable'   => __( 'An answer was found, but the AI judged it not reusable as saved knowledge (for example, it is private or one-off).', 'ai-site-search-chatbot' ),
			'no-ai'          => __( 'The answer could not be regenerated because no AI provider is configured.', 'ai-site-search-chatbot' ),
			'provider-error' => __( 'The answer could not be regenerated because the AI request failed.', 'ai-site-search-chatbot' ),
		);
		$reason  = $reasons[ $regenerated['status'] ] ?? $reasons['provider-error'];

		AISCB_Knowledge_Base::update_knowledge_base_entry(
			$entry_id,
			array(
				'status'               => 'draft',
				'matching_method_hint' => 'source_lost',
				/* translators: 1: list of source post IDs, 2: reason the answer was not regenerated. */
				'confidence_note'      => sprintf( __( 'Source posts %1$s are no longer public, so the entry was returned to draft. %2$s Update the answer and sources manually, or archive the entry.', 'ai-site-search-chatbot' ), $lost_ids, $reason ),
			)
		);
	}

	/**
	 * Writes a new answer from current site content and records the AI usage.
	 *
	 * @param array  $settings Plugin settings.
	 * @param string $question Question to answer.
	 * @return array
	 */
	private static function regenerate_knowledge_answer_from_site_search( array $settings, string $question ): array {
		$usage_accumulator = new AISCB_AI_Usage_Accumulator();
		$result            = self::run_knowledge_regeneration( $settings, $question, $usage_accumulator );

		AISCB_Usage_Metrics::record_daily_usage_from_log_entry( array( 'ai_usage_summary' => $usage_accumulator->export_summary() ) );

		return $result;
	}

	/**
	 * Searches the site and asks the AI for a new, reusable answer.
	 *
	 * @param array                      $settings          Plugin settings.
	 * @param string                     $question          Question to answer.
	 * @param AISCB_AI_Usage_Accumulator $usage_accumulator Collects the AI usage of the request.
	 * @return array
	 */
	private static function run_knowledge_regeneration( array $settings, string $question, AISCB_AI_Usage_Accumulator $usage_accumulator ): array {
		if ( '' === trim( $question ) ) {
			return array( 'status' => 'no-results' );
		}

		$route   = array(
			'intent'  => 'site-search',
			'queries' => AISCB_Search_Query::resolve_search_queries( $question, $settings, array(), $usage_accumulator ),
		);
		$results = AISCB_Search::search_site_content( $question, $settings, $route, $usage_accumulator );

		if ( empty( $results ) ) {
			return array( 'status' => 'no-results' );
		}

		$response = AISCB_AI_Client::request_ai_answer( $settings, $question, $results, array(), $usage_accumulator );

		if ( is_wp_error( $response ) || empty( $response['success'] ) || '' === trim( (string) $response['content'] ) ) {
			return array( 'status' => 'provider-error' );
		}

		$answer = AISCB_Chat_Log::trim_chat_log_text( (string) $response['content'], 8000 );

		// Generalize the fresh answer the same way new drafts are generated. Fall
		// back to the raw answer only when that request fails; an explicit
		// "not reusable" verdict (e.g. dated content) is respected.
		$generalized = AISCB_AI_Client::request_ai_answer(
			$settings,
			$question,
			$results,
			array(
				'purpose'       => 'knowledge_candidate_generation',
				'system_prompt' => AISCB_Knowledge_Drafts::build_knowledge_candidate_generation_system_prompt(),
				'user_prompt'   => AISCB_Knowledge_Drafts::build_knowledge_candidate_generation_prompt( $question, $answer, $results ),
			),
			$usage_accumulator
		);
		$pii_flag    = false;

		if ( ! is_wp_error( $generalized ) && ! empty( $generalized['success'] ) && ! empty( $generalized['content'] ) ) {
			$candidate = AISCB_Knowledge_Drafts::parse_knowledge_candidate_generation_response( (string) $generalized['content'] );

			if ( empty( $candidate['should_save'] ) || '' === $candidate['answer_generalized'] ) {
				return array( 'status' => 'not-reusable' );
			}

			$answer            = $candidate['answer_generalized'];
			$pii_flag          = ! empty( $candidate['pii_flag'] );
			$needs_date_review = AISCB_Search::needs_date_review( $candidate );
		} else {
			$needs_date_review = AISCB_Search::contains_specific_date( $answer );
		}

		return array(
			'status'            => 'answered',
			'answer'            => $answer,
			'source_post_ids'   => AISCB_Search::get_result_ids( $results ),
			'pii_flag'          => $pii_flag || AISCB_Knowledge_Drafts::contains_sensitive_pattern( $answer ),
			'needs_date_review' => $needs_date_review,
		);
	}

	/**
	 * Returns the title, link, and status of a source post for the admin screen.
	 *
	 * @param int $id ID of the item.
	 * @return array
	 */
	public static function describe_knowledge_source_post( int $id ): array {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
			return array(
				'id'    => $id,
				'found' => false,
			);
		}

		// Only reveal details of posts the current user is allowed to read.
		// "read_post" allows every published post, even password protected ones.
		if ( ! current_user_can( 'read_post', $id ) || ( '' !== (string) $post->post_password && ! current_user_can( 'edit_post', $id ) ) ) {
			return array(
				'id'         => $id,
				'found'      => true,
				'accessible' => false,
			);
		}

		$post_type_object = get_post_type_object( $post->post_type );
		$status_object    = get_post_status_object( $post->post_status );
		$is_published     = 'publish' === $post->post_status;
		$view_url         = $is_published ? get_permalink( $post ) : get_preview_post_link( $post );
		$edit_url         = current_user_can( 'edit_post', $id ) ? get_edit_post_link( $post, 'raw' ) : '';
		$content          = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( AISCB_Content::strip_unregistered_shortcodes( do_shortcode( (string) $post->post_content ) ) ) ) );
		$content_limit    = 2000;

		if ( AISCB_Text::unicode_length( $content ) > $content_limit ) {
			$content = ( function_exists( 'mb_substr' ) ? mb_substr( $content, 0, $content_limit, 'UTF-8' ) : substr( $content, 0, $content_limit ) ) . '...';
		}

		return array(
			'id'              => $id,
			'found'           => true,
			'accessible'      => true,
			'title'           => wp_strip_all_tags( get_the_title( $post ) ),
			'post_type_label' => $post_type_object ? (string) $post_type_object->labels->singular_name : $post->post_type,
			'status'          => $post->post_status,
			'status_label'    => $status_object ? (string) $status_object->label : $post->post_status,
			'is_published'    => $is_published,
			'is_available'    => AISCB_Content::is_source_post_available( $id ),
			'has_password'    => '' !== (string) $post->post_password,
			'date'            => get_the_date( '', $post ),
			'modified'        => get_the_modified_date( '', $post ),
			'view_url'        => $view_url ? (string) $view_url : '',
			'edit_url'        => $edit_url ? (string) $edit_url : '',
			'content'         => $content,
		);
	}
}

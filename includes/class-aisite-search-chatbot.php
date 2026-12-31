<?php
/**
 * Plugin lifecycle, shared constants, database tables, and capabilities.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin lifecycle, shared constants, database tables, and capabilities.
 */
final class AISite_Search_Chatbot {
	const VERSION                                 = '1.3.6';
	const TOKEN_ESTIMATION_VERSION                = 'char-mix-v1';
	const OPTION_KEY                              = 'aiscb_settings';
	const OPTION_GROUP                            = 'aiscb_settings_group';
	const LEGACY_PROVIDER_MIGRATION_OPTION        = 'aiscb_legacy_provider_migration_version';
	const LEGACY_PROVIDER_MIGRATION_VERSION       = '1';
	const LEGACY_PROVIDER_MIGRATION_NOTICE_OPTION = 'aiscb_legacy_provider_migration_notice';
	const REST_NAMESPACE                          = 'ai-site-search-chatbot/v1';
	const SHORTCODE                               = 'ai_site_search_chatbot';
	const CHAT_LOG_OPTION                         = 'aiscb_chat_logs';
	const CHAT_LOG_LIMIT                          = 50;
	const MESSAGE_LENGTH_LIMIT                    = 500;
	// Number of earlier chat messages (visitor questions and assistant answers
	// each count as one) sent as context. The minimum keeps follow-ups to a
	// clarifying question working; the maximum caps token use.
	const CONVERSATION_HISTORY_MIN          = 2;
	const CONVERSATION_HISTORY_MAX          = 10;
	const CONVERSATION_HISTORY_TEXT_LIMIT   = 500;
	const SEARCH_SUGGESTION_POOL_TRANSIENT  = 'aiscb_search_suggestion_pool';
	const META_TEXT_LIMIT                   = 2000;
	const SHORTCODE_TEXT_META_KEY           = '_aiscb_shortcode_text';
	const SHORTCODE_TEXT_VERSION            = 3;
	const SHORTCODE_TEXT_TTL                = 12 * HOUR_IN_SECONDS;
	const SHORTCODE_TEXT_LIMIT              = 20000;
	const SHORTCODE_SEARCH_CANDIDATE_LIMIT  = 100;
	const SHORTCODE_RENDERS_PER_REQUEST     = 10;
	const CHAT_LOG_RETRYABLE_STATUSES       = array(
		'fallback-no-config',
		'fallback-no-results',
		'fallback-provider-error',
		'fallback-site-guidance-provider-error',
		'ai-limited',
		'ai-limited-site-guidance',
	);
	const DAILY_USAGE_TABLE                 = 'aiscb_daily_usage';
	const DAILY_USAGE_SCHEMA_OPTION         = 'aiscb_daily_usage_schema_version';
	const DAILY_USAGE_SCHEMA_VERSION        = '1.0.0';
	const DAILY_USAGE_CURRENT_OPTION        = 'aiscb_daily_usage_current';
	const GLOBAL_AI_USAGE_OPTION            = 'aiscb_ai_usage_global';
	const KNOWLEDGE_BASE_TABLE              = 'aiscb_knowledge_base';
	const KNOWLEDGE_BASE_SCHEMA_OPTION      = 'aiscb_knowledge_base_schema_version';
	const KNOWLEDGE_BASE_SCHEMA_VERSION     = '1.0.0';
	const KNOWLEDGE_BASE_REVISION_OPTION    = 'aiscb_knowledge_base_revision';
	const KNOWLEDGE_BASE_MATCH_MODE_AI_ONLY = 'ai_only';
	const KNOWLEDGE_BASE_MATCH_MODE_HYBRID  = 'hybrid';
	const KNOWLEDGE_BASE_STATUSES           = array( 'draft', 'approved', 'archived' );
	const KNOWLEDGE_EDITOR_CAP              = 'aiscb_manage_knowledge_base';
	const CAPABILITIES_SCHEMA_OPTION        = 'aiscb_capabilities_schema_version';
	const CAPABILITIES_SCHEMA_VERSION       = '1.0.0';
	// Bump this whenever the text of get_default_system_prompt() changes, and
	// move the previous text into get_legacy_default_system_prompts() so sites
	// still holding it are switched to the new default.
	const SYSTEM_PROMPT_DEFAULT_VERSION         = '2026-06-24';
	const SYSTEM_PROMPT_MIGRATION_OPTION        = 'aiscb_system_prompt_migration_version';
	const KNOWLEDGE_SOURCE_REFRESH_HOOK         = 'aiscb_refresh_orphaned_knowledge_entry';
	const KNOWLEDGE_SOURCE_SWEEP_HOOK           = 'aiscb_sweep_orphaned_knowledge_entries';
	const KNOWLEDGE_SOURCE_REFRESH_DELAY        = 5 * MINUTE_IN_SECONDS;
	const KNOWLEDGE_SOURCE_REFRESH_MAX_ATTEMPTS = 24;
	const KNOWLEDGE_DATE_REVIEW_HINT            = 'date_review';

	/**
	 * Creates the settings, tables, and capabilities on activation.
	 */
	public static function activate(): void {
		self::grant_default_capabilities();

		if ( false !== get_option( self::OPTION_KEY, false ) ) {
			self::create_daily_usage_table();
			self::create_knowledge_base_table();
			return;
		}

		add_option( self::OPTION_KEY, AISCB_Settings::default_settings(), '', false );
		self::create_daily_usage_table();
		self::create_knowledge_base_table();
	}

	/**
	 * Removes the scheduled events on deactivation.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::KNOWLEDGE_SOURCE_SWEEP_HOOK );
		wp_unschedule_hook( self::KNOWLEDGE_SOURCE_REFRESH_HOOK );
	}

	/**
	 * Runs pending upgrades and registers the plugin's hooks.
	 */
	public static function init(): void {
		self::maybe_upgrade_daily_usage_schema();
		self::maybe_upgrade_knowledge_base_schema();
		self::maybe_upgrade_capabilities();
		AISCB_Settings::maybe_migrate_legacy_provider_settings();
		self::load_textdomain();
		AISCB_Settings::maybe_migrate_default_system_prompt();
		add_action( 'admin_init', array( 'AISCB_Settings', 'register_settings' ) );
		add_action( 'rest_api_init', array( 'AISCB_REST_API', 'register_rest_routes' ) );
		add_action( 'transition_post_status', array( 'AISCB_Knowledge_Sources', 'handle_source_post_status_transition' ), 10, 3 );
		add_action( 'post_updated', array( 'AISCB_Knowledge_Sources', 'handle_source_post_updated' ), 10, 3 );
		add_action( 'deleted_post', array( 'AISCB_Knowledge_Sources', 'handle_source_post_deleted' ), 10, 2 );

		foreach ( array( 'save_post', 'deleted_post', 'created_term', 'edited_term', 'delete_term' ) as $hook ) {
			add_action( $hook, array( 'AISCB_Search_Suggestions', 'clear_search_suggestion_pool' ) );
		}

		add_action( self::KNOWLEDGE_SOURCE_REFRESH_HOOK, array( 'AISCB_Knowledge_Sources', 'refresh_orphaned_knowledge_entry' ), 10, 2 );
		add_action( self::KNOWLEDGE_SOURCE_SWEEP_HOOK, array( 'AISCB_Knowledge_Sources', 'sweep_orphaned_knowledge_entries' ) );

		if ( ! wp_next_scheduled( self::KNOWLEDGE_SOURCE_SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::KNOWLEDGE_SOURCE_SWEEP_HOOK );
		}
		AISite_Search_Chatbot_Admin::init();
		AISite_Search_Chatbot_Block::init();
		AISite_Search_Chatbot_Frontend::init();
	}

	/**
	 * Updates the knowledge base table when its version has changed.
	 */
	private static function maybe_upgrade_knowledge_base_schema(): void {
		$installed_version = (string) get_option( self::KNOWLEDGE_BASE_SCHEMA_OPTION, '' );

		if ( self::KNOWLEDGE_BASE_SCHEMA_VERSION === $installed_version ) {
			return;
		}

		self::create_knowledge_base_table();
	}

	/**
	 * Updates the daily usage table when its version has changed.
	 */
	private static function maybe_upgrade_daily_usage_schema(): void {
		$installed_version = (string) get_option( self::DAILY_USAGE_SCHEMA_OPTION, '' );

		if ( self::DAILY_USAGE_SCHEMA_VERSION === $installed_version ) {
			return;
		}

		self::create_daily_usage_table();
	}

	/**
	 * Grants the default capabilities when their version has changed.
	 */
	private static function maybe_upgrade_capabilities(): void {
		$installed_version = (string) get_option( self::CAPABILITIES_SCHEMA_OPTION, '' );

		if ( self::CAPABILITIES_SCHEMA_VERSION === $installed_version ) {
			return;
		}

		self::grant_default_capabilities();
	}

	/**
	 * Lets administrators edit the knowledge base.
	 */
	private static function grant_default_capabilities(): void {
		$role = get_role( 'administrator' );

		if ( $role && ! $role->has_cap( self::KNOWLEDGE_EDITOR_CAP ) ) {
			$role->add_cap( self::KNOWLEDGE_EDITOR_CAP );
		}

		update_option( self::CAPABILITIES_SCHEMA_OPTION, self::CAPABILITIES_SCHEMA_VERSION, false );
	}

	/**
	 * Grants or revokes the plugin's knowledge-editor capability directly on
	 * individual user accounts so it can be assigned without changing anyone's
	 * existing role. Users who already have manage_options are left untouched;
	 * they always have full access through their role.
	 *
	 * @param array $user_ids IDs of the users who may edit.
	 */
	public static function sync_knowledge_editor_capabilities( array $user_ids ): void {
		$desired = array_unique( array_filter( array_map( 'absint', $user_ids ) ) );

		foreach ( get_users( array( 'fields' => array( 'ID' ) ) ) as $user_row ) {
			$user = get_userdata( (int) $user_row->ID );

			if ( ! $user || $user->has_cap( 'manage_options' ) ) {
				continue;
			}

			$should_have = in_array( $user->ID, $desired, true );
			$has_cap     = array_key_exists( self::KNOWLEDGE_EDITOR_CAP, $user->caps );

			if ( $should_have && ! $has_cap ) {
				$user->add_cap( self::KNOWLEDGE_EDITOR_CAP );
			} elseif ( ! $should_have && $has_cap ) {
				$user->remove_cap( self::KNOWLEDGE_EDITOR_CAP );
			}
		}
	}

	/**
	 * Removes the knowledge base capability from administrators and every user
	 * who was given it.
	 */
	public static function remove_all_knowledge_editor_capabilities(): void {
		$role = get_role( 'administrator' );

		if ( $role ) {
			$role->remove_cap( self::KNOWLEDGE_EDITOR_CAP );
		}

		foreach ( get_users( array( 'fields' => array( 'ID' ) ) ) as $user_row ) {
			$user = get_userdata( (int) $user_row->ID );

			if ( $user && array_key_exists( self::KNOWLEDGE_EDITOR_CAP, $user->caps ) ) {
				$user->remove_cap( self::KNOWLEDGE_EDITOR_CAP );
			}
		}
	}

	/**
	 * Whether the current user may edit the knowledge base.
	 *
	 * @return bool
	 */
	public static function is_knowledge_editor_or_admin(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( self::KNOWLEDGE_EDITOR_CAP );
	}

	/**
	 * Returns the knowledge base table name.
	 *
	 * @return string
	 */
	public static function get_knowledge_base_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::KNOWLEDGE_BASE_TABLE;
	}

	/**
	 * Returns the daily usage table name.
	 *
	 * @return string
	 */
	public static function get_daily_usage_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::DAILY_USAGE_TABLE;
	}

	/**
	 * Creates or updates the daily usage table.
	 */
	private static function create_daily_usage_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = self::get_daily_usage_table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			local_day_key char(10) NOT NULL,
			day_start_utc datetime NOT NULL,
			day_end_utc datetime NOT NULL,
			requests_count bigint(20) unsigned NOT NULL DEFAULT 0,
			input_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			output_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			total_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY local_day_key (local_day_key),
			KEY day_start_utc (day_start_utc)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( self::DAILY_USAGE_SCHEMA_OPTION, self::DAILY_USAGE_SCHEMA_VERSION, false );
	}

	/**
	 * Creates or updates the knowledge base table.
	 */
	private static function create_knowledge_base_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = self::get_knowledge_base_table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			export_uid varchar(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'draft',
			question_generalized longtext NOT NULL,
			answer_generalized longtext NOT NULL,
			question_fingerprint varchar(64) NOT NULL,
			source_post_ids longtext NOT NULL,
			matching_method_hint varchar(20) NOT NULL DEFAULT '',
			created_from_log_time bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			approved_at datetime NULL DEFAULT NULL,
			last_used_at datetime NULL DEFAULT NULL,
			use_count bigint(20) unsigned NOT NULL DEFAULT 0,
			confidence_note text NOT NULL,
			admin_notes longtext NOT NULL,
			pii_flag tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY export_uid (export_uid),
			KEY status (status),
			KEY updated_at (updated_at)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( self::KNOWLEDGE_BASE_SCHEMA_OPTION, self::KNOWLEDGE_BASE_SCHEMA_VERSION, false );
	}

	/**
	 * Deletes all plugin data: options, tables, transients, and post meta.
	 */
	public static function delete_plugin_data(): void {
		global $wpdb;

		delete_option( self::OPTION_KEY );
		delete_option( self::CHAT_LOG_OPTION );
		delete_option( self::DAILY_USAGE_CURRENT_OPTION );
		delete_option( self::GLOBAL_AI_USAGE_OPTION );
		delete_option( self::DAILY_USAGE_SCHEMA_OPTION );
		delete_option( self::KNOWLEDGE_BASE_SCHEMA_OPTION );
		delete_option( self::KNOWLEDGE_BASE_REVISION_OPTION );
		delete_option( self::LEGACY_PROVIDER_MIGRATION_OPTION );
		delete_option( self::LEGACY_PROVIDER_MIGRATION_NOTICE_OPTION );
		delete_option( self::CAPABILITIES_SCHEMA_OPTION );
		delete_option( self::SYSTEM_PROMPT_MIGRATION_OPTION );

		AISCB_Usage_Metrics::clear_usage_metrics_cache();

		$daily_usage_table = self::get_daily_usage_table_name();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $daily_usage_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own table when its data is deleted.

		$table_name = self::get_knowledge_base_table_name();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own table when its data is deleted.

		self::delete_plugin_transient_options();
		delete_post_meta_by_key( self::SHORTCODE_TEXT_META_KEY );
	}

	/**
	 * Clears everything the plugin has cached.
	 */
	public static function clear_plugin_transients(): void {
		AISCB_Usage_Metrics::clear_usage_metrics_cache();
		self::delete_plugin_transient_options();
	}

	/**
	 * Loads the bundled translations.
	 */
	public static function load_textdomain(): void {
		$domain       = 'ai-site-search-chatbot';
		$language_dir = trailingslashit( AISCB_DIR . 'languages' );

		// WordPress registers the Domain Path itself. The bundled file is loaded here
		// because default settings are translated before "init".
		if ( is_textdomain_loaded( $domain ) ) {
			return;
		}

		$locales = array_filter(
			array_unique(
				array(
					determine_locale(),
					get_locale(),
					substr( (string) determine_locale(), 0, 2 ),
					substr( (string) get_locale(), 0, 2 ),
				)
			)
		);

		foreach ( $locales as $locale ) {
			$mofile = $language_dir . $domain . '-' . $locale . '.mo';

			if ( file_exists( $mofile ) && load_textdomain( $domain, $mofile ) ) {
				return;
			}
		}
	}

	/**
	 * Deletes every transient of the plugin.
	 */
	private static function delete_plugin_transient_options(): void {
		global $wpdb;

		$option_name_like  = $wpdb->esc_like( '_transient_aiscb_' ) . '%';
		$timeout_name_like = $wpdb->esc_like( '_transient_timeout_aiscb_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $option_name_like, $timeout_name_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress has no API for deleting transients by prefix.

		if ( is_multisite() && isset( $wpdb->sitemeta ) ) {
			$site_option_name_like  = $wpdb->esc_like( '_site_transient_aiscb_' ) . '%';
			$site_timeout_name_like = $wpdb->esc_like( '_site_transient_timeout_aiscb_' ) . '%';
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $site_option_name_like, $site_timeout_name_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress has no API for deleting transients by prefix.
		}
	}
}

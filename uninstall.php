<?php
/**
 * Deletes the plugin data on uninstall when the settings ask for it.
 *
 * @package AI_Site_Search_Chatbot
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'AISCB_FILE' ) ) {
	define( 'AISCB_FILE', __DIR__ . '/ai-site-search-chatbot.php' );
}

if ( ! defined( 'AISCB_DIR' ) ) {
	define( 'AISCB_DIR', __DIR__ . '/' );
}

require_once AISCB_DIR . 'includes/class-aisite-search-chatbot.php';
require_once AISCB_DIR . 'includes/class-aiscb-usage-metrics.php';

$aiscb_settings     = get_option( AISite_Search_Chatbot::OPTION_KEY, array() );
$aiscb_cleanup_mode = is_array( $aiscb_settings ) && isset( $aiscb_settings['uninstall_cleanup_mode'] )
	? sanitize_key( (string) $aiscb_settings['uninstall_cleanup_mode'] )
	: 'retain';

if ( 'delete_all' === $aiscb_cleanup_mode ) {
	AISite_Search_Chatbot::delete_plugin_data();
	AISite_Search_Chatbot::remove_all_knowledge_editor_capabilities();
}

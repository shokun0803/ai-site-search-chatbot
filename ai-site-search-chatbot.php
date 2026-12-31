<?php
/**
 * Plugin Name: AI Site Search Chatbot
 * Description: Provides a public chatbot that searches site content and can answer visitors with an AI provider connected through WordPress Settings > Connectors.
 * Version: 1.3.4
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * Author: shokun0803
 * Text Domain: ai-site-search-chatbot
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package AI_Site_Search_Chatbot
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'AISCB_FILE' ) ) {
	define( 'AISCB_FILE', __FILE__ );
}

if ( ! defined( 'AISCB_DIR' ) ) {
	define( 'AISCB_DIR', plugin_dir_path( AISCB_FILE ) );
}

require_once AISCB_DIR . 'includes/class-aisite-search-chatbot.php';
require_once AISCB_DIR . 'includes/class-aiscb-ai-usage-accumulator.php';
require_once AISCB_DIR . 'includes/class-aiscb-ai-client.php';
require_once AISCB_DIR . 'includes/class-aiscb-answer.php';
require_once AISCB_DIR . 'includes/class-aiscb-chat-log.php';
require_once AISCB_DIR . 'includes/class-aiscb-content.php';
require_once AISCB_DIR . 'includes/class-aiscb-knowledge-base.php';
require_once AISCB_DIR . 'includes/class-aiscb-knowledge-csv.php';
require_once AISCB_DIR . 'includes/class-aiscb-knowledge-drafts.php';
require_once AISCB_DIR . 'includes/class-aiscb-knowledge-matcher.php';
require_once AISCB_DIR . 'includes/class-aiscb-knowledge-sources.php';
require_once AISCB_DIR . 'includes/class-aiscb-rate-limiter.php';
require_once AISCB_DIR . 'includes/class-aiscb-rest-api.php';
require_once AISCB_DIR . 'includes/class-aiscb-search-query.php';
require_once AISCB_DIR . 'includes/class-aiscb-search-suggestions.php';
require_once AISCB_DIR . 'includes/class-aiscb-search.php';
require_once AISCB_DIR . 'includes/class-aiscb-settings.php';
require_once AISCB_DIR . 'includes/class-aiscb-text.php';
require_once AISCB_DIR . 'includes/class-aiscb-usage-metrics.php';
require_once AISCB_DIR . 'includes/class-aisite-search-chatbot-admin.php';
require_once AISCB_DIR . 'includes/class-aisite-search-chatbot-block.php';
require_once AISCB_DIR . 'includes/class-aisite-search-chatbot-frontend.php';

register_activation_hook( AISCB_FILE, array( 'AISite_Search_Chatbot', 'activate' ) );
register_deactivation_hook( AISCB_FILE, array( 'AISite_Search_Chatbot', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'AISite_Search_Chatbot', 'init' ) );

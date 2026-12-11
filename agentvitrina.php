<?php
/**
 * Plugin Name:          AgentVitrina
 * Description:          Makes your WooCommerce store readable by AI agents: llms.txt (coexists with existing ones), schema.org enrichment for Yoast / Rank Math / WooCommerce, server-side AI agent visit stats.
 * Plugin URI:           https://rgcglobalnet.com/agentvitrina/
 * Version:              0.4.10
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               RGC GLOBAL NET SERVICES SLU, NIF B05885538
 * Author URI:           https://rgcglobalnet.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          agentvitrina
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package AgentVitrina
 */

defined( 'ABSPATH' ) || exit;

define( 'AGENTVITRINA_VERSION', '0.4.10' );
define( 'AGENTVITRINA_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-agentvitrina-settings.php';
require_once __DIR__ . '/includes/class-agentvitrina-i18n.php';
require_once __DIR__ . '/includes/class-agentvitrina-llms.php';
require_once __DIR__ . '/includes/class-agentvitrina-schema.php';
require_once __DIR__ . '/includes/class-agentvitrina-agents.php';
require_once __DIR__ . '/includes/class-agentvitrina-sync.php';
require_once __DIR__ . '/includes/class-agentvitrina-attribution.php';
if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-agentvitrina-admin.php';
}

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return; // Inert without WooCommerce.
		}
		AgentVitrina_Llms::register();
		AgentVitrina_Schema::register();
		AgentVitrina_Agents::register();
		AgentVitrina_Sync::register();
		AgentVitrina_Attribution::register();
		if ( is_admin() ) {
			AgentVitrina_Admin::register();
		}
	}
);

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', AGENTVITRINA_FILE, true );
		}
	}
);

register_deactivation_hook( __FILE__, array( 'AgentVitrina_Sync', 'unschedule_all' ) );

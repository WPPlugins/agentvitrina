<?php
/**
 * Uninstall: removes every option, transient and cron event created by AgentVitrina.
 *
 * @package AgentVitrina
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

/** Clean one site. */
function agentvitrina_uninstall_site() {
	global $wpdb;
	foreach ( array( 'agentvitrina_settings', 'agentvitrina_agent_log', 'agentvitrina_endpoint', 'agentvitrina_secret', 'agentvitrina_jsonld' ) as $agentvitrina_opt ) {
		delete_option( $agentvitrina_opt );
	}
	// M5: delete transients by known key (works with persistent object caches).
	foreach ( (array) get_option( 'agentvitrina_llms_keys', array() ) as $agentvitrina_key ) {
		delete_transient( (string) $agentvitrina_key );
	}
	delete_option( 'agentvitrina_llms_keys' );
	delete_option( 'agentvitrina_db_version' );
	delete_option( 'agentvitrina_connect' );
	// B2: drop the counter table (exists only if the counter was ever enabled).
	$agentvitrina_table = $wpdb->prefix . 'agentvitrina_agent_hits';
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $agentvitrina_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	wp_clear_scheduled_hook( 'agentvitrina_daily_sync' );
	// B-W3: queued attribution sends (Action Scheduler, group "agentvitrina").
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'agentvitrina' );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $agentvitrina_blog ) {
		switch_to_blog( $agentvitrina_blog );
		agentvitrina_uninstall_site();
		restore_current_blog();
	}
} else {
	agentvitrina_uninstall_site();
}

<?php
/**
 * Runs when the plugin is deleted. Data is only removed if the "delete data on uninstall" option is enabled.
 * Published articles are never deleted.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another copy is still installed and uses the same data. Only deleting the last copy may remove it.
if ( count( glob( WP_PLUGIN_DIR . '/*/shortsmith.php' ) ?: [] ) > 1 ) {
	return;
}

global $wpdb;

$settings = get_option( 'shortsmith_settings', [] );
if ( empty( $settings['uninstall_delete'] ) ) {
	return;
}

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_videos" ); // phpcs:ignore WordPress.DB.PreparedSQL
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_logs" ); // phpcs:ignore WordPress.DB.PreparedSQL
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_jobs" ); // phpcs:ignore WordPress.DB.PreparedSQL
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_shortsmith\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL

foreach ( [ 'shortsmith_settings', 'shortsmith_migrations', 'shortsmith_db_version', 'shortsmith_migration_error', 'shortsmith_last_run', 'shortsmith_last_attempt', 'shortsmith_err_state', 'shortsmith_activated_at', 'shortsmith_progress', 'shortsmith_lock', 'shortsmith_usage', 'shortsmith_indexnow_key', 'shortsmith_search' ] as $option ) {
	delete_option( $option );
}
delete_transient( 'shortsmith_lock' ); // The old lock (<= 0.6.0) used a transient.
delete_transient( 'shortsmith_mail_failed' );
delete_transient( 'shortsmith_handles' );
delete_transient( 'shortsmith_keywords' );
delete_transient( 'shortsmith_tracker_pause' );

foreach ( [ 'shortsmith_run', 'shortsmith_run_now', 'shortsmith_watch', 'shortsmith_cleanup', 'shortsmith_complete', 'shortsmith_refresh', 'shortsmith_retry', 'shortsmith_indexnow' ] as $hook ) {
	wp_unschedule_hook( $hook ); // With any arguments.
}

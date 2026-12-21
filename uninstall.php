<?php
/**
 * Dijalankan saat plugin dihapus. Data hanya dibersihkan jika opsi "hapus data saat uninstall" aktif.
 * Artikel yang sudah terbit tidak pernah dihapus.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$settings = get_option( 'shortsmith_settings', [] );
if ( empty( $settings['uninstall_delete'] ) ) {
	return;
}

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_videos" ); // phpcs:ignore WordPress.DB.PreparedSQL
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_logs" ); // phpcs:ignore WordPress.DB.PreparedSQL
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_shortsmith\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL

foreach ( [ 'shortsmith_settings', 'shortsmith_migrations', 'shortsmith_db_version', 'shortsmith_migration_error', 'shortsmith_last_run', 'shortsmith_last_attempt', 'shortsmith_err_state', 'shortsmith_activated_at', 'shortsmith_progress', 'shortsmith_lock' ] as $option ) {
	delete_option( $option );
}
delete_transient( 'shortsmith_lock' ); // Kunci versi lama (<= 0.6.0) memakai transient.
delete_transient( 'shortsmith_mail_failed' );

foreach ( [ 'shortsmith_run', 'shortsmith_run_now', 'shortsmith_cleanup', 'shortsmith_complete' ] as $hook ) {
	wp_clear_scheduled_hook( $hook );
}

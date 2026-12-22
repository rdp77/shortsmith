<?php
/**
 * Migration 000002: logs table (events, errors, warnings).
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $wpdb->prefix . 'shortsmith_logs';
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			level varchar(10) NOT NULL DEFAULT 'info',
			event varchar(50) NOT NULL DEFAULT '',
			video_id varchar(20) NOT NULL DEFAULT '',
			message text NULL,
			context longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY level (level),
			KEY video_id (video_id)
		) {$charset};"
		);

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			throw new \RuntimeException( 'Could not create table ' . $table );
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_logs" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

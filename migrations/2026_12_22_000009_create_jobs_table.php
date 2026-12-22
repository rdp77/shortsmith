<?php
/**
 * Migration 000009: waiting jobs. One row per requested job, deleted when a worker takes it.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $wpdb->prefix . 'shortsmith_jobs';
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(20) NOT NULL DEFAULT 'run',
			video_id varchar(20) NOT NULL DEFAULT '',
			mode varchar(10) NOT NULL DEFAULT '',
			dry tinyint(1) NOT NULL DEFAULT 0,
			langs varchar(100) NOT NULL DEFAULT '',
			video_limit int(11) NOT NULL DEFAULT 0,
			since varchar(19) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY video_id (video_id)
		) {$charset};"
		);

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			throw new \RuntimeException( 'Could not create table ' . $table );
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_jobs" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

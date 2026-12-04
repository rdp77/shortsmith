<?php
/**
 * Migration 000001: tabel video (satu baris per Shorts).
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $wpdb->prefix . 'shortsmith_videos';
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			video_id varchar(20) NOT NULL,
			title text NULL,
			published_at datetime NULL,
			duration_seconds int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			post_id_id bigint(20) unsigned NOT NULL DEFAULT 0,
			post_id_en bigint(20) unsigned NOT NULL DEFAULT 0,
			publish_at datetime NULL,
			model varchar(100) NOT NULL DEFAULT '',
			prompt_version varchar(20) NOT NULL DEFAULT '',
			tokens_in int(10) unsigned NOT NULL DEFAULT 0,
			tokens_out int(10) unsigned NOT NULL DEFAULT 0,
			cost_estimate decimal(10,6) NOT NULL DEFAULT 0,
			error text NULL,
			remote_state varchar(20) NOT NULL DEFAULT 'ok',
			remote_title_hash char(40) NOT NULL DEFAULT '',
			transcript longtext NULL,
			payload longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY video_id (video_id)
		) {$charset};"
		);

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			throw new \RuntimeException( 'Gagal membuat tabel ' . $table );
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}shortsmith_videos" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

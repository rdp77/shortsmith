<?php
/**
 * Migration 000004: transcript metadata (language, source, fetch time) and article mode (ai or plain).
 * The transcript text itself uses the `transcript` column that has existed since migration 000001.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_videos';

		$columns = [
			'transcript_lang'   => "varchar(10) NOT NULL DEFAULT ''",
			'transcript_source' => "varchar(20) NOT NULL DEFAULT ''",
			'transcript_at'     => 'datetime NULL',
			'ai_mode'           => "varchar(10) NOT NULL DEFAULT ''",
		];

		foreach ( $columns as $name => $definition ) {
			$exists = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( empty( $exists ) ) {
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$name} {$definition}" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_videos';
		foreach ( [ 'transcript_lang', 'transcript_source', 'transcript_at', 'ai_mode' ] as $name ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN {$name}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	},
];

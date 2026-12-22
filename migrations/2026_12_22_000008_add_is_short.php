<?php
/**
 * Migration 000008: YouTube's own answer to "is this a Short?". NULL = not confirmed yet (rechecked by the
 * pipeline), 0 = regular video, 1 = Short. Videos over 180 seconds are never Shorts, so they are filled in here.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table  = $wpdb->prefix . 'shortsmith_videos';
		$exists = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'is_short'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $exists ) && false === $wpdb->query( "ALTER TABLE {$table} ADD COLUMN is_short tinyint(1) NULL AFTER duration_seconds" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			throw new \RuntimeException( "Could not add column is_short to {$table}: {$wpdb->last_error}" );
		}
		if ( false === $wpdb->query( "UPDATE {$table} SET is_short = 0 WHERE duration_seconds > 180" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			throw new \RuntimeException( "Could not fill column is_short in {$table}: {$wpdb->last_error}" );
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_videos DROP COLUMN is_short" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

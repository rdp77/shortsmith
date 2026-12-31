<?php
/**
 * Migration 000015: whether a job could not read the YouTube list. The job can continue in a new request, which must
 * not report the run as successful.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table  = $wpdb->prefix . 'shortsmith_jobs';
		$exists = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'failed'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $exists ) && false === $wpdb->query( "ALTER TABLE {$table} ADD COLUMN failed tinyint(1) NOT NULL DEFAULT 0" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			throw new \RuntimeException( "Could not add column failed to {$table}: {$wpdb->last_error}" );
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_jobs DROP COLUMN failed" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

<?php
/**
 * Migration 000012: a job stays in the table until it is finished, with the progress it needs to continue after its
 * process died. attempts = starts since the last progress (0 = waiting), drafts = JSON of the languages already written.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_jobs';
		foreach ( [ 'attempts' => 'int(11) NOT NULL DEFAULT 0', 'drafts' => 'longtext NULL' ] as $column => $type ) {
			$exists = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE '{$column}'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( empty( $exists ) && false === $wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$column} {$type}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				throw new \RuntimeException( "Could not add column {$column} to {$table}: {$wpdb->last_error}" );
			}
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_jobs DROP COLUMN attempts, DROP COLUMN drafts" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

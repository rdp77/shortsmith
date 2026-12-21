<?php
/**
 * Migration 000007: video description and tags from the YouTube Data API. Both give the AI extra
 * context besides the (often short) transcript. NULL = not fetched yet, '' = fetched but empty.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_videos';
		foreach ( [ 'description' => 'text NULL AFTER title', 'yt_tags' => 'text NULL AFTER description' ] as $column => $definition ) {
			$exists = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( empty( $exists ) && false === $wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				throw new \RuntimeException( "Gagal menambah kolom {$column} di {$table}: {$wpdb->last_error}" );
			}
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_videos DROP COLUMN description, DROP COLUMN yt_tags" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

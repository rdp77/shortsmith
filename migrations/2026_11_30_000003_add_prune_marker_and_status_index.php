<?php
/**
 * Migration 000003: penanda pembersihan data berat (payload_pruned_at) dan indeks status.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_videos';

		$col = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'payload_pruned_at' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $col ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN payload_pruned_at datetime NULL AFTER payload" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		$idx = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'status' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $idx ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD KEY status (status)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_videos';
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX status" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN payload_pruned_at" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

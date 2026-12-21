<?php
/**
 * Migration 000006: publish_at index (daily publish quota in Publisher::slot) and logs created_at index
 * (old log cleanup in Cleanup).
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$indexes = [
			$wpdb->prefix . 'shortsmith_videos' => 'publish_at',
			$wpdb->prefix . 'shortsmith_logs'   => 'created_at',
		];
		foreach ( $indexes as $table => $column ) {
			$idx = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( empty( $idx ) && false === $wpdb->query( "ALTER TABLE {$table} ADD KEY {$column} ({$column})" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				throw new \RuntimeException( "Gagal menambah indeks {$column} di {$table}: {$wpdb->last_error}" );
			}
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_videos DROP INDEX publish_at" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_logs DROP INDEX created_at" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

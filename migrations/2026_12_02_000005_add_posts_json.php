<?php
/**
 * Migration 000005: kolom posts_json (bahasa => ID post) agar satu video bisa punya artikel di banyak bahasa.
 * Kolom post_id_id dan post_id_en tetap dipertahankan dan disinkronkan untuk kompatibilitas.
 * Baris lama diisi dari kedua kolom tersebut.
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$table = $wpdb->prefix . 'shortsmith_videos';

		$exists = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'posts_json' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( empty( $exists ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN posts_json text NULL AFTER post_id_en" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		$rows = $wpdb->get_results( "SELECT id, post_id_id, post_id_en FROM {$table} WHERE posts_json IS NULL AND ( post_id_id > 0 OR post_id_en > 0 )", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( (array) $rows as $r ) {
			$map = [];
			if ( (int) $r['post_id_id'] > 0 ) {
				$map['id'] = (int) $r['post_id_id'];
			}
			if ( (int) $r['post_id_en'] > 0 ) {
				$map['en'] = (int) $r['post_id_en'];
			}
			$wpdb->update( $table, [ 'posts_json' => wp_json_encode( $map ) ], [ 'id' => (int) $r['id'] ] );
		}
	},
	'down' => static function (): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}shortsmith_videos DROP COLUMN posts_json" ); // phpcs:ignore WordPress.DB.PreparedSQL
	},
];

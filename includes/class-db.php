<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Db {
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'shortsmith_' . $name;
	}

	/**
	 * Updates a plugin table row + updated_at. DB failures are thrown so no status silently fails to save.
	 *
	 * @throws \RuntimeException Contains the MySQL error message.
	 */
	public static function update( string $name, array $data, array $where ): void {
		global $wpdb;
		$data['updated_at'] = self::now();
		if ( false === $wpdb->update( self::table( $name ), $data, $where ) ) {
			throw new \RuntimeException( "Could not save to table {$name}: " . ( $wpdb->last_error ?: 'unknown database error' ) );
		}
	}

	/** UTC time for log/created_at/updated_at columns. */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** One row of the videos table, or null. $columns is SQL, never input. */
	public static function video( string $video_id, string $columns = '*' ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT {$columns} FROM " . self::table( 'videos' ) . ' WHERE video_id = %s', $video_id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL
	}
}

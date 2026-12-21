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
			throw new \RuntimeException( "Gagal menyimpan ke tabel {$name}: " . ( $wpdb->last_error ?: 'error DB tidak diketahui' ) );
		}
	}

	/** UTC time for log/created_at/updated_at columns. */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Site local time (used by publish_at). */
	public static function local_now(): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d H:i:s' );
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Db {
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'shortsmith_' . $name;
	}

	/**
	 * Update baris tabel plugin + updated_at. Kegagalan DB dilempar supaya tidak ada status yang diam-diam tidak tersimpan.
	 *
	 * @throws \RuntimeException Berisi pesan error MySQL.
	 */
	public static function update( string $name, array $data, array $where ): void {
		global $wpdb;
		$data['updated_at'] = self::now();
		if ( false === $wpdb->update( self::table( $name ), $data, $where ) ) {
			throw new \RuntimeException( "Gagal menyimpan ke tabel {$name}: " . ( $wpdb->last_error ?: 'error DB tidak diketahui' ) );
		}
	}

	/** Waktu UTC untuk kolom log/created_at/updated_at. */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Waktu lokal situs (dipakai publish_at). */
	public static function local_now(): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d H:i:s' );
	}
}

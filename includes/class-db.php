<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Db {
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'shortsmith_' . $name;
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

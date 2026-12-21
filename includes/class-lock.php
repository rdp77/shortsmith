<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Kunci run di tabel options. INSERT IGNORE atomik di DB (add_option tidak, karena memakai
 * ON DUPLICATE KEY UPDATE), jadi dua cron yang terpicu bersamaan tidak bisa sama-sama lolos.
 * Nilai = timestamp detak terakhir. Pemegang memanggil touch() per video sehingga run panjang tidak
 * kehilangan kunci, sedangkan kunci milik proses yang mati dianggap basi setelah TTL.
 * Sengaja tidak memakai get_option() agar object cache tidak memberi nilai lama.
 */
class Lock {
	const NAME = 'shortsmith_lock';
	const TTL  = 2400; // 40 menit tanpa detak = proses pemegang dianggap mati.

	public static function acquire(): bool {
		global $wpdb;
		$now = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::NAME, $now ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			return true;
		}

		$beat = self::beat();
		if ( ! self::is_stale( $beat, $now ) ) {
			return false;
		}

		// Ambil alih kunci basi. Syarat nilai lama mencegah dua proses mengambil alih bersamaan.
		$taken = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::NAME, $beat ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $taken ) {
			Logger::warning( 'lock_stale', 'Kunci run lama basi (proses sebelumnya kemungkinan mati karena timeout atau fatal error) dan diambil alih.', '', [ 'detak_terakhir' => gmdate( 'c', $beat ) ] );
		}
		return $taken;
	}

	/** Perbarui detak supaya run panjang tidak dianggap mati. */
	public static function touch(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", time(), self::NAME ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function release(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => self::NAME ] );
	}

	/** Ada run yang masih hidup. */
	public static function held(): bool {
		return ! self::is_stale( self::beat(), time() );
	}

	/** Fungsi murni supaya mudah diuji. $beat 0 = tidak ada kunci. */
	public static function is_stale( int $beat, int $now ): bool {
		return $now - $beat >= self::TTL;
	}

	private static function beat(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::NAME ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}

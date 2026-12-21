<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Run lock in the options table. INSERT IGNORE is atomic in the DB (add_option is not, since it uses
 * ON DUPLICATE KEY UPDATE), so two crons fired at the same time cannot both get through.
 * Value = timestamp of the last heartbeat. The holder calls touch() per video so a long run does not
 * lose the lock, while a lock owned by a dead process is considered stale after the TTL.
 * Deliberately avoids get_option() so the object cache cannot return an old value.
 */
class Lock {
	const NAME = 'shortsmith_lock';
	const TTL  = 2400; // 40 minutes without a heartbeat = the holder process is considered dead.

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

		// Take over the stale lock. Matching the old value prevents two processes from taking over at once.
		$taken = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::NAME, $beat ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $taken ) {
			Logger::warning( 'lock_stale', 'Kunci run lama basi (proses sebelumnya kemungkinan mati karena timeout atau fatal error) dan diambil alih.', '', [ 'last_beat' => gmdate( 'c', $beat ) ] );
		}
		return $taken;
	}

	/** Refresh the heartbeat so a long run is not considered dead. */
	public static function touch(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", time(), self::NAME ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function release(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => self::NAME ] );
	}

	/** Whether a live run exists. */
	public static function held(): bool {
		return ! self::is_stale( self::beat(), time() );
	}

	/** Pure function so it is easy to test. $beat 0 = no lock. */
	public static function is_stale( int $beat, int $now ): bool {
		return $now - $beat >= self::TTL;
	}

	private static function beat(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::NAME ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Run lock in the options table. INSERT IGNORE is atomic in the DB (add_option is not, since it uses
 * ON DUPLICATE KEY UPDATE), so two crons fired at the same time cannot both get through.
 * Value = timestamp of the last heartbeat. The holder calls touch() per video and per HTTP request so a long
 * run does not lose the lock, while a lock owned by a dead process is considered stale after the TTL.
 * Deliberately avoids get_option() so the object cache cannot return an old value.
 */
class Lock {
	const NAME = 'shortsmith_lock';
	const TTL  = 600; // 10 minutes without a heartbeat = the holder process is considered dead. One HTTP request takes 3 minutes at most.

	/** Whether this process holds the lock, so other requests (connection tests) never keep a dead lock alive. */
	private static bool $mine = false;

	/** Heartbeat value this process wrote last. Another value in the database = another process took the lock over. */
	private static int $beat = 0;

	public static function acquire(): bool {
		global $wpdb;
		$now = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::NAME, $now ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			self::$mine = true;
			self::$beat = $now;
			return true;
		}

		$beat = self::beat();
		if ( ! self::is_stale( $beat, $now ) ) {
			return false;
		}

		// Take over the stale lock. Matching the old value prevents two processes from taking over at once.
		$taken = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::NAME, $beat ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $taken ) {
			Logger::warning( 'lock_stale', 'The previous run lock was stale (that process probably died from a timeout or fatal error) and was taken over.', '', [ 'last_beat' => gmdate( 'c', $beat ) ] );
		}
		self::$mine = $taken;
		self::$beat = $now;
		return $taken;
	}

	/** Refresh the heartbeat so a long run is not considered dead. */
	public static function touch(): void {
		$now = time();
		if ( ! self::$mine || $now === self::$beat ) {
			return;
		}
		global $wpdb;
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::NAME, self::$beat ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $updated ) {
			self::$beat = $now;
		} elseif ( 0 === $updated ) {
			self::$mine = false;
			Logger::warning( 'lock_lost', 'This run was silent for so long that another process took over its lock.' );
		}
	}

	/** Never removes the lock of a process that took over. */
	public static function release(): void {
		if ( ! self::$mine ) {
			return;
		}
		self::$mine = false;
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => self::NAME, 'option_value' => (string) self::$beat ] );
	}

	/** Whether this process runs a job right now. */
	public static function mine(): bool {
		return self::$mine;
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

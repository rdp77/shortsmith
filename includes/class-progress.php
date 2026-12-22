<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** State of the current or last run, read by the admin page (polling) to show progress. */
class Progress {
	const OPTION = 'shortsmith_progress';

	/** State to read. "running" follows the run lock (single source of truth), not just the stored value. */
	public static function get(): array {
		$p = self::stored();
		if ( $p['running'] && ! Lock::held() ) {
			// The process died before it could call finish().
			$p = [ 'running' => false, 'message' => 'Job terakhir terhenti di tengah jalan (proses PHP mati). Klik "Proses sekarang" untuk melanjutkan video yang tersisa.' ] + $p;
		}
		return $p;
	}

	private static function stored(): array {
		return array_merge(
			[
				'running'   => false,
				'dry'       => false,
				'only'      => '',
				'started'   => 0,
				'finished'  => 0,
				'ok'        => true,
				'message'   => '',
				'processed' => 0,
				'total'     => 0,
				'stats'     => [],
				'log_from'  => 0,
			],
			(array) get_option( self::OPTION, [] )
		);
	}

	public static function start( bool $dry, string $only ): void {
		global $wpdb;
		$max = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . Db::table( 'logs' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		update_option(
			self::OPTION,
			[
				'running'   => true,
				'dry'       => $dry,
				'only'      => $only,
				'started'   => time(),
				'finished'  => 0,
				'ok'        => true,
				'message'   => 'Memulai...',
				'processed' => 0,
				'total'     => 0,
				'stats'     => [],
				'log_from'  => $max,
			],
			false
		);
	}

	public static function merge( array $data ): void {
		update_option( self::OPTION, array_merge( self::stored(), $data ), false );
	}

	public static function finish( array $stats, bool $ok ): void {
		self::merge(
			[
				'running'  => false,
				'finished' => time(),
				'ok'       => $ok,
				'stats'    => $stats,
				'message'  => $ok ? 'Selesai.' : 'Selesai dengan error. Lihat log.',
			]
		);
	}
}

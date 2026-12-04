<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Status run yang sedang atau terakhir berjalan, dibaca halaman admin (polling) untuk menampilkan progres. */
class Progress {
	const OPTION = 'shortsmith_progress';
	const STALE  = 2400; // 40 menit: anggap run macet/mati.

	public static function get(): array {
		$p = array_merge(
			[
				'running'   => false,
				'queued'    => 0,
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
		if ( $p['running'] && time() - (int) $p['started'] > self::STALE ) {
			$p['running'] = false;
		}
		return $p;
	}

	/** Permintaan run sudah dijadwalkan tapi belum diambil cron. */
	public static function queue( bool $dry ): void {
		self::merge( [ 'queued' => time(), 'dry' => $dry, 'message' => 'Menunggu cron mengambil job...' ] );
	}

	public static function start( bool $dry, string $only ): void {
		global $wpdb;
		$max = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . Db::table( 'logs' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		update_option(
			self::OPTION,
			[
				'running'   => true,
				'queued'    => 0,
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
		update_option( self::OPTION, array_merge( self::get(), $data ), false );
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

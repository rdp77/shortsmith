<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Penjadwalan memakai WP-Cron (single event yang dijadwalkan ulang setelah tiap run, supaya
 * perubahan hari/jam di setting langsung berlaku). Disarankan: DISABLE_WP_CRON + cron server tiap 5 menit.
 */
class Scheduler {
	const HOOK_RUN     = 'shortsmith_run';
	const HOOK_NOW     = 'shortsmith_run_now';
	const HOOK_CLEANUP = 'shortsmith_cleanup';
	const HOOK_COMPLETE = 'shortsmith_complete';

	public static function boot(): void {
		add_action( self::HOOK_RUN, [ self::class, 'handle_run' ] );
		add_action( self::HOOK_NOW, [ self::class, 'handle_now' ], 10, 3 );
		add_action( self::HOOK_CLEANUP, [ Cleanup::class, 'run' ] );
		add_action( self::HOOK_COMPLETE, [ self::class, 'handle_complete' ], 10, 2 );
		add_action( 'init', [ self::class, 'ensure' ] );
	}

	/** Timestamp run berikutnya (mingguan). Fungsi murni supaya mudah diuji. */
	public static function next_run_timestamp( \DateTimeImmutable $now, int $day_of_week, int $hour ): int {
		$target = $now->setTime( $hour, 0, 0 );
		$diff   = ( $day_of_week - (int) $now->format( 'w' ) + 7 ) % 7;
		$target = $target->modify( "+{$diff} days" );
		if ( $target <= $now ) {
			$target = $target->modify( '+7 days' );
		}
		return $target->getTimestamp();
	}

	public static function ensure(): void {
		if ( Settings::get( 'enabled' ) && ! wp_next_scheduled( self::HOOK_RUN ) ) {
			$ts = self::next_run_timestamp( new \DateTimeImmutable( 'now', wp_timezone() ), (int) Settings::get( 'schedule_day' ), (int) Settings::get( 'schedule_hour' ) );
			wp_schedule_single_event( $ts, self::HOOK_RUN );
		}
		if ( ! wp_next_scheduled( self::HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + 600, 'daily', self::HOOK_CLEANUP );
		}
	}

	public static function reschedule(): void {
		wp_clear_scheduled_hook( self::HOOK_RUN );
		self::ensure();
	}

	public static function handle_run(): void {
		try {
			( new Pipeline() )->run();
		} finally {
			self::reschedule();
		}
	}

	public static function handle_now( $dry = 0, $video_id = '', $mode = '' ): void {
		( new Pipeline() )->run( (bool) $dry, (string) $video_id, self::mode_to_ai( (string) $mode ) );
	}

	public static function handle_complete( $video_id = '', $langs = '' ): void {
		( new Pipeline() )->run_complete( (string) $video_id, Languages::parse( (string) $langs ) );
	}

	/** Lengkapi bahasa yang belum ada (satu video, atau semua jika $video_id kosong). */
	public static function run_complete_async( string $video_id = '', array $langs = [] ): void {
		wp_schedule_single_event( time() + 2, self::HOOK_COMPLETE, [ $video_id, implode( ',', $langs ) ] );
		spawn_cron();
	}

	/** 'ai' => true, 'plain' => false, lainnya => null (ikuti pengaturan). */
	public static function mode_to_ai( string $mode ): ?bool {
		return 'ai' === $mode ? true : ( 'plain' === $mode ? false : null );
	}

	/** Jalankan secepatnya di background (dipakai tombol admin). */
	public static function run_async( bool $dry = false, string $video_id = '', string $mode = '' ): void {
		wp_schedule_single_event( time() + 2, self::HOOK_NOW, [ $dry ? 1 : 0, $video_id, $mode ] );
		spawn_cron();
	}

	public static function next_run(): ?int {
		$ts = wp_next_scheduled( self::HOOK_RUN );
		return $ts ? (int) $ts : null;
	}
}

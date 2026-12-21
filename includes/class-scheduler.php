<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduling via WP-Cron (a single event rescheduled after each run, so day/hour changes
 * in settings apply immediately). Recommended: DISABLE_WP_CRON + a server cron every 5 minutes.
 */
class Scheduler {
	const HOOK_RUN     = 'shortsmith_run';
	const HOOK_NOW     = 'shortsmith_run_now';
	const HOOK_CLEANUP = 'shortsmith_cleanup';
	const HOOK_COMPLETE = 'shortsmith_complete';
	const HOOK_REFRESH  = 'shortsmith_refresh';

	public static function boot(): void {
		add_action( self::HOOK_RUN, [ self::class, 'handle_run' ] );
		add_action( self::HOOK_NOW, [ self::class, 'handle_now' ], 10, 5 );
		add_action( self::HOOK_CLEANUP, [ Cleanup::class, 'run' ] );
		add_action( self::HOOK_COMPLETE, [ self::class, 'handle_complete' ], 10, 2 );
		add_action( self::HOOK_REFRESH, [ self::class, 'handle_refresh' ] );
		add_action( 'init', [ self::class, 'ensure' ] );
	}

	/** Timestamp of the next (weekly) run. Pure function so it is easy to test. */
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

	/** $limit and $since are set when a run continues its queue in a new request (see Pipeline::REQUEST_BUDGET). */
	public static function handle_now( $dry = 0, $video_id = '', $mode = '', $limit = 0, $since = '' ): void {
		( new Pipeline() )->run( (bool) $dry, (string) $video_id, self::mode_to_ai( (string) $mode ), (int) $limit, (string) $since );
	}

	public static function handle_refresh( $video_id = '' ): void {
		( new Pipeline() )->run_refresh( (string) $video_id );
	}

	/** Rewrite articles made with an older prompt (one video, or the oldest outdated ones if $video_id is empty). */
	public static function run_refresh_async( string $video_id = '' ): void {
		wp_schedule_single_event( time() + 2, self::HOOK_REFRESH, [ $video_id ] );
		spawn_cron();
	}

	public static function handle_complete( $video_id = '', $langs = '' ): void {
		( new Pipeline() )->run_complete( (string) $video_id, Languages::parse( (string) $langs ) );
	}

	/** Complete missing languages (one video, or all if $video_id is empty). */
	public static function run_complete_async( string $video_id = '', array $langs = [] ): void {
		wp_schedule_single_event( time() + 2, self::HOOK_COMPLETE, [ $video_id, implode( ',', $langs ) ] );
		spawn_cron();
	}

	/** 'ai' => true, 'plain' => false, anything else => null (follow settings). */
	public static function mode_to_ai( string $mode ): ?bool {
		return 'ai' === $mode ? true : ( 'plain' === $mode ? false : null );
	}

	/** Inverse of mode_to_ai(). */
	public static function ai_to_mode( ?bool $ai ): string {
		return null === $ai ? '' : ( $ai ? 'ai' : 'plain' );
	}

	/** Run as soon as possible in the background (admin buttons, and queue continuations). */
	public static function run_async( bool $dry = false, string $video_id = '', string $mode = '', int $limit = 0, string $since = '' ): void {
		wp_schedule_single_event( time() + 2, self::HOOK_NOW, [ $dry ? 1 : 0, $video_id, $mode, $limit, $since ] );
		spawn_cron();
	}

	public static function next_run(): ?int {
		$ts = wp_next_scheduled( self::HOOK_RUN );
		return $ts ? (int) $ts : null;
	}
}

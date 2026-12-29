<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduling via WP-Cron (a single event rescheduled after each run, so day/hour changes
 * in settings apply immediately). Recommended: DISABLE_WP_CRON + a server cron every 5 minutes.
 */
class Scheduler {
	const HOOK_RUN     = 'shortsmith_run';
	const HOOK_NOW     = 'shortsmith_run_now'; // Works through the waiting jobs (see Jobs).
	const HOOK_WATCH   = 'shortsmith_watch'; // Wakes the queue after a worker died.
	const HOOK_CLEANUP = 'shortsmith_cleanup';
	const HOOK_RETRY   = 'shortsmith_retry'; // One video, or its missing languages, that hit a rate limit.

	/** 4 retries, 6 hours apart, cover a daily quota. After that the video waits for the weekly run. */
	const RETRY_HOURS = 6;
	const MAX_RETRIES = 4;

	/** Seconds of work per request. WordPress starts at most one cron request per minute, so a shorter request goes on with the next job itself. */
	const WORK_SECONDS = 60;

	public static function boot(): void {
		add_action( self::HOOK_RUN, [ self::class, 'handle_run' ] );
		add_action( self::HOOK_NOW, [ self::class, 'work' ], 10, 0 );
		add_action( self::HOOK_WATCH, [ self::class, 'work' ], 10, 0 );
		add_action( self::HOOK_CLEANUP, [ Cleanup::class, 'run' ] );
		add_action( self::HOOK_RETRY, [ self::class, 'handle_retry' ] );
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
		// Restarts the queue when the worker died or its cron event was lost.
		if ( ( is_admin() || wp_doing_cron() ) && Jobs::count() && ! Lock::held() ) {
			self::kick();
		}
	}

	public static function reschedule(): void {
		wp_clear_scheduled_hook( self::HOOK_RUN );
		self::ensure();
	}

	public static function handle_run(): void {
		try {
			Jobs::add( [ 'kind' => 'run' ] ); // Through the queue, so a busy moment delays the weekly run instead of skipping it.
			self::work();
		} finally {
			self::reschedule();
		}
	}

	/** Plans another try for a video that hit a rate limit. @return bool false when it already had all its retries. */
	public static function retry_later( string $video_id ): bool {
		if ( wp_next_scheduled( self::HOOK_RETRY, [ $video_id ] ) ) {
			return true;
		}
		$counter = 'shortsmith_retry_' . $video_id;
		$tries   = (int) get_transient( $counter );
		if ( $tries >= self::MAX_RETRIES ) {
			return false;
		}
		set_transient( $counter, $tries + 1, 2 * DAY_IN_SECONDS );
		return true === wp_schedule_single_event( time() + self::RETRY_HOURS * HOUR_IN_SECONDS, self::HOOK_RETRY, [ $video_id ] );
	}

	public static function handle_retry( $video_id ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, ai_mode, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', (string) $video_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$job = [ 'video_id' => (string) $video_id ];
		if ( $row && 'failed' === $row['status'] ) {
			$job += [ 'kind' => 'run', 'mode' => (string) $row['ai_mode'] ];
		} elseif ( $row && in_array( $row['status'], Post_Sync::SYNCED, true ) && Languages::missing( Languages::targets(), Languages::posts_map( $row ) ) ) {
			$job += [ 'kind' => 'complete' ]; // The article exists, but a translation hit the limit.
		} else {
			return; // Finished or skipped by hand in the meantime.
		}
		Jobs::add( $job );
		self::work();
	}

	/** Runs waiting jobs one at a time. The rest continues in a new request. */
	public static function work(): void {
		self::watch();
		do {
			$job = Lock::held() ? null : Jobs::next();
			if ( ! $job || ! self::perform( $job ) ) {
				return;
			}
		} while ( ! self::out_of_time() );
		if ( Jobs::count() && ! Lock::held() ) {
			self::kick();
		}
	}

	/** php-fpm or a proxy kills long requests, so the rest of the work moves to a new one. WP-CLI has no such limit. */
	public static function out_of_time(): bool {
		return ! ( defined( 'WP_CLI' ) && WP_CLI ) && time() - (int) ( $_SERVER['REQUEST_TIME'] ?? 0 ) >= self::WORK_SECONDS;
	}

	/** A worker that gets killed cannot start its successor, so this event does it once the dead lock is stale. */
	private static function watch(): void {
		wp_clear_scheduled_hook( self::HOOK_WATCH );
		if ( Jobs::next() ) {
			wp_schedule_single_event( time() + Lock::TTL + 30, self::HOOK_WATCH );
		}
	}

	/** @return bool false when the job did not start because another run holds the lock. */
	private static function perform( array $job ): bool {
		$pipeline = new Pipeline( (int) $job['id'] );
		$vid      = (string) $job['video_id'];
		switch ( $job['kind'] ) {
			case 'fetch':
				$pipeline->fetch( (string) $job['since'] );
				break;
			case 'complete':
				$pipeline->run_complete( $vid, Languages::parse( (string) $job['langs'] ), (int) $job['video_limit'] );
				break;
			case 'refresh':
				$pipeline->run_refresh( $vid, (int) $job['video_limit'] );
				break;
			default:
				$pipeline->run( (bool) $job['dry'], $vid, self::mode_to_ai( (string) $job['mode'] ), (int) $job['video_limit'], (string) $job['since'] );
		}
		return $pipeline->started;
	}

	/** Starts the worker in the background as soon as possible. */
	public static function kick(): void {
		if ( ! wp_next_scheduled( self::HOOK_NOW ) ) {
			wp_schedule_single_event( time(), self::HOOK_NOW );
		}
		spawn_cron();
	}

	/** 'ai' => true, 'plain' => false, anything else => null (follow settings). */
	public static function mode_to_ai( string $mode ): ?bool {
		return 'ai' === $mode ? true : ( 'plain' === $mode ? false : null );
	}

	public static function next_run(): ?int {
		$ts = wp_next_scheduled( self::HOOK_RUN );
		return $ts ? (int) $ts : null;
	}
}

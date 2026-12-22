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
	const HOOK_CLEANUP = 'shortsmith_cleanup';

	/** WordPress starts at most one cron request per minute, so a shorter request goes on with the next job itself. */
	const WORK_SECONDS = 60;

	public static function boot(): void {
		add_action( self::HOOK_RUN, [ self::class, 'handle_run' ] );
		add_action( self::HOOK_NOW, [ self::class, 'work' ], 10, 0 );
		add_action( self::HOOK_CLEANUP, [ Cleanup::class, 'run' ] );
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

	/** Runs waiting jobs one at a time. The rest continues in a new request. */
	public static function work(): void {
		$began = time();
		while ( ! Lock::held() && time() - $began < self::WORK_SECONDS ) {
			$job = Jobs::claim();
			if ( ! $job ) {
				return;
			}
			if ( ! self::perform( $job ) ) {
				Jobs::restore( $job ); // Another process took the lock first.
				return;
			}
		}
		if ( Jobs::count() && ! Lock::held() ) {
			self::kick();
		}
	}

	/** @return bool false when the job did not start because another run holds the lock. */
	private static function perform( array $job ): bool {
		$pipeline = new Pipeline();
		$vid      = (string) $job['video_id'];
		switch ( $job['kind'] ) {
			case 'fetch':
				$since = '';
				do {
					$res   = $pipeline->fetch( $since );
					$since = $res['since'];
				} while ( ! $res['done'] );
				break;
			case 'complete':
				$pipeline->run_complete( $vid, Languages::parse( (string) $job['langs'] ) );
				break;
			case 'refresh':
				$pipeline->run_refresh( $vid );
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

	/** Inverse of mode_to_ai(). */
	public static function ai_to_mode( ?bool $ai ): string {
		return null === $ai ? '' : ( $ai ? 'ai' : 'plain' );
	}

	public static function next_run(): ?int {
		$ts = wp_next_scheduled( self::HOOK_RUN );
		return $ts ? (int) $ts : null;
	}
}

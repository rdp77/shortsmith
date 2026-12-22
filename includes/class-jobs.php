<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Waiting jobs, oldest first. Only heavy work belongs here (AI, or many API calls); quick actions such as
 * marking a video or pulling an article to draft run directly in their own request.
 * The worker is Scheduler::work().
 */
class Jobs {
	const DEFAULTS = [ 'kind' => 'run', 'video_id' => '', 'mode' => '', 'dry' => 0, 'langs' => '', 'video_limit' => 0, 'since' => '' ];

	/**
	 * @param array $job Keys of DEFAULTS; kind: run | fetch | complete | refresh.
	 * @return bool false when the same job is already waiting.
	 * @throws \RuntimeException When the job cannot be stored.
	 */
	public static function add( array $job ): bool {
		global $wpdb;
		$job   = array_merge( self::DEFAULTS, $job );
		$t     = Db::table( 'jobs' );
		$known = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE kind = %s AND video_id = %s AND mode = %s AND dry = %d AND langs = %s AND since = %s LIMIT 1", $job['kind'], $job['video_id'], $job['mode'], $job['dry'], $job['langs'], $job['since'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $known ) {
			return false;
		}
		self::insert( $job + [ 'created_at' => Db::now() ] );
		return true;
	}

	/** Takes the oldest job off the list. Only the process whose DELETE removed the row gets it. */
	public static function claim(): ?array {
		global $wpdb;
		$t = Db::table( 'jobs' );
		while ( $job = $wpdb->get_row( "SELECT * FROM {$t} ORDER BY id ASC LIMIT 1", ARRAY_A ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			if ( self::remove( (int) $job['id'] ) ) {
				return $job;
			}
			if ( $wpdb->last_error ) {
				return null;
			}
		}
		return null;
	}

	/** Puts a claimed job back in its old position (same ID). */
	public static function restore( array $job ): void {
		self::insert( $job );
	}

	public static function remove( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( Db::table( 'jobs' ), [ 'id' => $id ] );
	}

	public static function remove_video( string $video_id ): void {
		global $wpdb;
		$wpdb->delete( Db::table( 'jobs' ), [ 'video_id' => $video_id ] );
	}

	public static function has_video( string $video_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'jobs' ) . ' WHERE video_id = %s LIMIT 1', $video_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::table( 'jobs' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** @return array<int,array> every waiting job with the video title, oldest first. */
	public static function waiting(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT j.*, v.title FROM ' . Db::table( 'jobs' ) . ' j LEFT JOIN ' . Db::table( 'videos' ) . " v ON v.video_id = j.video_id AND j.video_id <> '' ORDER BY j.id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Text for the admin. Pure function. */
	public static function label( array $job ): string {
		$one = '' !== $job['video_id'];
		if ( 'fetch' === $job['kind'] ) {
			return 'Fetch YouTube data';
		}
		if ( 'refresh' === $job['kind'] ) {
			$label = $one ? 'Update article' : 'Update old articles';
		} elseif ( 'complete' === $job['kind'] ) {
			$label = 'Complete languages' . ( '' !== $job['langs'] ? ' (' . strtoupper( $job['langs'] ) . ')' : '' );
		} elseif ( $job['dry'] ) {
			$label = 'Dry-run';
		} elseif ( $one ) {
			$label = 'plain' === $job['mode'] ? 'Create article without AI' : 'Create article';
		} else {
			$label = '' !== $job['since'] ? 'Process videos (continued)' : 'Process videos';
		}
		return $label . ( $one ? ': ' . ( ( $job['title'] ?? '' ) ?: $job['video_id'] ) : '' );
	}

	private static function insert( array $row ): void {
		global $wpdb;
		if ( false === $wpdb->insert( Db::table( 'jobs' ), $row ) ) {
			throw new \RuntimeException( 'Could not add the job to the queue: ' . ( $wpdb->last_error ?: 'unknown database error' ) );
		}
	}
}

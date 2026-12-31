<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Keeps the video list up to date: finds new uploads and tells Shorts from regular videos. */
class Discovery {
	/**
	 * Find new videos, store them as pending rows (Shorts) or skipped (not Shorts).
	 * Source: the latest uploads of every channel in the settings.
	 *
	 * @param array<string,int> $stats    Counts: new_shorts, not_shorts, failed_channels.
	 * @param int               $deadline Stop after this time; the videos left are found again by the next call.
	 * @param bool              $done     Set to false when the deadline stopped the work.
	 */
	public function find_new( array &$stats, int $deadline = PHP_INT_MAX, bool &$done = true ): bool {
		$s = Settings::all();

		$channels = Youtube::channels();
		if ( ! $channels || '' === $s['youtube_api_key'] ) {
			Logger::error( 'config_missing', 'The channel or YouTube API key is not set in the settings.' );
			return false;
		}

		$feed   = []; // Keyed by video ID, so a channel listed twice (ID and handle) is harmless.
		$failed = 0;
		foreach ( $channels as $channel ) {
			try {
				$feed += array_column( Youtube::fetch_channel( $channel, (string) $s['youtube_api_key'] ), null, 'video_id' );
			} catch ( \Throwable $e ) {
				$stats['failed_channels'] = ++$failed; // One broken channel must not stop the others.
				Logger::error( 'feed_failed', "Could not fetch the video list of channel {$channel}: " . $e->getMessage(), '', Logger::exception_context( $e, [ 'channel' => $channel ] ) );
			}
		}
		if ( count( $channels ) === $failed ) {
			return false;
		}

		$fresh = ( new Duplicate_Detector() )->unseen( array_column( $feed, 'video_id' ) );
		$new   = array_values( array_filter( $feed, fn( $v ) => in_array( $v['video_id'], $fresh, true ) ) );
		if ( ! $new ) {
			Logger::info( 'no_new_videos', 'No new videos.' );
			return true;
		}

		// Listing many channels can use up the budget. Always leave time to store some videos, or the caller would repeat forever.
		$deadline = max( $deadline, time() + 10 );
		$details  = [];
		foreach ( $new as $i => $v ) {
			if ( time() >= $deadline ) {
				$done = false;
				break;
			}
			if ( 0 === $i % 50 ) { // One API call per 50 videos, only for the ones this call gets to.
				$ids = array_column( array_slice( $new, $i, 50 ), 'video_id' );
				try {
					$details = Youtube::fetch_details( $ids, (string) $s['youtube_api_key'] );
				} catch ( \Throwable $e ) {
					Logger::error( 'youtube_api_failed', 'YouTube Data API failed: ' . $e->getMessage(), '', Logger::exception_context( $e, [ 'video_ids' => $ids ] ) );
					return false;
				}
			}
			$id  = $v['video_id'];
			$det = $details[ $id ] ?? null;
			if ( ! $det ) {
				Logger::warning( 'details_missing', 'Video details are not available (private or deleted), skipped.', $id );
				continue;
			}

			$kind = $this->store_video( $v, $det );
			if ( '' !== $kind ) {
				$stats[ $kind ] = ( $stats[ $kind ] ?? 0 ) + 1;
			}
		}
		return true;
	}

	/**
	 * Adds a new video: "pending" for a Short, "skipped" for anything else.
	 *
	 * @param array $v   Entry of the upload list.
	 * @param array $det Its details, see Youtube::fetch_details().
	 * @return string new_shorts | not_shorts, or '' when it could not be saved.
	 */
	private function store_video( array $v, array $det ): string {
		global $wpdb;
		$id       = $v['video_id'];
		$probe    = Youtube::probe_short( $id, $det['duration'] );
		$is_short = $probe ?? Youtube::looks_short( $det );
		$title    = '' !== $det['title'] ? $det['title'] : $v['title'];

		$saved = $wpdb->insert(
			Db::table( 'videos' ),
			[
				'video_id'          => $id,
				'title'             => $title,
				'description'       => $det['description'],
				'yt_tags'           => $det['tags'],
				'published_at'      => $v['published'],
				'duration_seconds'  => $det['duration'],
				'is_short'          => null === $probe ? null : (int) $probe, // NULL is rechecked in the next run.
				'status'            => $is_short ? 'pending' : 'skipped',
				'error'             => $is_short ? null : "Not a Short (duration {$det['duration']} seconds).",
				'remote_title_hash' => sha1( $title ),
				'created_at'        => Db::now(),
				'updated_at'        => Db::now(),
			]
		);
		if ( false === $saved ) {
			Logger::error( 'video_insert_failed', 'The new video could not be saved to the database. It will be retried in the next run.', $id, [ 'db_error' => $wpdb->last_error, 'title' => $title ] );
			return '';
		}
		Logger::info( $is_short ? 'video_found' : 'video_skipped', $is_short ? 'New Short found.' : "Skipped: not a Short (duration {$det['duration']} seconds).", $id );
		return $is_short ? 'new_shorts' : 'not_shorts';
	}

	/**
	 * Confirm videos whose type was only guessed (stored before v0.8.1, or YouTube gave no answer) and move them to
	 * the right status. Videos that already have an article or a dry-run result are left alone.
	 *
	 * @param array<string,int> $stats    Count: corrected.
	 * @param string            $since    Rows touched after this time (UTC) were already tried and are not picked up again.
	 * @param int               $deadline Stop after this time.
	 * @return bool false when rows are left for the next call.
	 */
	public function recheck( array &$stats, string $since, int $deadline = PHP_INT_MAX ): bool {
		global $wpdb;
		$limit = 50;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, video_id, status, duration_seconds FROM ' . Db::table( 'videos' ) . " WHERE is_short IS NULL AND status IN ('pending','failed','needs_transcript','skipped') AND updated_at <= %s ORDER BY published_at ASC, id ASC LIMIT %d", $since, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $row ) {
			if ( time() >= $deadline ) {
				return false;
			}
			$duration = (int) $row['duration_seconds'];
			$is_short = Youtube::probe_short( (string) $row['video_id'], $duration );
			if ( null === $is_short ) {
				Db::update( 'videos', [], [ 'id' => (int) $row['id'] ] ); // Only updated_at, so this call series does not try it again.
				continue;
			}
			$data = [ 'is_short' => (int) $is_short ];
			if ( $is_short === ( 'skipped' === $row['status'] ) ) { // The stored status contradicts YouTube.
				$data += [ 'status' => $is_short ? 'pending' : 'skipped', 'error' => $is_short ? null : "Not a Short (duration {$duration} seconds)." ];
				$stats['corrected'] = ( $stats['corrected'] ?? 0 ) + 1;
				Logger::info( 'type_corrected', $is_short ? 'This is a Short after all, added to the queue.' : 'This is not a Short after all, skipped.', (string) $row['video_id'] );
			}
			Db::update( 'videos', $data, [ 'id' => (int) $row['id'] ] );
		}
		return count( $rows ) < $limit;
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the video status equal to the real status of its articles. Posts also change outside the plugin:
 * published by hand in the editor, moved to the trash, or published by WordPress at the scheduled time.
 */
class Post_Sync {
	/** Only these statuses describe articles. The others (processing, skipped, ...) belong to the pipeline. */
	const SYNCED = [ 'published', 'scheduled', 'drafted' ];

	public static function boot(): void {
		add_action( 'transition_post_status', [ self::class, 'on_transition' ], 10, 3 );
	}

	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status || ! $post instanceof \WP_Post ) {
			return;
		}
		$vid = (string) get_post_meta( $post->ID, '_shortsmith_video_id', true );
		if ( '' === $vid ) {
			return;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, video_id, status, publish_at, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return;
		}
		try {
			self::sync( $row );
		} catch ( \Throwable $e ) { // Saving a post must never fail because of the video list.
			Logger::error( 'status_sync_failed', 'Status video gagal disamakan dengan artikelnya: ' . $e->getMessage(), $vid, Logger::exception_context( $e ) );
		}
	}

	/** Corrects every video whose stored status no longer matches its articles. */
	public static function sync_all(): void {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT id, video_id, status, publish_at, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . " WHERE status IN ('published','scheduled','drafted')", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $row ) {
			self::sync( $row );
		}
	}

	private static function sync( array $row ): void {
		$posts = Languages::posts_map( $row );
		if ( ! $posts || ! in_array( $row['status'], self::SYNCED, true ) ) {
			return;
		}
		$by_status = [];
		foreach ( $posts as $pid ) {
			$by_status[ (string) get_post_status( $pid ) ][] = $pid;
		}
		$status = self::video_status( array_keys( $by_status ) );
		if ( $status === $row['status'] ) {
			return;
		}

		// publish_at counts toward the daily publish limit, so it follows the article and is empty for a draft.
		$source = $by_status['publish'][0] ?? $by_status['future'][0] ?? 0;
		$date   = $source ? (string) get_post_field( 'post_date', $source ) : '';
		Db::update( 'videos', [ 'status' => $status, 'publish_at' => '' !== $date ? $date : null ], [ 'id' => (int) $row['id'] ] );
		Logger::info( 'status_synced', 'Status video mengikuti artikelnya di WordPress: ' . Admin::STATUS[ $status ][0] . '.', (string) $row['video_id'] );
	}

	/**
	 * One live language makes the video "published"; the badge of each language shows the details. Pure function.
	 *
	 * @param string[] $post_statuses WordPress statuses of the video's articles.
	 */
	public static function video_status( array $post_statuses ): string {
		if ( in_array( 'publish', $post_statuses, true ) ) {
			return 'published';
		}
		return in_array( 'future', $post_statuses, true ) ? 'scheduled' : 'drafted';
	}
}

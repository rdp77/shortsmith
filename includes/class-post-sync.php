<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the video status equal to the real status of its articles. Posts also change outside the plugin:
 * published by hand in the editor, moved to the trash, deleted, or published by WordPress at the scheduled time.
 */
class Post_Sync {
	/** Only these statuses describe articles. The others (processing, skipped, ...) belong to the pipeline. */
	const SYNCED = [ 'published', 'scheduled', 'drafted' ];

	const COLUMNS = 'id, video_id, status, publish_at, posts_json, post_id_id, post_id_en';

	public static function boot(): void {
		add_action( 'transition_post_status', [ self::class, 'on_transition' ], 10, 3 );
		add_action( 'before_delete_post', [ self::class, 'on_delete' ] );
	}

	/** Also runs when the status stays the same: a scheduled article can get a new date. */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( $post instanceof \WP_Post ) {
			self::sync_post( $post->ID );
		}
	}

	/** Runs before the deletion, because the video ID is gone from the post meta afterwards. */
	public static function on_delete( $post_id ): void {
		self::sync_post( (int) $post_id, true );
	}

	private static function sync_post( int $post_id, bool $deleting = false ): void {
		$vid = (string) get_post_meta( $post_id, '_shortsmith_video_id', true );
		if ( '' === $vid ) {
			return;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return;
		}
		try {
			self::sync( $row, $deleting ? $post_id : 0 );
		} catch ( \Throwable $e ) { // Saving a post must never fail because of the video list.
			Logger::error( 'status_sync_failed', 'The video status could not be synced with its articles: ' . $e->getMessage(), $vid, Logger::exception_context( $e ) );
		}
	}

	/** Corrects every video whose stored articles or status no longer match WordPress. */
	public static function sync_all(): void {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT ' . self::COLUMNS . ' FROM ' . Db::table( 'videos' ) . " WHERE status IN ('published','scheduled','drafted','skipped')", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $row ) {
			self::sync( $row );
		}
	}

	/** @param int $deleting Post that is about to be deleted (0 = none). */
	private static function sync( array $row, int $deleting = 0 ): void {
		$posts = Languages::posts_map( $row );
		if ( ! $posts ) {
			return;
		}
		$left = array_filter( $posts, static fn( $pid ) => $pid !== $deleting && false !== get_post_status( $pid ) );
		$data = [];
		if ( $left !== $posts ) { // Forget deleted articles, so the language can be created again.
			$data = Languages::db_columns( $left ) + ( $left ? [] : [ 'model' => '', 'prompt_version' => '' ] );
		}

		[ $status, $date ] = self::state( $left );
		$changed           = in_array( $row['status'], self::SYNCED, true ) && $status !== $row['status'];
		if ( $changed || ( 'scheduled' === $row['status'] && $date !== $row['publish_at'] ) ) {
			$data += [ 'status' => $status, 'publish_at' => $date ];
		}
		if ( ! $data ) {
			return;
		}
		Db::update( 'videos', $data, [ 'id' => (int) $row['id'] ] );
		if ( $changed ) {
			Logger::info( 'status_synced', 'Video status synced with its articles in WordPress: ' . Admin::STATUS[ $status ][0] . '.', (string) $row['video_id'] );
		}
	}

	/**
	 * Articles that exist in WordPress but not in the video row: the process died right after creating them.
	 * Without this, the retry would write and publish a second article for the same video.
	 *
	 * @return string|null New video status, or null when there is nothing to adopt.
	 */
	public static function adopt( array $row ): ?string {
		$found = get_posts(
			[
				'post_type'        => 'post',
				'post_status'      => 'any', // Without the trash.
				'meta_key'         => '_shortsmith_video_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => (string) $row['video_id'], // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page'   => 20,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			]
		);
		$posts = [];
		foreach ( $found as $post ) {
			// The shortcode has the ISO code. The meta has the Polylang slug, which can differ.
			$lang = preg_match( '/\[shortsmith_video[^\]]* lang="([a-z]{2,3})"/', $post->post_content, $m ) ? $m[1] : substr( (string) get_post_meta( $post->ID, '_shortsmith_lang', true ), 0, 2 );
			if ( '' !== $lang && ! isset( $posts[ $lang ] ) ) {
				$posts[ $lang ] = (int) $post->ID;
			}
		}
		if ( ! $posts ) {
			return null;
		}
		[ $status, $date ] = self::state( $posts );
		Db::update( 'videos', [ 'status' => $status, 'publish_at' => $date, 'error' => null ] + Languages::db_columns( $posts ), [ 'id' => (int) $row['id'] ] );
		Logger::warning( 'articles_adopted', 'The articles for this video already exist in WordPress (the previous process stopped after creating them), so they were not created again.', (string) $row['video_id'], [ 'post_ids' => $posts ] );
		return $status;
	}

	/**
	 * @param array<string,int> $posts
	 * @return array{0:string,1:?string} [video status, publish_at]. publish_at counts toward the daily publish
	 *                                   limit, so it follows the article and is empty for a draft.
	 */
	private static function state( array $posts ): array {
		$by_status = [];
		foreach ( $posts as $pid ) {
			$by_status[ (string) get_post_status( $pid ) ][] = $pid;
		}
		$source = $by_status['publish'][0] ?? $by_status['future'][0] ?? 0;
		$date   = $source ? (string) get_post_field( 'post_date', $source ) : '';
		return [ self::video_status( array_keys( $by_status ) ), '' !== $date ? $date : null ];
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

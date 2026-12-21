<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Three-layer duplicate detection:
 * (a) video ID already exists in the plugin table, (b) post meta _shortsmith_video_id already exists on an article,
 * (c) the generated title or slug is too similar to an existing article.
 */
class Duplicate_Detector {
	const SIMILARITY_THRESHOLD = 0.88;

	/**
	 * Layers (a) and (b) for many videos at once: one query to the plugin table, post meta is only checked for the rest.
	 *
	 * @param string[] $video_ids
	 * @return string[] Video IDs not seen before.
	 */
	public function unseen( array $video_ids ): array {
		global $wpdb;
		if ( ! $video_ids ) {
			return [];
		}
		$in    = implode( ',', array_fill( 0, count( $video_ids ), '%s' ) );
		$known = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT video_id FROM ' . Db::table( 'videos' ) . " WHERE video_id IN ({$in})", $video_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_values( array_filter( array_diff( $video_ids, $known ), fn( $id ) => 0 === $this->post_for_video( (string) $id ) ) );
	}

	public function post_for_video( string $video_id ): int {
		$ids = get_posts(
			[
				'post_type'        => 'any',
				'post_status'      => 'any',
				'meta_key'         => '_shortsmith_video_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $video_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			]
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** Layer (c). Returns the ID of a similar post, or 0. */
	public function similar_post( string $title, string $slug ): int {
		// Fetch post objects directly (one query) instead of IDs plus get_post() per row. Meta/term cache is not needed.
		$posts = get_posts(
			[
				'post_type'              => 'post',
				'post_status'            => 'any',
				'meta_key'               => '_shortsmith_video_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page'         => 100,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'suppress_filters'       => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		$norm = self::normalize( $title );
		$slug = sanitize_title( $slug );

		foreach ( $posts as $post ) {
			if ( ( '' !== $slug && $post->post_name === $slug ) || self::same_title( $norm, self::normalize( $post->post_title ) ) ) {
				return (int) $post->ID;
			}
		}
		return 0;
	}

	/**
	 * Two normalized titles describe the same article. Titles in a series ("Tips Laravel #3" and "#4") are almost
	 * identical as text, so different numbers always mean different articles.
	 */
	public static function same_title( string $a, string $b ): bool {
		preg_match_all( '/\d+/', $a, $na );
		preg_match_all( '/\d+/', $b, $nb );
		return $na[0] === $nb[0] && self::similarity( $a, $b ) >= self::SIMILARITY_THRESHOLD;
	}

	public static function normalize( string $s ): string {
		$s = mb_strtolower( $s );
		$s = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $s ) ?? $s;
		return trim( preg_replace( '/\s+/u', ' ', $s ) ?? $s );
	}

	/** 0.0 to 1.0. */
	public static function similarity( string $a, string $b ): float {
		if ( '' === $a || '' === $b ) {
			return 0.0;
		}
		similar_text( $a, $b, $pct );
		return $pct / 100;
	}
}

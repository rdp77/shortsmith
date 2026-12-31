<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Four-layer duplicate detection:
 * (a) video ID already exists in the plugin table, (b) post meta _shortsmith_video_id already exists on an article,
 * (c) the transcript is almost the same as that of a video with an article, checked before the AI writes,
 * (d) the generated title or slug is too similar to an existing article.
 */
class Duplicate_Detector {
	const SIMILARITY_THRESHOLD = 0.88;

	/**
	 * Layers (a) and (b) for many videos at once: one query to the plugin table, and one to the post meta for the rest.
	 *
	 * @param string[] $video_ids
	 * @return string[] Video IDs not seen before.
	 */
	public function unseen( array $video_ids ): array {
		global $wpdb;
		if ( ! $video_ids ) {
			return [];
		}
		$in   = static fn( array $ids ) => implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$rest = array_values( array_diff( $video_ids, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT video_id FROM ' . Db::table( 'videos' ) . " WHERE video_id IN ({$in( $video_ids )})", $video_ids ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $rest ) {
			return [];
		}
		$posted = (array) $wpdb->get_col( $wpdb->prepare( "SELECT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_shortsmith_video_id' AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_value IN ({$in( $rest )})", $rest ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_values( array_diff( $rest, $posted ) );
	}

	/** Layer (c), for a Short that was uploaded again. Returns the ID of the other video's article, or 0. */
	public function same_transcript( string $video_id, string $transcript ): int {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT transcript, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . " WHERE video_id <> %s AND status IN ('published','scheduled','drafted') AND transcript IS NOT NULL ORDER BY id DESC LIMIT 200", $video_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $row ) {
			$posts = self::same_words( $transcript, (string) $row['transcript'] ) ? Publisher::live( Languages::posts_map( $row ) ) : [];
			if ( $posts ) {
				return (int) reset( $posts );
			}
		}
		return 0;
	}

	/**
	 * Two transcripts that share at least 85% of their words. Different numbers always mean different videos ("Gold
	 * price today: ..."). Fewer than 20 words say too little to compare. Pure function.
	 */
	public static function same_words( string $a, string $b ): bool {
		[ $a, $b ] = array_map( static fn( $s ) => array_unique( explode( ' ', self::normalize( $s ) ) ), [ $a, $b ] );
		if ( min( count( $a ), count( $b ) ) < 20 ) {
			return false;
		}
		$numbers = static fn( array $words ) => array_filter( $words, static fn( $w ) => 1 === preg_match( '/\d/', $w ) );
		if ( array_diff( $numbers( $a ), $b ) || array_diff( $numbers( $b ), $a ) ) {
			return false;
		}
		$shared = count( array_intersect( $a, $b ) );
		return $shared / ( count( $a ) + count( $b ) - $shared ) >= 0.85;
	}

	/** Layer (d). Returns the ID of a similar post, or 0. */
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

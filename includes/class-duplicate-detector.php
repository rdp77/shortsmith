<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Deteksi duplikasi tiga lapis:
 * (a) video ID sudah ada di tabel plugin, (b) post meta _shortsmith_video_id sudah ada di artikel,
 * (c) judul atau slug hasil generate terlalu mirip dengan artikel yang sudah ada.
 */
class Duplicate_Detector {
	const SIMILARITY_THRESHOLD = 0.88;

	/**
	 * Lapis (a) dan (b) untuk banyak video sekaligus: satu query ke tabel plugin, post meta hanya dicek untuk sisanya.
	 *
	 * @param string[] $video_ids
	 * @return string[] ID video yang belum pernah dilihat.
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

	/** Lapis (c). Mengembalikan ID post yang mirip, atau 0. */
	public function similar_post( string $title, string $slug ): int {
		// Objek post langsung (satu query), bukan ID lalu get_post() per baris. Cache meta/term tidak dibutuhkan.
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
			if ( ( '' !== $slug && $post->post_name === $slug ) || self::similarity( $norm, self::normalize( $post->post_title ) ) >= self::SIMILARITY_THRESHOLD ) {
				return (int) $post->ID;
			}
		}
		return 0;
	}

	public static function normalize( string $s ): string {
		$s = mb_strtolower( $s );
		$s = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $s ) ?? $s;
		return trim( preg_replace( '/\s+/u', ' ', $s ) ?? $s );
	}

	/** 0.0 sampai 1.0. */
	public static function similarity( string $a, string $b ): float {
		if ( '' === $a || '' === $b ) {
			return 0.0;
		}
		similar_text( $a, $b, $pct );
		return $pct / 100;
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Focus keywords of the existing articles: which ones are taken, and which article each one links to. */
class Keywords {
	/** Published keywords, for the front end. */
	const CACHE = 'shortsmith_keywords';

	/** Most recent keywords sent to the AI. The quality gate checks all of them. */
	const PROMPT = 200;

	public static function boot(): void {
		add_action( 'transition_post_status', [ self::class, 'on_transition' ], 10, 2 );
	}

	/** Also runs when a published article is saved again, for example with a new keyword. */
	public static function on_transition( $new_status, $old_status ): void {
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::forget();
		}
	}

	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Keywords of other videos in this language, newest first. Drafts and scheduled articles count too.
	 *
	 * @param string $lang ISO code.
	 * @return string[]
	 */
	public static function used( string $lang, string $video_id ): array {
		try {
			$code = Languages::site_code( $lang );
		} catch ( Config_Error $e ) {
			return []; // Publishing reports the missing language.
		}
		$out = [];
		foreach ( self::rows( [ 'publish', 'future', 'draft', 'pending', 'private' ] ) as $row ) {
			if ( $row['lang'] === $code && $row['video_id'] !== $video_id ) {
				$out[] = (string) $row['keyword'];
			}
		}
		return array_reverse( $out );
	}

	/** @return array<string,int> Lowercase keyword => published post ID. The oldest article wins. */
	public static function published( string $code ): array {
		$map = get_transient( self::CACHE );
		if ( ! is_array( $map ) ) {
			$map = [];
			foreach ( self::rows( [ 'publish' ] ) as $row ) {
				$map[ $row['lang'] ][ mb_strtolower( $row['keyword'] ) ] ??= (int) $row['ID'];
			}
			set_transient( self::CACHE, $map, DAY_IN_SECONDS );
		}
		return $map[ $code ] ?? [];
	}

	/** @param string[] $statuses */
	private static function rows( array $statuses ): array {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT p.ID, k.meta_value AS keyword, l.meta_value AS lang, v.meta_value AS video_id
				FROM {$wpdb->postmeta} k
				JOIN {$wpdb->posts} p ON p.ID = k.post_id
				JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = '_shortsmith_lang'
				JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_shortsmith_video_id'
				WHERE k.meta_key = '_shortsmith_focus_keyword' AND k.meta_value <> '' AND p.post_type = 'post' AND p.post_status IN ({$in})
				ORDER BY p.ID ASC", // phpcs:ignore WordPress.DB.PreparedSQL
				$statuses
			),
			ARRAY_A
		);
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Remembers which articles were changed by hand, so a bulk update never replaces that text. */
class Manual_Edits {
	const META = '_shortsmith_edited';

	/** True while the plugin itself rewrites an article. */
	private static bool $writing = false;

	public static function boot(): void {
		add_action( 'post_updated', [ self::class, 'on_update' ], 10, 3 );
	}

	public static function on_update( $post_id, $after, $before ): void {
		$same = $after->post_content === $before->post_content && $after->post_title === $before->post_title && $after->post_excerpt === $before->post_excerpt;
		if ( self::$writing || $same || '' === (string) get_post_meta( (int) $post_id, '_shortsmith_video_id', true ) ) {
			return;
		}
		update_post_meta( (int) $post_id, self::META, time() );
	}

	/**
	 * wp_update_post() for text written by the plugin: the article no longer counts as edited.
	 *
	 * @param array $args Slashed post fields with the ID.
	 * @return int|\WP_Error
	 */
	public static function overwrite( array $args ) {
		self::$writing = true;
		try {
			$res = wp_update_post( $args, true );
		} finally {
			self::$writing = false;
		}
		if ( ! is_wp_error( $res ) ) {
			delete_post_meta( (int) $args['ID'], self::META );
		}
		return $res;
	}

	/** @return array<string,int> The articles changed by hand (lang => post ID). */
	public static function of( array $posts ): array {
		return array_filter( $posts, static fn( $pid ) => '' !== (string) get_post_meta( (int) $pid, self::META, true ) );
	}
}

<?php
/**
 * Migration 000014: mark existing articles that may have been changed by hand. Older versions did not record edits, so
 * every article that was opened in the editor counts (WordPress stores _edit_lock or _edit_last then).
 */

return [
	'up'   => static function (): void {
		global $wpdb;
		$done = $wpdb->query( // phpcs:ignore WordPress.DB
			"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
			SELECT DISTINCT v.post_id, '_shortsmith_edited', '1' FROM {$wpdb->postmeta} v
			JOIN {$wpdb->postmeta} e ON e.post_id = v.post_id AND e.meta_key IN ('_edit_lock', '_edit_last')
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = v.post_id AND m.meta_key = '_shortsmith_edited'
			WHERE v.meta_key = '_shortsmith_video_id' AND m.meta_id IS NULL"
		);
		if ( false === $done ) {
			throw new \RuntimeException( "Could not mark edited articles: {$wpdb->last_error}" );
		}
	},
	'down' => static function (): void {
		delete_post_meta_by_key( '_shortsmith_edited' );
	},
];

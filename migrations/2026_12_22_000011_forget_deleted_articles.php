<?php
/**
 * Migration 000011: remove articles that no longer exist in WordPress from the video rows, so they can be created again.
 */

return [
	'up'   => static function (): void {
		\Shortsmith\Post_Sync::sync_all();
	},
	'down' => static function (): void {}, // Only corrects data, nothing to undo.
];

<?php
/**
 * Migration 000010: correct videos whose articles were published, scheduled, or unpublished outside the plugin
 * before Post_Sync existed.
 */

return [
	'up'   => static function (): void {
		\Shortsmith\Post_Sync::sync_all();
	},
	'down' => static function (): void {}, // Only corrects data, nothing to undo.
];

<?php
/**
 * Migration 000013: encrypt the API keys and the SMTP password with the plugin's own key instead of the WordPress
 * salts, so a salt change no longer makes them unreadable. Values that are already unreadable stay as they are.
 */

return [
	'up'   => static function (): void {
		$stored = (array) get_option( \Shortsmith\Settings::OPTION, [] );
		if ( $stored ) {
			\Shortsmith\Settings::save( array_intersect_key( \Shortsmith\Settings::all(), $stored ) );
		}
	},
	'down' => static function (): void {}, // The current code reads both formats.
];

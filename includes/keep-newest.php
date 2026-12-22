<?php
/**
 * Leaves only the newest active copy of Shortsmith. Several copies exist when a zip with a versioned folder name
 * (GitHub "Source code") was installed as a new plugin; WordPress then runs the oldest one.
 *
 * Plain closure without plugin classes: the classes in memory may belong to another copy.
 */

defined( 'ABSPATH' ) || exit;

return static function (): void {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	$versions = [];
	foreach ( get_plugins() as $file => $data ) {
		if ( 'shortsmith.php' === basename( $file ) && 'Shortsmith' === $data['Name'] && is_plugin_active( $file ) ) {
			$versions[ $file ] = $data['Version'];
		}
	}
	if ( count( $versions ) < 2 ) {
		return;
	}
	uasort( $versions, static fn( $a, $b ) => version_compare( $b, $a ) );
	// Silent: the deactivation hook would clear the cron events that the remaining copy uses.
	deactivate_plugins( array_slice( array_keys( $versions ), 1 ), true );
};

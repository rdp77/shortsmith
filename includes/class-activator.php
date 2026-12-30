<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Activator {
	public static function activate(): void {
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			deactivate_plugins( plugin_basename( SHORTSMITH_FILE ) );
			wp_die( 'Shortsmith requires PHP 8.1 or newer.' );
		}
		Migrator::run();
		if ( ! get_option( 'shortsmith_activated_at' ) ) {
			update_option( 'shortsmith_activated_at', time(), false );
		}
		Scheduler::reschedule();
	}

	public static function deactivate(): void {
		foreach ( [ 'shortsmith_run', 'shortsmith_run_now', 'shortsmith_watch', 'shortsmith_cleanup', 'shortsmith_complete', 'shortsmith_refresh', 'shortsmith_retry', 'shortsmith_indexnow' ] as $hook ) {
			wp_unschedule_hook( $hook ); // With any arguments.
		}
	}
}

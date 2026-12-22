<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** WP-CLI commands: wp shortsmith run|migrate|status|cleanup */
class Cli {
	/**
	 * Run the pipeline now.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Generate without creating posts.
	 *
	 * [--video=<id>]
	 * : Process one video again.
	 *
	 * [--ai=<yes|no>]
	 * : Force AI on or off (default: follow the settings).
	 */
	public function run( $args, $assoc ): void {
		$ai    = isset( $assoc['ai'] ) ? ( 'no' === $assoc['ai'] ? false : true ) : null;
		$stats = ( new Pipeline() )->run( ! empty( $assoc['dry-run'] ), (string) ( $assoc['video'] ?? '' ), $ai );
		\WP_CLI::success( 'Done: ' . wp_json_encode( $stats ) );
	}

	/**
	 * Run the database migrations.
	 *
	 * ## OPTIONS
	 *
	 * [--rollback]
	 * : Roll back the last migration.
	 */
	public function migrate( $args, $assoc ): void {
		if ( ! empty( $assoc['rollback'] ) ) {
			$name = Migrator::rollback();
			\WP_CLI::success( $name ? "Rollback: {$name}" : 'No migration to roll back.' );
			return;
		}
		$ran = Migrator::run();
		\WP_CLI::success( $ran ? 'Migrated: ' . implode( ', ', $ran ) : 'No pending migrations.' );
	}

	/** Show the system status. */
	public function status(): void {
		\WP_CLI::log( 'Plugin version: ' . SHORTSMITH_VERSION );
		\WP_CLI::log( 'Migrations    : ' . count( Migrator::applied() ) . ' applied, ' . count( Migrator::pending() ) . ' pending' );
		$next = Scheduler::next_run();
		\WP_CLI::log( 'Next run      : ' . ( $next ? wp_date( 'Y-m-d H:i', $next ) : '-' ) );
		$last = (int) get_option( 'shortsmith_last_run', 0 );
		\WP_CLI::log( 'Last run      : ' . ( $last ? wp_date( 'Y-m-d H:i', $last ) : '-' ) );
	}

	/** Run the data cleanup now. */
	public function cleanup(): void {
		\WP_CLI::success( wp_json_encode( Cleanup::run() ) );
	}
}

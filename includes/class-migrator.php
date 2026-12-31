<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Sequential migration runner. Each file in /migrations returns ['up' => callable, 'down' => callable].
 * Names of applied files are stored in the shortsmith_migrations option.
 */
class Migrator {
	const OPTION_APPLIED = 'shortsmith_migrations';
	const OPTION_VERSION = 'shortsmith_db_version';
	const OPTION_ERROR   = 'shortsmith_migration_error';

	/** @return string[] all migration names, in order. */
	public static function all(): array {
		$files = glob( SHORTSMITH_DIR . 'migrations/*.php' ) ?: [];
		sort( $files );
		return array_map( static fn( $f ) => basename( $f, '.php' ), $files );
	}

	public static function applied(): array {
		return (array) get_option( self::OPTION_APPLIED, [] );
	}

	public static function pending(): array {
		return array_values( array_diff( self::all(), self::applied() ) );
	}

	/**
	 * Run only when the DB version differs from the plugin version. Called on every request, so it deliberately
	 * skips scanning migrations/: a new migration must come with a SHORTSMITH_VERSION bump.
	 */
	public static function maybe_run(): void {
		if ( get_option( self::OPTION_VERSION ) === SHORTSMITH_VERSION ) {
			return;
		}
		self::run();
	}

	/** @return string[] migrations run just now. Empty when another request is already running them. */
	public static function run(): array {
		global $wpdb;
		$lock = 'shortsmith_' . md5( DB_NAME . $wpdb->prefix ); // Database locks are shared by the whole server.
		if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) {
			return [];
		}
		try {
			// Read again: another request may have finished them just now.
			wp_cache_delete( self::OPTION_APPLIED, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return self::run_pending();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	}

	private static function run_pending(): array {
		$applied = self::applied();
		$ran     = [];

		foreach ( self::pending() as $name ) {
			try {
				$migration = require SHORTSMITH_DIR . 'migrations/' . $name . '.php';
				$migration['up']();
				$applied[] = $name;
				update_option( self::OPTION_APPLIED, $applied, false );
				$ran[] = $name;
			} catch ( \Throwable $e ) {
				update_option( self::OPTION_ERROR, $name . ': ' . $e->getMessage(), false );
				Logger::error( 'migration_failed', "Migration {$name} failed: " . $e->getMessage(), '', Logger::exception_context( $e, [ 'already_ran' => $ran ] ) );
				return $ran;
			}
		}

		delete_option( self::OPTION_ERROR );
		update_option( self::OPTION_VERSION, SHORTSMITH_VERSION, false );
		return $ran;
	}

	/** Roll back the last migration (used by WP-CLI: wp shortsmith migrate --rollback). */
	public static function rollback(): ?string {
		$applied = self::applied();
		$last    = array_pop( $applied );
		if ( null === $last ) {
			return null;
		}
		$file = SHORTSMITH_DIR . 'migrations/' . $last . '.php';
		if ( is_readable( $file ) ) {
			$migration = require $file;
			if ( isset( $migration['down'] ) ) {
				$migration['down']();
			}
		}
		update_option( self::OPTION_APPLIED, $applied, false );
		delete_option( self::OPTION_VERSION );
		return $last;
	}
}

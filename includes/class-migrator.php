<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Runner migrasi berurutan. Setiap file di /migrations mengembalikan ['up' => callable, 'down' => callable].
 * Nama file yang sudah dijalankan disimpan di option shortsmith_migrations.
 */
class Migrator {
	const OPTION_APPLIED = 'shortsmith_migrations';
	const OPTION_VERSION = 'shortsmith_db_version';
	const OPTION_ERROR   = 'shortsmith_migration_error';

	/** @return string[] semua nama migrasi, berurutan. */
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
	 * Jalankan hanya jika versi DB berbeda dari versi plugin. Dipanggil tiap request, jadi sengaja tanpa
	 * scan folder migrations/: migrasi baru wajib disertai kenaikan SHORTSMITH_VERSION.
	 */
	public static function maybe_run(): void {
		if ( get_option( self::OPTION_VERSION ) === SHORTSMITH_VERSION ) {
			return;
		}
		self::run();
	}

	/** @return string[] migrasi yang baru dijalankan. */
	public static function run(): array {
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
				Logger::error( 'migration_failed', "Migrasi {$name} gagal: " . $e->getMessage(), '', Logger::exception_context( $e, [ 'sudah_jalan' => $ran ] ) );
				return $ran;
			}
		}

		delete_option( self::OPTION_ERROR );
		update_option( self::OPTION_VERSION, SHORTSMITH_VERSION, false );
		return $ran;
	}

	/** Batalkan migrasi terakhir (dipakai WP-CLI: wp shortsmith migrate --rollback). */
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

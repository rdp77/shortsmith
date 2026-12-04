<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Perintah WP-CLI: wp shortsmith run|migrate|status|cleanup */
class Cli {
	/**
	 * Jalankan pipeline sekarang.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Generate tanpa membuat post.
	 *
	 * [--video=<id>]
	 * : Proses ulang satu video.
	 *
	 * [--ai=<yes|no>]
	 * : Paksa memakai atau tidak memakai AI (default: ikuti pengaturan).
	 */
	public function run( $args, $assoc ): void {
		$ai    = isset( $assoc['ai'] ) ? ( 'no' === $assoc['ai'] ? false : true ) : null;
		$stats = ( new Pipeline() )->run( ! empty( $assoc['dry-run'] ), (string) ( $assoc['video'] ?? '' ), $ai );
		\WP_CLI::success( 'Selesai: ' . wp_json_encode( $stats ) );
	}

	/**
	 * Jalankan migrasi database.
	 *
	 * ## OPTIONS
	 *
	 * [--rollback]
	 * : Batalkan migrasi terakhir.
	 */
	public function migrate( $args, $assoc ): void {
		if ( ! empty( $assoc['rollback'] ) ) {
			$name = Migrator::rollback();
			\WP_CLI::success( $name ? "Rollback: {$name}" : 'Tidak ada migrasi untuk dibatalkan.' );
			return;
		}
		$ran = Migrator::run();
		\WP_CLI::success( $ran ? 'Dijalankan: ' . implode( ', ', $ran ) : 'Tidak ada migrasi tertunda.' );
	}

	/** Tampilkan status sistem. */
	public function status(): void {
		\WP_CLI::log( 'Versi plugin : ' . SHORTSMITH_VERSION );
		\WP_CLI::log( 'Migrasi      : ' . count( Migrator::applied() ) . ' diterapkan, ' . count( Migrator::pending() ) . ' tertunda' );
		$next = Scheduler::next_run();
		\WP_CLI::log( 'Run berikutnya: ' . ( $next ? wp_date( 'Y-m-d H:i', $next ) : '-' ) );
		$last = (int) get_option( 'shortsmith_last_run', 0 );
		\WP_CLI::log( 'Run terakhir : ' . ( $last ? wp_date( 'Y-m-d H:i', $last ) : '-' ) );
	}

	/** Jalankan pembersihan data sekarang. */
	public function cleanup(): void {
		\WP_CLI::success( wp_json_encode( Cleanup::run() ) );
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Cron harian. Jika data melebihi batas baris atau umur, hapus data BERAT (payload AI, transkrip) dan log lama.
 * Baris minimal (video_id, post_id_*) tidak pernah dihapus supaya deteksi duplikasi tetap bekerja.
 */
class Cleanup {
	public static function run(): array {
		global $wpdb;
		$s      = Settings::all();
		$videos = Db::table( 'videos' );
		$logs   = Db::table( 'logs' );
		$rows   = max( 50, (int) $s['retention_rows'] );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 7, (int) $s['retention_days'] ) * DAY_IN_SECONDS );

		// Id baris ke-N terbaru: baris dengan id lebih kecil dianggap "lama".
		$edge_v = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$videos} ORDER BY id DESC LIMIT 1 OFFSET %d", $rows - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$edge_l = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$logs} ORDER BY id DESC LIMIT 1 OFFSET %d", $rows - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$pruned = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$videos} SET payload = NULL, transcript = NULL, payload_pruned_at = %s
				 WHERE payload_pruned_at IS NULL
				   AND status NOT IN ('pending','processing','needs_transcript')
				   AND ( created_at < %s OR id < %d )", // phpcs:ignore WordPress.DB.PreparedSQL
				Db::now(),
				$cutoff,
				$edge_v
			)
		);

		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$logs} WHERE created_at < %s OR id < %d", $cutoff, $edge_l ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( $pruned || $deleted ) {
			Logger::info( 'cleanup', "Pembersihan: {$pruned} baris video dipangkas (data berat), {$deleted} baris log dihapus." );
		}
		return [ 'pruned' => $pruned, 'logs_deleted' => $deleted ];
	}
}

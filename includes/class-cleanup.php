<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Daily cron. When data exceeds the row or age limit, drop HEAVY data (AI payload, transcript) and old logs.
 * The minimal row (video_id, post_id_*) is never deleted so duplicate detection keeps working.
 */
class Cleanup {
	public static function run(): array {
		global $wpdb;
		$s      = Settings::all();
		$videos = Db::table( 'videos' );
		$logs   = Db::table( 'logs' );
		$rows   = max( 50, (int) $s['retention_rows'] );
		$recent = gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 7, (int) $s['retention_days'] ) * DAY_IN_SECONDS );

		// Id of the Nth newest row: rows with a smaller id count as "old".
		$edge_v = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$videos} ORDER BY id DESC LIMIT 1 OFFSET %d", $rows - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$edge_l = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$logs} ORDER BY id DESC LIMIT 1 OFFSET %d", $rows - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$pruned = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$videos} SET payload = NULL, transcript = NULL, payload_pruned_at = %s
				 WHERE ( payload IS NOT NULL OR transcript IS NOT NULL )
				   AND updated_at < %s
				   AND status NOT IN ('pending','processing','needs_transcript')
				   AND ( created_at < %s OR id < %d )", // phpcs:ignore WordPress.DB.PreparedSQL
				Db::now(),
				$recent, // An old video that was just worked on keeps its data for a week.
				$cutoff,
				$edge_v
			)
		);

		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$logs} WHERE created_at < %s OR id < %d", $cutoff, $edge_l ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		if ( $pruned || $deleted ) {
			Logger::info( 'cleanup', "Cleanup: heavy data pruned from {$pruned} video rows, {$deleted} log rows deleted." );
		}
		return [ 'pruned' => $pruned, 'logs_deleted' => $deleted ];
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * F12: check already published videos. If deleted/private or the title changed: flag it in the log and send an email.
 * Articles are deliberately left unchanged.
 */
class Video_Watch {
	public function check(): void {
		global $wpdb;
		$t   = Db::table( 'videos' );
		$key = (string) Settings::get( 'youtube_api_key' );
		if ( '' === $key ) {
			return;
		}

		$rows = (array) $wpdb->get_results( "SELECT id, video_id, title, remote_state, remote_title_hash FROM {$t} WHERE status IN ('published','scheduled','drafted') ORDER BY id DESC LIMIT 500", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $rows ) {
			return;
		}

		$details = Youtube::fetch_details( array_column( $rows, 'video_id' ), $key );

		foreach ( $rows as $row ) {
			$id    = (string) $row['video_id'];
			$state = (string) $row['remote_state'];

			if ( ! isset( $details[ $id ] ) ) {
				if ( 'missing' !== $state ) {
					$this->set( (int) $row['id'], [ 'remote_state' => 'missing' ] );
					Notifier::notice( 'video_missing', 'The video was deleted or made private on YouTube. The articles were left as they are; the embed may not show.', [ 'title' => $row['title'] ], $id );
				}
				continue;
			}

			$hash = sha1( $details[ $id ]['title'] );
			if ( 'missing' === $state ) {
				$this->set( (int) $row['id'], [ 'remote_state' => 'ok' ] );
				Logger::info( 'video_back', 'The video is available on YouTube again.', $id );
			}
			if ( '' === $row['remote_title_hash'] ) {
				$this->set( (int) $row['id'], [ 'remote_title_hash' => $hash ] );
			} elseif ( $hash !== $row['remote_title_hash'] ) {
				$this->set( (int) $row['id'], [ 'remote_state' => 'changed', 'remote_title_hash' => $hash ] );
				Notifier::notice( 'video_changed', 'The video title changed on YouTube after the article was published. The articles were left as they are.', [ 'old_title' => $row['title'], 'new_title' => $details[ $id ]['title'] ], $id );
			}
		}
	}

	private function set( int $id, array $data ): void {
		Db::update( 'videos', $data, [ 'id' => $id ] );
	}
}

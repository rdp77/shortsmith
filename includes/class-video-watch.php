<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * F12: cek video yang sudah terbit. Jika dihapus/private atau judul berubah: tandai di log dan kirim email.
 * Artikel sengaja dibiarkan tidak berubah.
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
					Notifier::notice( 'video_missing', 'Video sudah dihapus atau dijadikan private di YouTube. Artikel dibiarkan; embed mungkin tidak tampil.', [ 'title' => $row['title'] ], $id );
				}
				continue;
			}

			$hash = sha1( $details[ $id ]['title'] );
			if ( 'missing' === $state ) {
				$this->set( (int) $row['id'], [ 'remote_state' => 'ok' ] );
				Logger::info( 'video_back', 'Video tersedia lagi di YouTube.', $id );
			}
			if ( '' === $row['remote_title_hash'] ) {
				$this->set( (int) $row['id'], [ 'remote_title_hash' => $hash ] );
			} elseif ( $hash !== $row['remote_title_hash'] ) {
				$this->set( (int) $row['id'], [ 'remote_state' => 'changed', 'remote_title_hash' => $hash ] );
				Notifier::notice( 'video_changed', 'Judul video diubah di YouTube setelah artikel terbit. Artikel dibiarkan.', [ 'judul_lama' => $row['title'], 'judul_baru' => $details[ $id ]['title'] ], $id );
			}
		}
	}

	private function set( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = Db::now();
		$wpdb->update( Db::table( 'videos' ), $data, [ 'id' => $id ] );
	}
}

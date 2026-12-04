<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Mengambil transkrip lewat Supadata dan menyimpannya di tabel video (sekali per video, hemat kredit). */
class Transcripts {
	/**
	 * @param array $row   Baris video.
	 * @param bool  $force Ambil ulang walau sudah tersimpan.
	 * @return array{text:string,lang:string} Kosong jika belum ada dan Supadata tidak dikonfigurasi.
	 * @throws \RuntimeException Jika Supadata gagal.
	 */
	public static function ensure( array $row, bool $force = false ): array {
		$existing = trim( (string) ( $row['transcript'] ?? '' ) );
		if ( '' !== $existing && ! $force ) {
			return [ 'text' => $existing, 'lang' => (string) ( $row['transcript_lang'] ?? '' ) ];
		}

		$key = (string) Settings::get( 'supadata_api_key' );
		if ( '' === $key ) {
			return [ 'text' => '', 'lang' => '' ];
		}

		$vid = (string) $row['video_id'];
		$r   = Supadata::fetch( $vid, $key, (string) Settings::get( 'supadata_mode' ), (string) Settings::get( 'supadata_lang' ) );

		global $wpdb;
		$wpdb->update(
			Db::table( 'videos' ),
			[
				'transcript'        => $r['text'],
				'transcript_lang'   => $r['lang'],
				'transcript_source' => 'supadata',
				'transcript_at'     => Db::now(),
				'updated_at'        => Db::now(),
			],
			[ 'video_id' => $vid ]
		);
		Logger::info( 'transcript_saved', "Transkrip disimpan ({$r['words']} kata, bahasa {$r['lang']}).", $vid );

		return [ 'text' => $r['text'], 'lang' => $r['lang'] ];
	}
}

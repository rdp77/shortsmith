<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Fetches the transcript via Supadata and stores it in the videos table (once per video, saves credits). */
class Transcripts {
	/**
	 * @param array $row   Video row.
	 * @param bool  $force Refetch even if already stored.
	 * @return array{text:string,lang:string} Empty if missing and Supadata is not configured.
	 * @throws \RuntimeException If Supadata fails.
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

		Db::update(
			'videos',
			[
				'transcript'        => $r['text'],
				'transcript_lang'   => $r['lang'],
				'transcript_source' => 'supadata',
				'transcript_at'     => Db::now(),
			],
			[ 'video_id' => $vid ]
		);
		Logger::info( 'transcript_saved', "Transcript saved ({$r['words']} words, language {$r['lang']}).", $vid );

		return [ 'text' => $r['text'], 'lang' => $r['lang'] ];
	}
}

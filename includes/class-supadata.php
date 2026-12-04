<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Klien Supadata REST API untuk mengubah video YouTube menjadi teks.
 * GET https://api.supadata.ai/v1/transcript (header x-api-key). Respons 200 langsung berisi transkrip,
 * respons 202 berisi jobId yang di-poll lewat /v1/transcript/{jobId}.
 */
class Supadata {
	const BASE             = 'https://api.supadata.ai/v1';
	const POLL_MAX_SECONDS = 90;

	/** @return array{text:string,lang:string,words:int} */
	public static function fetch( string $video_id, string $api_key, string $mode = 'auto', string $lang = '' ): array {
		if ( '' === $api_key ) {
			throw new \RuntimeException( 'Supadata API key belum diisi.' );
		}
		if ( ! in_array( $mode, [ 'native', 'auto', 'generate' ], true ) ) {
			$mode = 'auto';
		}

		$params = [
			'url'  => Youtube::watch_url( $video_id ),
			'text' => 'true',
			'mode' => $mode,
		];
		if ( '' !== $lang && 'generate' !== $mode ) {
			$params['lang'] = $lang;
		}

		$data = Http::json( 'GET', add_query_arg( $params, self::BASE . '/transcript' ), [ 'x-api-key' => $api_key ], null, 120, 2, [ $api_key ] );

		if ( isset( $data['jobId'] ) ) {
			$data = self::poll( (string) $data['jobId'], $api_key );
		}
		return self::normalize( $data );
	}

	private static function poll( string $job_id, string $api_key ): array {
		$deadline = time() + self::POLL_MAX_SECONDS;
		while ( time() < $deadline ) {
			sleep( 2 );
			$d      = Http::json( 'GET', self::BASE . '/transcript/' . rawurlencode( $job_id ), [ 'x-api-key' => $api_key ], null, 30, 2, [ $api_key ] );
			$status = (string) ( $d['status'] ?? '' );
			if ( 'completed' === $status ) {
				return ( isset( $d['result'] ) && is_array( $d['result'] ) ) ? $d['result'] : $d;
			}
			if ( 'failed' === $status ) {
				throw new \RuntimeException( 'Supadata: job gagal. ' . self::error_text( $d ) );
			}
		}
		throw new \RuntimeException( 'Supadata: job belum selesai setelah ' . self::POLL_MAX_SECONDS . ' detik.' );
	}

	/**
	 * Normalkan respons (content string atau array segmen) menjadi teks bersih. Fungsi murni.
	 *
	 * @return array{text:string,lang:string,words:int}
	 * @throws \RuntimeException
	 */
	public static function normalize( array $data ): array {
		if ( ! isset( $data['content'] ) && isset( $data['error'] ) ) {
			throw new \RuntimeException( 'Supadata: ' . self::error_text( $data ) );
		}

		$content = $data['content'] ?? '';
		if ( is_array( $content ) ) {
			$parts = [];
			foreach ( $content as $seg ) {
				$parts[] = is_array( $seg ) ? (string) ( $seg['text'] ?? '' ) : (string) $seg;
			}
			$content = implode( ' ', $parts );
		}

		$text = self::clean( (string) $content );
		if ( '' === $text ) {
			throw new \RuntimeException( 'Supadata: transkrip kosong (tidak ada ucapan terdeteksi).' );
		}

		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return [
			'text'  => $text,
			'lang'  => strtolower( substr( (string) ( $data['lang'] ?? '' ), 0, 10 ) ),
			'words' => $words ? count( $words ) : 0,
		];
	}

	/** Buang penanda non-ucapan dan rapikan spasi. Fungsi murni. */
	public static function clean( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\[(?:music|musik|applause|tepuk tangan|laughter|tertawa)\]/iu', ' ', $text ) ?? $text;
		$text = preg_replace( '/(^|\s)>>\s*/u', ' ', $text ) ?? $text;
		return trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );
	}

	private static function error_text( array $d ): string {
		$msg = $d['message'] ?? ( is_string( $d['error'] ?? null ) ? $d['error'] : ( $d['error']['message'] ?? '' ) );
		return is_string( $msg ) ? $msg : '';
	}
}

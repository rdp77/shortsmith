<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Youtube {
	const SHORTS_MAX_SECONDS = 180;

	public static function feed_url( string $channel_id ): string {
		return 'https://www.youtube.com/feeds/videos.xml?channel_id=' . rawurlencode( $channel_id );
	}

	/** Parse RSS Atom YouTube. Fungsi murni (tanpa WordPress) supaya mudah diuji. */
	public static function parse_feed( string $xml ): array {
		$prev = libxml_use_internal_errors( true );
		$sx   = simplexml_load_string( $xml );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		if ( false === $sx ) {
			throw new \RuntimeException( 'RSS YouTube tidak valid.' );
		}

		$out = [];
		foreach ( $sx->entry as $entry ) {
			$yt = $entry->children( 'http://www.youtube.com/xml/schemas/2015' );
			$id = trim( (string) $yt->videoId );
			if ( '' === $id ) {
				continue;
			}
			$ts    = strtotime( (string) $entry->published );
			$out[] = [
				'video_id'  => $id,
				'title'     => trim( (string) $entry->title ),
				'published' => $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null,
			];
		}
		return $out;
	}

	/** ISO 8601 (PT1M5S) menjadi detik. */
	public static function parse_duration( string $iso ): int {
		if ( ! preg_match( '/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $iso, $m ) ) {
			return 0;
		}
		return ( (int) ( $m[1] ?? 0 ) * 86400 ) + ( (int) ( $m[2] ?? 0 ) * 3600 ) + ( (int) ( $m[3] ?? 0 ) * 60 ) + (int) ( $m[4] ?? 0 );
	}

	/** @return array[] video terbaru dulu sesuai urutan feed, dibalik menjadi terlama dulu. */
	public static function fetch_feed( string $channel_id ): array {
		$res = wp_remote_get( self::feed_url( $channel_id ), [ 'timeout' => 20 ] );
		if ( is_wp_error( $res ) ) {
			throw new \RuntimeException( 'Gagal mengambil RSS: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			throw new \RuntimeException( "RSS YouTube mengembalikan HTTP {$code}. Periksa Channel ID." );
		}
		return array_reverse( self::parse_feed( (string) wp_remote_retrieve_body( $res ) ) );
	}

	/**
	 * Detail video lewat videos.list (API key). Video yang dihapus atau private tidak muncul di hasil.
	 *
	 * @return array<string,array{title:string,duration:int,privacy:string}>
	 */
	public static function fetch_details( array $ids, string $api_key ): array {
		$map = [];
		foreach ( array_chunk( array_values( array_unique( $ids ) ), 50 ) as $chunk ) {
			$url  = add_query_arg(
				[
					'part' => 'snippet,contentDetails,status',
					'id'   => implode( ',', $chunk ),
					'key'  => $api_key,
				],
				'https://www.googleapis.com/youtube/v3/videos'
			);
			$data = Http::json( 'GET', $url, [], null, 20, 3, [ $api_key ] );

			foreach ( (array) ( $data['items'] ?? [] ) as $item ) {
				$map[ (string) $item['id'] ] = [
					'title'    => (string) ( $item['snippet']['title'] ?? '' ),
					'duration' => self::parse_duration( (string) ( $item['contentDetails']['duration'] ?? '' ) ),
					'privacy'  => (string) ( $item['status']['privacyStatus'] ?? '' ),
				];
			}
		}
		return $map;
	}

	public static function watch_url( string $video_id ): string {
		return 'https://www.youtube.com/watch?v=' . rawurlencode( $video_id );
	}

	public static function shorts_url( string $video_id ): string {
		return 'https://www.youtube.com/shorts/' . rawurlencode( $video_id );
	}
}

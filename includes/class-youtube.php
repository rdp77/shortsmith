<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Youtube {
	const SHORTS_MAX_SECONDS = 180;

	/** Transient: @handle => channel ID. */
	const HANDLES = 'shortsmith_handles';

	public static function feed_url( string $channel_id ): string {
		return 'https://www.youtube.com/feeds/videos.xml?channel_id=' . rawurlencode( $channel_id );
	}

	/** Parse the YouTube Atom RSS feed. Pure function (no WordPress) so it is easy to test. */
	public static function parse_feed( string $xml ): array {
		$prev = libxml_use_internal_errors( true );
		$sx   = simplexml_load_string( $xml );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		if ( false === $sx ) {
			throw new \RuntimeException( 'The YouTube RSS feed is not valid.' );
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

	/**
	 * Ask YouTube whether a video is a Short: /shorts/ID answers 200 for a Short and redirects to /watch otherwise.
	 * The Data API has no such field, and duration alone also matches short landscape videos. No quota cost.
	 *
	 * @return bool|null null when YouTube gives no clear answer (network error, rate limit, consent page).
	 */
	public static function probe_short( string $video_id, int $duration ): ?bool {
		if ( $duration > self::SHORTS_MAX_SECONDS ) {
			return false;
		}
		Lock::touch();
		$res = wp_remote_head( self::shorts_url( $video_id ), [ 'timeout' => 5, 'redirection' => 0 ] );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$location = wp_remote_retrieve_header( $res, 'location' );
		return self::parse_probe( (int) wp_remote_retrieve_response_code( $res ), is_string( $location ) ? $location : '' );
	}

	/** Pure function. Only a redirect to /watch means "regular video"; a consent page redirect says nothing. */
	public static function parse_probe( int $code, string $location ): ?bool {
		if ( 200 === $code ) {
			return true;
		}
		$to_watch = $code >= 300 && $code < 400 && preg_match( '~^(?:https?://(?:www\.|m\.)?youtube\.com)?/watch\?~', $location );
		return $to_watch ? false : null;
	}

	/** Best guess from the video details when probe_short() has no answer: short enough and not landscape. */
	public static function looks_short( array $details ): bool {
		return $details['duration'] > 0 && $details['duration'] <= self::SHORTS_MAX_SECONDS && ! $details['landscape'];
	}

	/** ISO 8601 (PT1M5S) to seconds. */
	public static function parse_duration( string $iso ): int {
		if ( ! preg_match( '/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $iso, $m ) ) {
			return 0;
		}
		return ( (int) ( $m[1] ?? 0 ) * 86400 ) + ( (int) ( $m[2] ?? 0 ) * 3600 ) + ( (int) ( $m[3] ?? 0 ) * 60 ) + (int) ( $m[4] ?? 0 );
	}

	/**
	 * Channel references from the settings field: UC... IDs, @handles, or channel URLs, separated by lines or commas.
	 * Unrecognized entries are kept so resolve_channel() can report them. Pure function.
	 *
	 * @return string[]
	 */
	public static function parse_channels( string $text ): array {
		$out = [];
		foreach ( preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $ref ) {
			$out[] = preg_match( '~youtube\.com/(?:channel/)?(UC[\w-]{22}|@[^/?#]+)~i', $ref, $m ) ? $m[1] : $ref;
		}
		return array_values( array_unique( $out ) );
	}

	/** @return string[] Channel references from the settings. */
	public static function channels(): array {
		return self::parse_channels( (string) Settings::get( 'channel_id' ) );
	}

	/** Channel reference => UC... ID. A handle costs 1 quota unit, then stays cached for a month. */
	public static function resolve_channel( string $ref, string $api_key ): string {
		if ( preg_match( '/^UC[\w-]{22}$/', $ref ) ) {
			return $ref;
		}
		if ( ! preg_match( '/^@./', $ref ) ) {
			throw new Config_Error( "Channel \"{$ref}\" is not recognized. Use an ID starting with UC, an @handle, or a channel URL." );
		}
		$cache = (array) ( get_transient( self::HANDLES ) ?: [] );
		if ( isset( $cache[ $ref ] ) ) {
			return $cache[ $ref ];
		}
		$url  = add_query_arg(
			[
				'part'      => 'id',
				'forHandle' => rawurlencode( $ref ),
				'key'       => $api_key,
			],
			'https://www.googleapis.com/youtube/v3/channels'
		);
		$data = Http::json( 'GET', $url, [], null, 20, 3, [ $api_key ] );
		$id   = (string) ( $data['items'][0]['id'] ?? '' );
		if ( '' === $id ) {
			throw new Config_Error( "Channel {$ref} was not found on YouTube." );
		}
		set_transient( self::HANDLES, [ $ref => $id ] + $cache, MONTH_IN_SECONDS );
		return $id;
	}

	/** Latest videos of one channel (oldest first). RSS (15 latest) is only the fallback. */
	public static function fetch_channel( string $ref, string $api_key ): array {
		$id = self::resolve_channel( $ref, $api_key );
		try {
			return self::fetch_uploads( $id, $api_key );
		} catch ( \Throwable $e ) {
			Logger::warning( 'uploads_failed', "The upload list of {$ref} could not be read through the YouTube Data API, using RSS instead (latest 15 videos at most): " . $e->getMessage(), '', Logger::exception_context( $e ) );
			return self::fetch_feed( $id );
		}
	}

	/** @return array[] videos, feed order (newest first) reversed to oldest first. */
	public static function fetch_feed( string $channel_id ): array {
		$res = wp_remote_get( self::feed_url( $channel_id ), [ 'timeout' => 20 ] );
		if ( is_wp_error( $res ) ) {
			throw new Temporary_Error( 'Could not fetch the RSS feed: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$message = "The YouTube RSS feed returned HTTP {$code}. Check the channel ID.";
			throw 404 === $code ? new Config_Error( $message, $code ) : new \RuntimeException( $message, $code );
		}
		return array_reverse( self::parse_feed( (string) wp_remote_retrieve_body( $res ) ) );
	}

	/**
	 * Latest uploads via the channel's uploads playlist (UC... => UU...). Unlike RSS (capped at 15 entries),
	 * this reads as many as the "uploads to check" setting. 1 quota unit per 50 videos.
	 *
	 * @return array[] same shape as fetch_feed(), oldest first.
	 */
	public static function fetch_uploads( string $channel_id, string $api_key ): array {
		if ( 0 !== strpos( $channel_id, 'UC' ) ) {
			throw new Config_Error( 'The channel ID must start with UC.' );
		}
		$limit = (int) Settings::get( 'uploads_limit' );
		$args  = [
			'part'       => 'snippet,contentDetails',
			'playlistId' => 'UU' . substr( $channel_id, 2 ),
			'maxResults' => 50,
			'key'        => $api_key,
		];
		$out   = [];
		do {
			$data              = Http::json( 'GET', add_query_arg( $args, 'https://www.googleapis.com/youtube/v3/playlistItems' ), [], null, 20, 3, [ $api_key ] );
			$out               = array_merge( $out, self::parse_playlist( $data ) );
			$args['pageToken'] = rawurlencode( (string) ( $data['nextPageToken'] ?? '' ) );
		} while ( '' !== $args['pageToken'] && ! empty( $data['items'] ) && count( $out ) < $limit );
		return array_reverse( array_slice( $out, 0, $limit ) );
	}

	/** playlistItems.list response => [video_id, title, published] (newest first). Pure function. */
	public static function parse_playlist( array $data ): array {
		$out = [];
		foreach ( (array) ( $data['items'] ?? [] ) as $item ) {
			$id = trim( (string) ( $item['contentDetails']['videoId'] ?? $item['snippet']['resourceId']['videoId'] ?? '' ) );
			if ( '' === $id ) {
				continue;
			}
			$ts    = strtotime( (string) ( $item['contentDetails']['videoPublishedAt'] ?? $item['snippet']['publishedAt'] ?? '' ) );
			$out[] = [
				'video_id'  => $id,
				'title'     => trim( (string) ( $item['snippet']['title'] ?? '' ) ),
				'published' => $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null,
			];
		}
		return $out;
	}

	/**
	 * Video details via videos.list (API key). Deleted or private videos are absent from the result.
	 *
	 * @return array<string,array{title:string,duration:int,landscape:bool,privacy:string,description:string,tags:string}>
	 */
	public static function fetch_details( array $ids, string $api_key ): array {
		$map = [];
		foreach ( array_chunk( array_values( array_unique( $ids ) ), 50 ) as $chunk ) {
			$url  = add_query_arg(
				[
					'part'      => 'snippet,contentDetails,status,player',
					'maxHeight' => 720, // Makes the API return the player size, which has the video's aspect ratio.
					'id'        => implode( ',', $chunk ),
					'key'       => $api_key,
				],
				'https://www.googleapis.com/youtube/v3/videos'
			);
			$data = Http::json( 'GET', $url, [], null, 20, 3, [ $api_key ] );

			foreach ( (array) ( $data['items'] ?? [] ) as $item ) {
				$map[ (string) $item['id'] ] = [
					'title'       => (string) ( $item['snippet']['title'] ?? '' ),
					'duration'    => self::parse_duration( (string) ( $item['contentDetails']['duration'] ?? '' ) ),
					'landscape'   => (int) ( $item['player']['embedWidth'] ?? 0 ) > (int) ( $item['player']['embedHeight'] ?? 0 ),
					'privacy'     => (string) ( $item['status']['privacyStatus'] ?? '' ),
					'description' => mb_substr( trim( (string) ( $item['snippet']['description'] ?? '' ) ), 0, 3000 ),
					'tags'        => implode( ', ', array_slice( array_map( 'strval', (array) ( $item['snippet']['tags'] ?? [] ) ), 0, 20 ) ),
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

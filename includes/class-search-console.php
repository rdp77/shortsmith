<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Google Search numbers per article from the Search Console API, read once a day with a service account key. */
class Search_Console {
	const OPTION = 'shortsmith_search';
	const DAYS   = 28;

	private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	private const SCOPE     = 'https://www.googleapis.com/auth/webmasters.readonly';

	/** Rows per request, the maximum of the API. A site with more pages in Google loses the ones with the fewest clicks. */
	private const ROWS = 25000;

	public static function boot(): void {
		add_action( Scheduler::HOOK_CLEANUP, [ self::class, 'daily' ] );
	}

	public static function enabled(): bool {
		return '' !== (string) Settings::get( 'gsc_key', '' );
	}

	public static function daily(): void {
		if ( ! self::enabled() ) {
			return;
		}
		try {
			self::refresh();
		} catch ( \Throwable $e ) {
			update_option( self::OPTION, [ 'error' => $e->getMessage() ] + self::stored(), false );
			Logger::error( 'search_console_failed', 'The Search Console numbers could not be updated: ' . $e->getMessage(), '', Logger::exception_context( $e, [ 'action_needed' => ! Failure::temporary( $e ) ] ) );
		}
	}

	/** @return array{at:int,error:string,posts:array<int,array{clicks:int,impressions:int,position:float}>} */
	public static function stored(): array {
		return (array) get_option( self::OPTION, [] ) + [ 'at' => 0, 'error' => '', 'posts' => [] ];
	}

	/** The property to read: from the settings, or the address of this site. */
	public static function site(): string {
		return (string) Settings::get( 'gsc_site', '' ) ?: trailingslashit( (string) get_option( 'home' ) );
	}

	/**
	 * Reads and stores the numbers of every published article.
	 *
	 * @return int Articles with search data.
	 * @throws \RuntimeException When Google refuses the key or the property.
	 */
	public static function refresh(): int {
		$token = self::token();
		$end   = time() - 3 * DAY_IN_SECONDS; // Google needs 2 to 3 days to complete a day.
		$data  = Http::json(
			'POST',
			'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( self::site() ) . '/searchAnalytics/query',
			[ 'Content-Type' => 'application/json', 'Authorization' => "Bearer {$token}" ],
			[ 'startDate' => gmdate( 'Y-m-d', $end - ( self::DAYS - 1 ) * DAY_IN_SECONDS ), 'endDate' => gmdate( 'Y-m-d', $end ), 'dimensions' => [ 'page' ], 'rowLimit' => self::ROWS ],
			30,
			2,
			[ $token ]
		);

		$rows  = self::by_url( (array) ( $data['rows'] ?? [] ) );
		$ids   = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'meta_key' => '_shortsmith_video_id', 'posts_per_page' => -1, 'fields' => 'ids', 'lang' => '' ] ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$posts = [];
		foreach ( $ids as $id ) {
			$row = $rows[ self::url_key( (string) get_permalink( $id ) ) ] ?? null;
			if ( $row ) {
				$posts[ $id ] = $row;
			}
		}
		update_option( self::OPTION, [ 'at' => time(), 'error' => '', 'posts' => $posts ], false );
		return count( $posts );
	}

	/** API rows => numbers per page. Pure function. */
	public static function by_url( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$out[ self::url_key( (string) ( $row['keys'][0] ?? '' ) ) ] = [
				'clicks'      => (int) ( $row['clicks'] ?? 0 ),
				'impressions' => (int) ( $row['impressions'] ?? 0 ),
				'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
			];
		}
		return $out;
	}

	/** Google and WordPress can write the same address with another case of %D8 or without the last slash. */
	private static function url_key( string $url ): string {
		return rtrim( rawurldecode( $url ), '/' );
	}

	/**
	 * Articles just outside the best places: a better text helps these the most. Pure function.
	 *
	 * @param array<int,array{clicks:int,impressions:int,position:float}> $posts
	 * @return array<int,array{clicks:int,impressions:int,position:float}> Most impressions first, at most 10.
	 */
	public static function close_to_top( array $posts ): array {
		$posts = array_filter( $posts, static fn( $p ) => $p['position'] > 8 && $p['position'] <= 20 && $p['impressions'] >= 10 );
		uasort( $posts, static fn( $a, $b ) => $b['impressions'] <=> $a['impressions'] );
		return array_slice( $posts, 0, 10, true );
	}

	/** "12 clicks, 340 impressions, position 11.2" */
	public static function text( array $numbers ): string {
		return sprintf( '%s clicks, %s impressions, position %s', number_format_i18n( $numbers['clicks'] ), number_format_i18n( $numbers['impressions'] ), number_format_i18n( $numbers['position'], 1 ) );
	}

	/** Access token for the service account: a signed request instead of a login. */
	private static function token(): string {
		$key = json_decode( (string) Settings::get( 'gsc_key', '' ), true );
		if ( empty( $key['client_email'] ) || empty( $key['private_key'] ) ) {
			throw new Config_Error( 'The key is not a service account key. Paste the whole content of the JSON file from Google Cloud.' );
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			throw new Config_Error( 'PHP needs the OpenSSL extension for Search Console.' );
		}
		$now    = time();
		$claims = [ 'iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + HOUR_IN_SECONDS ];
		$jwt    = self::base64url( (string) wp_json_encode( [ 'alg' => 'RS256', 'typ' => 'JWT' ] ) ) . '.' . self::base64url( (string) wp_json_encode( $claims ) );
		if ( ! @openssl_sign( $jwt, $signature, $key['private_key'], OPENSSL_ALGO_SHA256 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Config_Error( 'The private key in the service account key cannot be read. Paste the JSON file again.' );
		}
		$jwt .= '.' . self::base64url( $signature );

		$data = Http::json( 'POST', self::TOKEN_URL, [ 'Content-Type' => 'application/x-www-form-urlencoded' ], http_build_query( [ 'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt ] ), 20, 2, [ $jwt ] );
		if ( empty( $data['access_token'] ) ) {
			throw new \RuntimeException( 'Google did not return an access token.' );
		}
		return (string) $data['access_token'];
	}

	private static function base64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}

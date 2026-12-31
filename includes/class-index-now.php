<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Tells Bing, Yandex, and other IndexNow search engines about new and updated articles. Google does not take part. */
class Index_Now {
	const HOOK     = 'shortsmith_indexnow';
	const OPTION   = 'shortsmith_indexnow_key';
	const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/** The language of a new article (and with it the URL) is set after the post is created. */
	const DELAY     = MINUTE_IN_SECONDS;
	const MAX_TRIES = 3;

	public static function boot(): void {
		add_action( 'transition_post_status', [ self::class, 'on_transition' ], 10, 3 );
		add_action( self::HOOK, [ self::class, 'send' ], 10, 2 );
		add_action( 'init', [ self::class, 'serve_key' ], 0 );
	}

	/** Also runs when a published article is updated. WordPress ignores the same event within 10 minutes. */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( 'publish' === $new_status && $post instanceof \WP_Post && self::wanted( $post->ID ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::HOOK, [ $post->ID ] );
		}
	}

	private static function wanted( int $post_id ): bool {
		return Settings::get( 'indexnow' )
			&& '' !== (string) get_post_meta( $post_id, '_shortsmith_video_id', true )
			&& get_option( 'blog_public' )
			&& '' !== (string) get_option( 'permalink_structure' ) // Without it the server never passes the key file URL to WordPress.
			&& 'production' === wp_get_environment_type()
			&& ! self::seo_plugin_sends();
	}

	private static function seo_plugin_sends(): bool {
		if ( in_array( 'instant-indexing', (array) get_option( 'rank_math_modules', [] ), true ) ) {
			return true;
		}
		return defined( 'WPSEO_PREMIUM_VERSION' ) && ! empty( ( (array) get_option( 'wpseo', [] ) )['enable_index_now'] );
	}

	public static function send( $post_id, $try = 1 ): void {
		$post_id = (int) $post_id;
		$try     = (int) $try;
		if ( 'publish' !== get_post_status( $post_id ) || ! self::wanted( $post_id ) ) {
			return;
		}
		$vid  = (string) get_post_meta( $post_id, '_shortsmith_video_id', true );
		$url  = (string) get_permalink( $post_id );
		$key  = self::key();
		$file = self::key_url( $url, $key );

		// Not Http::json(): a successful answer has no JSON body.
		$res  = wp_remote_post(
			self::ENDPOINT,
			[
				'timeout' => 15,
				'headers' => [ 'Content-Type' => 'application/json; charset=utf-8' ],
				'body'    => wp_json_encode( [ 'host' => (string) wp_parse_url( $url, PHP_URL_HOST ), 'key' => $key, 'keyLocation' => $file, 'urlList' => [ $url ] ] ),
			]
		);
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 === $code || 202 === $code ) {
			Logger::info( 'indexnow_sent', "Sent to IndexNow: {$url}", $vid );
			return;
		}

		$error = is_wp_error( $res ) ? $res->get_error_message() : "HTTP {$code}";
		$again = $try < self::MAX_TRIES && ( 0 === $code || 429 === $code || $code >= 500 );
		if ( $again ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::HOOK, [ $post_id, $try + 1 ] );
		}
		$hint = 403 === $code ? " The key file could not be verified: check that {$file} opens in a browser." : '';
		Logger::warning( 'indexnow_failed', "IndexNow did not accept {$url}: {$error}." . $hint . ( $again ? ' Tried again in about 1 hour.' : '' ), $vid );
	}

	/** The key is public: it only proves that the sender controls this site. */
	public static function key(): string {
		$key = (string) get_option( self::OPTION, '' );
		if ( '' === $key ) {
			$key = bin2hex( random_bytes( 16 ) );
			update_option( self::OPTION, $key, false );
		}
		return $key;
	}

	/** Answers /{key}.txt without writing a file to the site root. */
	public static function serve_key(): void {
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! preg_match( '#/([a-f0-9]{32})\.txt$#', $path, $m ) || ! Settings::get( 'indexnow' ) || get_option( self::OPTION ) !== $m[1] ) {
			return;
		}
		if ( wp_parse_url( self::home(), PHP_URL_PATH ) . "/{$m[1]}.txt" !== $path ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo $m[1]; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/** The key file must be on the host of the article: Polylang can use one domain per language. */
	private static function key_url( string $url, string $key ): string {
		$p = (array) wp_parse_url( $url );
		return ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ":{$p['port']}" : '' ) . wp_parse_url( self::home(), PHP_URL_PATH ) . "/{$key}.txt";
	}

	/** Not home_url(): Polylang adds the language to it. */
	private static function home(): string {
		return untrailingslashit( (string) get_option( 'home' ) );
	}
}

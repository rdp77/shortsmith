<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Featured images in the media library: a title card per article, or the YouTube thumbnail when a card is not possible. */
class Featured_Image {
	/** Attachment meta with the card's fingerprint. Only images made by this plugin have it. */
	const META = '_shortsmith_card';

	/** Post meta set while a card is being made. Still there later = PHP died at that article. */
	const RUNNING = '_shortsmith_card_running';

	private const YOUTUBE = 'https://i.ytimg.com/vi/';

	public static function boot(): void {
		add_filter( 'pll_copy_post_metas', [ self::class, 'skip_sync' ], 10, 3 );
	}

	/**
	 * Every article language has its own image, so Polylang must not sync it between translations.
	 *
	 * @param string[] $keys Meta keys Polylang is about to copy.
	 * @param bool     $sync True for a sync, false for the one-time copy to a new translation.
	 */
	public static function skip_sync( $keys, $sync, $from ): array {
		$own = $sync && ! empty( Settings::get( 'featured_image' ) ) && '' !== (string) get_post_meta( (int) $from, '_shortsmith_video_id', true );
		return $own ? array_diff( (array) $keys, [ '_thumbnail_id' ] ) : (array) $keys;
	}

	/** Changes whenever the card would look different. */
	public static function fingerprint( string $title, string $keyword, string $domain, string $video_id ): string {
		return sha1( implode( "\n", [ Title_Card::VERSION, $title, $keyword, $domain, $video_id ] ) );
	}

	/** Whether an attachment was downloaded from YouTube, based on its stored source URL. */
	public static function is_youtube( string $source_url ): bool {
		return str_starts_with( $source_url, self::YOUTUBE );
	}

	/** Attachment ID of a new card, or of the YouTube thumbnail, or 0. Never stops publishing. */
	public static function create( string $vid, string $title, string $keyword, string $lang_code ): int {
		Lock::touch();
		try {
			return self::card( $vid, $title, $keyword, $lang_code );
		} catch ( \Throwable $e ) {
			Logger::warning( 'title_card_failed', 'The title card could not be created, so the YouTube thumbnail is used: ' . $e->getMessage(), $vid, Logger::exception_context( $e ) );
		}
		$id = self::sideload_thumbnail( $vid, $title );
		self::set_language( $id, $lang_code );
		return $id;
	}

	/** @throws \RuntimeException When the card cannot be drawn or saved. */
	public static function card( string $vid, string $title, string $keyword, string $lang_code ): int {
		$alt     = sanitize_text_field( $title ); // As in the article title, without the card's replacements.
		$title   = Title_Card::text( $title );
		$keyword = Title_Card::text( $keyword );
		if ( ! Title_Card::covers( $title . $keyword ) ) {
			throw new \RuntimeException( 'The title or keyword has characters that the card font does not support.' );
		}
		$bytes = Title_Card::render( $title, $keyword, self::domain(), $vid );

		self::load_media_functions();
		$tmp = wp_tempnam( 'shortsmith-card' );
		if ( ! $tmp || strlen( $bytes ) !== file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			throw new \RuntimeException( 'The temporary image file could not be written.' );
		}
		$name = substr( sanitize_title( $title, 'card' ), 0, 100 ) . '.webp';
		$id   = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0, $title );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			throw new \RuntimeException( 'The card could not be added to the media library: ' . $id->get_error_message() );
		}

		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		update_post_meta( $id, self::META, self::fingerprint( $title, $keyword, self::domain(), $vid ) );
		self::set_language( $id, $lang_code );
		return $id;
	}

	/**
	 * Redraw a card whose title or keyword changed, and turn a YouTube thumbnail into a card. Any other image was
	 * chosen by the user and stays. When drawing fails, the current image stays and the next refresh tries again.
	 */
	public static function refresh( int $post_id, string $vid, string $title, string $keyword, string $lang_code ): void {
		$image = (int) get_post_thumbnail_id( $post_id );
		$old   = (string) get_post_meta( $image, self::META, true );
		if ( '' === $old && ! self::is_youtube( (string) get_post_meta( $image, '_source_url', true ) ) ) {
			return;
		}
		if ( self::fingerprint( Title_Card::text( $title ), Title_Card::text( $keyword ), self::domain(), $vid ) === $old ) {
			return;
		}
		Lock::touch();
		try {
			set_post_thumbnail( $post_id, self::card( $vid, $title, $keyword, $lang_code ) );
		} catch ( \Throwable $e ) {
			self::log_kept( $post_id, $vid, $e );
		}
	}

	/**
	 * Replace YouTube thumbnails on existing articles with cards, one batch in post ID order. Moving on by ID, also
	 * after a failure, is what makes repeated calls end. One article per call by default: when PHP dies, nothing else is lost.
	 *
	 * @param int $after Last post ID of the previous batch, 0 to start.
	 * @return array{replaced:int,failed:string[],next:int} next = the value for the following call, 0 when finished.
	 */
	public static function replace_old( int $after, int $limit = 1 ): array {
		global $wpdb;
		$ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
					JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_shortsmith_video_id'
					JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_thumbnail_id'
					JOIN {$wpdb->postmeta} s ON s.post_id = t.meta_value AND s.meta_key = '_source_url'
					WHERE p.ID > %d AND p.post_type = 'post' AND p.post_status NOT IN ('trash', 'auto-draft') AND s.meta_value LIKE %s
					ORDER BY p.ID LIMIT %d",
					$after,
					$wpdb->esc_like( self::YOUTUBE ) . '%',
					$limit
				)
			)
		);

		$replaced = 0;
		$failed   = [];
		foreach ( $ids as $id ) {
			if ( ! self::is_youtube( (string) get_post_meta( (int) get_post_thumbnail_id( $id ), '_source_url', true ) ) ) {
				continue;
			}
			$meta = static fn( $key ) => (string) get_post_meta( $id, $key, true );
			if ( '' !== $meta( self::RUNNING ) ) {
				delete_post_meta( $id, self::RUNNING );
				$failed[] = "#{$id}: PHP stopped while the card was being made, so this article was skipped.";
				Logger::warning( 'title_card_failed', "PHP stopped while the title card of post #{$id} was being made. The article was skipped and keeps its image.", $meta( '_shortsmith_video_id' ) );
				continue;
			}
			update_post_meta( $id, self::RUNNING, time() );
			try {
				set_post_thumbnail( $id, self::card( $meta( '_shortsmith_video_id' ), (string) get_post_field( 'post_title', $id, 'raw' ), $meta( '_shortsmith_focus_keyword' ), $meta( '_shortsmith_lang' ) ) );
				++$replaced;
			} catch ( \Throwable $e ) {
				$failed[] = "#{$id}: " . $e->getMessage();
				self::log_kept( $id, $meta( '_shortsmith_video_id' ), $e );
			}
			delete_post_meta( $id, self::RUNNING );
		}
		return [ 'replaced' => $replaced, 'failed' => $failed, 'next' => count( $ids ) === $limit ? (int) end( $ids ) : 0 ];
	}

	private static function log_kept( int $post_id, string $vid, \Throwable $e ): void {
		Logger::warning( 'title_card_failed', "The title card of post #{$post_id} could not be created, so its current image stays: " . $e->getMessage(), $vid, Logger::exception_context( $e ) );
	}

	private static function domain(): string {
		return (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	private static function set_language( int $id, string $lang_code ): void {
		if ( $id > 0 && Polylang_Bridge::active() && Polylang_Bridge::media_translated() ) {
			pll_set_post_language( $id, $lang_code );
		}
	}

	private static function load_media_functions(): void {
		if ( function_exists( 'media_handle_sideload' ) && function_exists( 'wp_tempnam' ) && function_exists( 'wp_generate_attachment_metadata' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/** Download the thumbnail into the media library (not a hotlink). Failure does not stop publishing. */
	private static function sideload_thumbnail( string $vid, string $alt ): int {
		self::load_media_functions();

		foreach ( [ 'maxresdefault', 'hqdefault' ] as $name ) {
			Lock::touch();
			$url  = self::YOUTUBE . "{$vid}/{$name}.jpg";
			$head = wp_remote_head( $url, [ 'timeout' => 10 ] );
			if ( is_wp_error( $head ) || 200 !== (int) wp_remote_retrieve_response_code( $head ) ) {
				continue;
			}
			$id = media_sideload_image( $url, 0, $alt, 'id' );
			if ( ! is_wp_error( $id ) ) {
				update_post_meta( (int) $id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
				return (int) $id;
			}
		}
		Logger::warning( 'thumbnail_failed', 'The thumbnail could not be downloaded, so the article has no featured image.', $vid );
		return 0;
	}
}

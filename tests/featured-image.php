<?php
/**
 * Featured_Image against a small in-memory WordPress. Loaded by tests/run.php.
 * The SQL of replace_old() is not covered: the fake database returns every article above the given ID.
 */

use Shortsmith\{Featured_Image, Title_Card};

/** Post meta, titles, and the switches the tests use to make things fail. */
class Fake_WP {
	public static array $meta   = [];
	public static array $titles = [];
	public static array $logs   = [];
	public static int $next_id  = 1000;
	public static bool $disk_full = false;

	public static function article( int $id, string $title, int $image ): void {
		self::$titles[ $id ] = $title;
		self::$meta[ $id ]   = [
			'_shortsmith_video_id'      => 'AAAAAAAAAAA',
			'_shortsmith_focus_keyword' => 'kunci',
			'_shortsmith_lang'          => 'id',
			'_thumbnail_id'             => $image,
		];
	}
}

$GLOBALS['wpdb'] = new class() {
	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $last_error = '';

	public function prepare( string $sql, ...$args ): array {
		return $args;
	}
	public function esc_like( string $s ): string {
		return $s;
	}
	public function get_col( array $args ): array {
		$ids = array_filter( array_keys( Fake_WP::$titles ), static fn( $id ) => $id > $args[0] );
		sort( $ids );
		return array_slice( $ids, 0, $args[2] );
	}
	public function insert( string $table, array $row ): int {
		Fake_WP::$logs[] = $row;
		return 1;
	}
};

function get_post_meta( $id, $key, $single = false ) {
	return Fake_WP::$meta[ $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	Fake_WP::$meta[ $id ][ $key ] = $value;
}
function delete_post_meta( $id, $key ) {
	unset( Fake_WP::$meta[ $id ][ $key ] );
}
function get_post_thumbnail_id( $id ) {
	return Fake_WP::$meta[ $id ]['_thumbnail_id'] ?? 0;
}
function set_post_thumbnail( $id, $image ) {
	Fake_WP::$meta[ $id ]['_thumbnail_id'] = $image;
}
function get_post_field( $field, $id, $context = 'display' ) {
	return Fake_WP::$titles[ $id ];
}
function home_url() {
	return 'https://www.example.com';
}
function wp_parse_url( $url, $part ) {
	return parse_url( $url, $part );
}
function sanitize_title( $s, $fallback = '' ) {
	return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' ) ?: $fallback;
}
function sanitize_text_field( $s ) {
	return trim( strip_tags( $s ) );
}
function wp_slash( $s ) {
	return $s;
}
function wp_json_encode( $v, $flags = 0 ) {
	return json_encode( $v, $flags );
}
function wp_tempnam( $name ) {
	return tempnam( sys_get_temp_dir(), $name );
}
function wp_delete_file( $file ) {
	unlink( $file );
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}
class WP_Error {
	public function get_error_message(): string {
		return 'disk full';
	}
}
function wp_generate_attachment_metadata() {} // Only has to exist: one of the functions Featured_Image looks for.
function media_handle_sideload( $file, $post_id, $desc = null ) {
	if ( Fake_WP::$disk_full ) {
		return new WP_Error();
	}
	unlink( $file['tmp_name'] );
	Fake_WP::$meta[ ++Fake_WP::$next_id ] = [ 'file' => $file['name'] ];
	return Fake_WP::$next_id;
}

$is_card = static fn( int $post ) => '' !== get_post_meta( get_post_thumbnail_id( $post ), Featured_Image::META );
$refresh = static fn( int $post, string $title ) => Featured_Image::refresh( $post, 'AAAAAAAAAAA', $title, 'kunci', 'id' );

// Images: 500 = YouTube thumbnail, 501 = chosen by the user.
Fake_WP::$meta[500] = [ '_source_url' => 'https://i.ytimg.com/vi/AAAAAAAAAAA/maxresdefault.jpg' ];
Fake_WP::$meta[501] = [];

// ---- Polylang sync
Fake_WP::article( 1, 'Judul', 501 );
t( 'featured: Polylang does not sync the image of an article', array_values( Featured_Image::skip_sync( [ 'a', '_thumbnail_id' ], true, 1 ) ), [ 'a' ] );
t( 'featured: Polylang still copies the image to a new translation', Featured_Image::skip_sync( [ 'a', '_thumbnail_id' ], false, 1 ), [ 'a', '_thumbnail_id' ] );
t( 'featured: other posts still sync their image', Featured_Image::skip_sync( [ 'a', '_thumbnail_id' ], true, 2 ), [ 'a', '_thumbnail_id' ] );

// ---- refresh()
$refresh( 1, 'Judul baru' );
t( 'refresh: an image chosen by the user stays', get_post_thumbnail_id( 1 ), 501 );
set_post_thumbnail( 1, 500 );
$refresh( 1, 'Judul' );
t( 'refresh: a YouTube thumbnail becomes a card', $is_card( 1 ), true );
$card = get_post_thumbnail_id( 1 );
$refresh( 1, 'Judul' );
t( 'refresh: same title keeps the card', get_post_thumbnail_id( 1 ), $card );
Fake_WP::$disk_full = true;
$refresh( 1, 'Judul baru' );
t( 'refresh: a failed redraw keeps the card', get_post_thumbnail_id( 1 ), $card );
t( 'refresh: a failed redraw is logged', end( Fake_WP::$logs )['event'], 'title_card_failed' );
Fake_WP::$disk_full = false;
$refresh( 1, 'Judul baru' );
t( 'refresh: the next refresh draws it again', get_post_thumbnail_id( 1 ) !== $card && $is_card( 1 ), true );

// ---- Alt text
$alt = static fn( string $title ) => get_post_meta( Featured_Image::card( 'AAAAAAAAAAA', $title, '', 'id' ), '_wp_attachment_image_alt' );
t( 'alt: a tag written in the title is kept', $alt( 'Memakai &lt;div&gt; di HTML' ), 'Memakai &lt;div&gt; di HTML' );
t( 'alt: same characters as the title', $alt( 'PHP 7 → 8' ), 'PHP 7 → 8' );

// ---- replace_old()
Fake_WP::$titles = [];
foreach ( [ 11 => 'Satu', 12 => 'よくある質問', 13 => 'Tiga', 14 => 'Empat', 15 => 'Lima' ] as $id => $title ) {
	Fake_WP::article( $id, $title, 500 );
}
set_post_thumbnail( 14, 501 );
update_post_meta( 13, Featured_Image::RUNNING, 1 ); // PHP died at this article in the previous request.
Fake_WP::$logs = [];

$r = Featured_Image::replace_old( 0, 2 );
t( 'replace: first batch', [ $r['replaced'], count( $r['failed'] ), $r['next'] ], [ 1, 1, 12 ] );
t( 'replace: a failure is logged', array_column( Fake_WP::$logs, 'event' ), [ 'title_card_failed' ] );
$r = Featured_Image::replace_old( 12, 2 );
t( 'replace: skips the article where PHP died', [ $r['replaced'], str_starts_with( $r['failed'][0] ?? '', '#13: ' ), $r['next'] ], [ 0, true, 14 ] );
$r = Featured_Image::replace_old( 14, 2 );
t( 'replace: last batch ends', [ $r['replaced'], $r['failed'], $r['next'] ], [ 1, [], 0 ] );
t( 'replace: an image chosen by the user stays', get_post_thumbnail_id( 14 ), 501 );
t( 'replace: no marker is left behind', array_filter( [ 11, 12, 13, 14, 15 ], static fn( $id ) => '' !== get_post_meta( $id, Featured_Image::RUNNING ) ), [] );
$r = Featured_Image::replace_old( 12, 1 );
t( 'replace: the skipped article is tried again on the next run', [ $r['replaced'], $is_card( 13 ) ], [ 1, true ] );

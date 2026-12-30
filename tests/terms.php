<?php
/** Terms: matching, limits, and creating categories and tags. Loaded by tests/run.php. */

use Shortsmith\Terms;

function remove_accents( $s ) {
	return $s;
}
function delete_transient( $key ) {
	return true;
}

// ---- Terms::find and Terms::pick
$site = [ 1 => 'Java', 2 => 'Tips Laravel', 3 => 'NodeJS', 4 => 'PHP', 5 => 'C', 6 => 'R&amp;D', 7 => 'PHP 7' ];
foreach ( [
	// Name, tag ID, category ID.
	[ 'JavaScript', null, null ],
	[ 'laravel-tips', 2, 2 ],
	[ 'Node.js', 3, 3 ],
	[ 'node js', 3, 3 ],
	[ 'php', 4, 4 ],
	[ 'PHP 8', null, 4 ],
	[ 'PHP 8.3', null, 4 ],
	[ 'PHP v8', null, 4 ],
	[ 'PHP8', null, 4 ],
	[ 'PHP 7', 7, 7 ],
	[ 'C++', null, null ],
	[ 'C#', null, null ],
	[ 'R&D', 6, 6 ],
	[ 'S3', null, null ],
	[ '🔥', null, null ],
] as [ $name, $tag, $cat ] ) {
	t( "terms: tag {$name}", Terms::find( $name, $site, 'post_tag' ), $tag );
	t( "terms: category {$name}", Terms::find( $name, $site, 'category' ), $cat );
}
t( 'terms: version 1.1 is not version 11', Terms::find( 'Laravel 1.1', [ 1 => 'Laravel 11' ], 'post_tag' ), null );
t( 'terms: same word order wins', Terms::find( 'Laravel Tips', [ 1 => 'Tips Laravel', 2 => 'Laravel Tips' ], 'post_tag' ), 2 );
t( 'terms: tags keep versions', Terms::pick( [ 'PHP 7', 'PHP 8' ], [], 'post_tag' ), [ 'PHP 7', 'PHP 8' ] );
t( 'terms: categories drop versions', Terms::pick( [ 'Laravel v11', 'Laravel 12' ], [], 'category' ), [ 'Laravel' ] );
t( 'terms: glued digits stay in a new name', Terms::pick( [ 'HTML5' ], [], 'category' ), [ 'HTML5' ] );
t( 'terms: 1 new category, indexes kept', Terms::pick( [ 'Baru', 'Lain', 'PHP' ], $site, 'category' ), [ 0 => 'Baru', 2 => 4 ] );
t( 'terms: 2 new tags', Terms::pick( [ 'a1x', 'b1x', 'c1x', 'Java' ], $site, 'post_tag' ), [ 0 => 'a1x', 1 => 'b1x', 3 => 1 ] );
t( 'terms: default tags come first and are not limited', Terms::pick( [ 'd1x', 'd2x', 'd3x', 'a1x', 'b1x', 'Java' ], $site, 'post_tag', 3 ), [ 'd1x', 'd2x', 'd3x', 'a1x', 'b1x' ] );
t( 'terms: same term once', Terms::pick( [ 'NodeJS', 'Node.js' ], $site, 'post_tag' ), [ 3 ] );
t( 'terms: empty and emoji names dropped', Terms::pick( [ '', '🔥', '#Java' ], $site, 'post_tag' ), [ 2 => 1 ] );

// ---- Terms::existing, for_prompt, and of_post against an in-memory WordPress
class Fake_Terms {
	/** @var array<int,array{name:string,slug:string,taxonomy:string,lang:string,group:int}> */
	public static array $rows  = [];
	public static array $posts = []; // Post ID => taxonomy => term IDs.
	public static string $error = '';

	public static function add( int $id, string $taxonomy, string $name, string $lang = '', int $group = 0 ): void {
		self::$rows[ $id ] = [ 'name' => $name, 'slug' => sanitize_title( $name ), 'taxonomy' => $taxonomy, 'lang' => $lang, 'group' => $group ?: $id ];
	}
}
function get_terms( $args ) {
	$rows = array_filter( Fake_Terms::$rows, static fn( $r ) => $r['taxonomy'] === $args['taxonomy'] && ( '' === $args['lang'] || $r['lang'] === $args['lang'] ) );
	return array_map( static fn( $r ) => $r['name'], $rows );
}
function get_the_terms( $post_id, $taxonomy ) {
	$ids = Fake_Terms::$posts[ $post_id ][ $taxonomy ] ?? [];
	return $ids ? array_map( static fn( $id ) => (object) [ 'term_id' => $id, 'name' => Fake_Terms::$rows[ $id ]['name'] ], $ids ) : false;
}

Fake_Terms::add( 1, 'category', 'R&amp;D' );
Fake_Terms::add( 2, 'post_tag', 'php' );
foreach ( range( 100, 350 ) as $i ) {
	Fake_Terms::add( $i, 'post_tag', "tag{$i}" );
}
Fake_Terms::$posts[ 7 ] = [ 'category' => [ 1 ] ];
$list = Terms::for_prompt( 'id' );
t( 'terms: names for the AI are plain text', $list['category'], [ 'R&D' ] );
t( 'terms: at most 200 tags for the AI, most used first', [ count( $list['post_tag'] ), $list['post_tag'][0] ], [ 200, 'php' ] );
t( 'terms: categories of a post', Terms::of_post( 7, 'category' ), [ 1 => 'R&D' ] );
t( 'terms: post without tags', Terms::of_post( 7, 'post_tag' ), [] );

// ---- Terms::resolve and Terms::translate
function wp_insert_term( $name, $taxonomy, $args = [] ) {
	if ( '' !== Fake_Terms::$error ) {
		return new class( Fake_Terms::$error ) extends WP_Error {
			public function __construct( private string $code ) {}
			public function get_error_message(): string {
				return $this->code;
			}
			public function get_error_data( $code = '' ) {
				return $code === $this->code ? 12 : null;
			}
		};
	}
	// Like WordPress: a taken slug is refused when any term, in any language, has the same name.
	$same = array_filter( Fake_Terms::$rows, static fn( $r ) => $r['taxonomy'] === $taxonomy && $r['name'] === $name );
	if ( $same && in_array( $args['slug'] ?? '', array_column( Fake_Terms::$rows, 'slug' ), true ) ) {
		return new class( (int) array_key_first( $same ) ) extends WP_Error {
			public function __construct( private int $id ) {}
			public function get_error_data( $code = '' ) {
				return $this->id;
			}
		};
	}
	$id = max( array_keys( Fake_Terms::$rows ) ) + 1;
	Fake_Terms::add( $id, $taxonomy, $name );
	Fake_Terms::$rows[ $id ]['slug'] = $args['slug'] ?? sanitize_title( $name );
	return [ 'term_id' => $id ];
}
function wp_unique_term_slug( $slug, $term ) {
	for ( $n = 2, $try = $slug; in_array( $try, array_column( Fake_Terms::$rows, 'slug' ), true ); $n++ ) {
		$try = "{$slug}-{$n}";
	}
	return $try;
}
function pll_set_term_language( $id, $lang ) {
	Fake_Terms::$rows[ $id ]['lang'] = $lang;
}
function pll_get_term_translations( $id ) {
	$group = array_filter( Fake_Terms::$rows, static fn( $r ) => $r['group'] === Fake_Terms::$rows[ $id ]['group'] );
	return array_flip( array_map( static fn( $r ) => $r['lang'], $group ) );
}
function pll_get_term( $id, $lang ) {
	return pll_get_term_translations( $id )[ $lang ] ?? 0;
}
function pll_save_term_translations( $ids ) {
	foreach ( $ids as $id ) {
		Fake_Terms::$rows[ $id ]['group'] = min( $ids );
	}
}
function reset_terms(): void {
	Fake_Terms::$rows  = [];
	Fake_Terms::$error = '';
	Fake_WP::$logs     = [];
	Fake_Terms::add( 10, 'category', 'Keamanan', 'id' );
	Fake_Terms::add( 11, 'category', 'Security', 'en' );
	Fake_Terms::add( 12, 'category', 'Laravel', 'id', 12 );
	Fake_Terms::add( 13, 'category', 'Laravel', 'en', 12 );
}

reset_terms();
t( 'resolve: reuses the term of the language', Terms::resolve( 'category', [ 'laravel' ], 'en' ), [ 13 ] );
t( 'resolve: creates nothing when it matches', count( Fake_Terms::$rows ), 4 );
t( 'resolve: creates in the language', Terms::resolve( 'post_tag', [ 'Middleware' ], 'id' ), [ 14 ] );
t( 'resolve: new term has language and slug', [ Fake_Terms::$rows[14]['lang'], Fake_Terms::$rows[14]['slug'] ], [ 'id', 'middleware-id' ] );
t( 'resolve: C++ and C# are two terms', Terms::resolve( 'post_tag', [ 'C++', 'C#' ], '' ), [ 15, 16 ] );

reset_terms();
Fake_Terms::$error = 'db_error';
t( 'resolve: a failed insert is skipped', Terms::resolve( 'category', [ 'Baru', 'Laravel' ], 'id' ), [ 1 => 12 ] );
t( 'resolve: a failed insert is logged', count( Fake_WP::$logs ), 1 );
Fake_Terms::$error = 'term_exists';
t( 'resolve: an existing term from the error is used', Terms::resolve( 'category', [ 'Baru' ], '' ), [ 12 ] );

reset_terms();
Terms::resolve( 'post_tag', [ 'C++', 'C#' ], 'id' );
$ids = Terms::resolve( 'post_tag', [ 'C++', 'C#' ], 'en' );
t( 'resolve: C++ and C# never borrow the term of another language', array_map( static fn( $id ) => Fake_Terms::$rows[ $id ]['lang'], $ids ), [ 'en', 'en' ] );

reset_terms();
t( 'translate: uses the linked translation', Terms::translate( [ 12 ], [ 'Anything' ], 'id', 'en', 1 ), [ 13 ] );
t( 'translate: fewer names than categories', Terms::translate( [ 12, 10 ], [], 'id', 'en', 2 ), [ 13 ] );
t( 'translate: a match is used', Terms::translate( [ 10 ], [ 'Security' ], 'id', 'en', 1 ), [ 11 ] );
t( 'translate: and linked', pll_get_term( 10, 'en' ), 11 );
t( 'translate: creates what is missing', Terms::translate( [ 10 ], [ 'Seguridad' ], 'id', 'es', 1 ), [ 14 ] );
t( 'translate: keeps the other translations', pll_get_term_translations( 14 ), [ 'id' => 10, 'en' => 11, 'es' => 14 ] );

reset_terms();
t( 'translate: a match that belongs to another category is used', Terms::translate( [ 10 ], [ 'Laravel' ], 'id', 'en', 1 ), [ 13 ] );
t( 'translate: but not linked again', pll_get_term( 13, 'id' ), 12 );
t( 'translate: same category once', Terms::translate( [ 12, 10 ], [ '', 'Laravel' ], 'id', 'en', 2 ), [ 13 ] );

reset_terms();
Fake_Terms::add( 20, 'category', 'Jaringan', 'id' );
t( 'translate: a skipped name never links the wrong category', Terms::translate( [ 20, 10, 12 ], [ 'Security', 'Laravel' ], 'id', 'en', 3 ), [ 2 => 13 ] );
t( 'translate: and leaves the categories unlinked', [ pll_get_term( 20, 'en' ), pll_get_term( 10, 'en' ) ], [ 0, 0 ] );
t( 'translate: two categories with one translation share it', Terms::translate( [ 10, 20 ], [ 'Seguridad', 'seguridad' ], 'id', 'es', 2 ), [ 21 ] );
t( 'translate: and only one term is created', count( Fake_Terms::$rows ), 6 );

// ---- Polylang_Bridge::repair keeps categories. Defined late: these functions turn Polylang on.
if ( ! function_exists( 'pll_set_post_language' ) ) {
	function pll_set_post_language( $id, $lang ) {}
	function pll_save_post_translations( $ids ) {}
	function pll_get_post_translations( $id ) {
		return [ 'en' => $id ];
	}
	function pll_languages_list( $args ) {
		return [ 'id', 'en' ];
	}
	function wp_set_post_categories( $id, $cats ) {
		Fake_Terms::$posts[ $id ]['category'] = $cats;
	}
}
reset_terms();
Fake_Terms::$posts = [ 5 => [ 'category' => [ 11, 12 ] ] ];
\Shortsmith\Polylang_Bridge::repair( [ 'en' => 5 ] );
t( 'repair: keeps categories, in the post language', Fake_Terms::$posts[5]['category'], [ 11, 13 ] );

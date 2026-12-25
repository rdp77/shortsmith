<?php
/** Terms: matching, limits, and creating categories and tags. Loaded by tests/run.php. */

use Shortsmith\Terms;

function remove_accents( $s ) {
	return $s;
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

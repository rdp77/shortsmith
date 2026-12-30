<?php
/** Links inside articles and focus keywords that are already used. Loaded by tests/run.php. */

use Shortsmith\{Auto_Links, Prompt, Quality_Gate};

$url  = static fn( int $id ): string => $id ? "https://a.com/{$id}" : '';
$link = static fn( string $html, array $keywords ) => Auto_Links::apply( $html, $keywords, $url );

t( 'links: first match only, original case kept', $link( '<p>Pakai Laravel Queue. Laravel queue cepat.</p>', [ 'laravel queue' => 1 ] ), '<p>Pakai <a href="https://a.com/1">Laravel Queue</a>. Laravel queue cepat.</p>' );
foreach ( [ '<h2>Redis</h2>', '<a href="/x">redis <em>cache</em></a>', '<pre><code>redis</code></pre>', '<section class="shortsmith-faq"><p>redis</p></section>', '<img alt="redis">', '<!-- redis -->' ] as $html ) {
	t( "links: untouched {$html}", $link( $html, [ 'redis' => 1 ] ), $html );
}
t( 'links: text after a skipped element', $link( '<h2>Redis</h2><p>redis</p>', [ 'redis' => 1 ] ), '<h2>Redis</h2><p><a href="https://a.com/1">redis</a></p>' );
t( 'links: whole words only', $link( '<p>redistribusi</p>', [ 'redis' => 1 ] ), '<p>redistribusi</p>' );
t( 'links: not inside an entity', $link( '<p>a &amp; b</p>', [ 'amp' => 1 ] ), '<p>a &amp; b</p>' );
t( 'links: longest keyword wins', $link( '<p>laravel queue worker</p>', [ 'laravel queue' => 1, 'laravel queue worker' => 2 ] ), '<p><a href="https://a.com/2">laravel queue worker</a></p>' );
t( 'links: keyword without a target protects its phrase', $link( '<p>laravel queue</p>', [ 'queue' => 1, 'laravel queue' => 0 ] ), '<p>laravel queue</p>' );
t( 'links: at most 3', substr_count( $link( '<p>satu dua tiga empat</p>', [ 'satu' => 1, 'dua' => 2, 'tiga' => 3, 'empat' => 4 ] ), '<a ' ), 3 );
t( 'links: special characters', $link( '<p>Belajar C++ dan Q&amp;A</p>', [ 'c++' => 1, 'q&a' => 2 ] ), '<p>Belajar <a href="https://a.com/1">C++</a> dan <a href="https://a.com/2">Q&amp;A</a></p>' );
t( 'links: language without spaces', $link( '<p>学习数据库优化方法</p>', [ '数据库优化' => 1 ] ), '<p>学习<a href="https://a.com/1">数据库优化</a>方法</p>' );
t( 'links: number as keyword', $link( '<p>Tahun 2026</p>', [ '2026' => 1 ] ), '<p>Tahun <a href="https://a.com/1">2026</a></p>' );
t( 'links: no keywords', $link( '<p>x</p>', [] ), '<p>x</p>' );

$used = static fn( array $keywords ) => Quality_Gate::keyword( 'Laravel Queue', 'Cara Pakai Laravel Queue', 'Laravel queue membantu.', $keywords );
t( 'keyword: used by another article', $used( [ 'redis', 'laravel-queue' ] ), [ 'focus keyword "Laravel Queue" is already used by another article, choose a different one' ] );
t( 'keyword: a longer one is different', $used( [ 'laravel queue worker' ] ), [] );
$issues = Quality_Gate::check( $art_id, 'id', 120, true, '', [ 'Fitur' ] );
t( 'gate: used keyword fails', count( $issues ) === 1 && str_contains( $issues[0], 'already used' ), true );
t( 'gate: plain mode ignores used keywords', Quality_Gate::check( $art_id, 'id', 120, false, '', [ 'Fitur' ] ), [] );
t( 'prompt: used keywords listed', str_contains( Prompt::user( [ 'video_id' => 'A', 'title' => 'T' ], 'x', '', null, [ 'id' ], [ 'keywords' => [ 'laravel queue' ] ] ), "<used_keywords>\n[\"laravel queue\"]" ), true );

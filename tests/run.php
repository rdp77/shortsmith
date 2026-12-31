<?php
/**
 * Simple tests without WordPress: php tests/run.php
 * Covers the RSS parser, duration, AI output, quality gate, FAQ schema, duplicate detection, schedule, and error grouping.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'SHORTSMITH_DIR', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
require SHORTSMITH_DIR . 'includes/autoload.php';

// Minimal options stub (no WordPress): every value = default until a test sets it.
$options = [];
function get_option( $key, $default = false ) {
	return $GLOBALS['options'][ $key ] ?? $default;
}

use Shortsmith\{Youtube, Output_Parser, Quality_Gate, Schema, Pipeline, Duplicate_Detector, Scheduler, Notifier, Changelog, Supadata, Plain_Article, Polylang_Bridge, Languages, Prompt, Title, Title_Card, Featured_Image};

$pass = 0;
$fail = 0;

function t( string $name, $actual, $expected ): void {
	global $pass, $fail;
	if ( $actual === $expected ) {
		++$pass;
		return;
	}
	++$fail;
	echo "FAIL: {$name}\n  expected: " . var_export( $expected, true ) . "\n  actual  : " . var_export( $actual, true ) . "\n";
}

function throws( string $name, callable $fn ): void {
	try {
		$fn();
		t( $name, 'did not throw', 'throws' );
	} catch ( \Throwable $e ) {
		t( $name, true, true );
	}
}

// ---- Youtube::parse_duration
t( 'duration 59 seconds', Youtube::parse_duration( 'PT59S' ), 59 );
t( 'duration 1m5s', Youtube::parse_duration( 'PT1M5S' ), 65 );
t( 'duration 3 minutes = Shorts limit', Youtube::parse_duration( 'PT3M' ), 180 );
t( 'duration 1 hour', Youtube::parse_duration( 'PT1H' ), 3600 );
t( 'duration live P0D', Youtube::parse_duration( 'P0D' ), 0 );
t( 'duration garbage', Youtube::parse_duration( 'abc' ), 0 );

// ---- Youtube::parse_feed
$xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns="http://www.w3.org/2005/Atom">
 <entry><id>yt:video:AAAAAAAAAAA</id><yt:videoId>AAAAAAAAAAA</yt:videoId><title>Tips Laravel</title><published>2026-11-20T10:00:00+00:00</published></entry>
 <entry><id>yt:video:BBBBBBBBBBB</id><yt:videoId>BBBBBBBBBBB</yt:videoId><title>Cloudflare &amp; Turnstile</title><published>2026-11-25T08:30:00+00:00</published></entry>
</feed>
XML;
$feed = Youtube::parse_feed( $xml );
t( 'feed: entry count', count( $feed ), 2 );
t( 'feed: video id', $feed[0]['video_id'], 'AAAAAAAAAAA' );
t( 'feed: title decoded', $feed[1]['title'], 'Cloudflare & Turnstile' );
t( 'feed: UTC date', $feed[1]['published'], '2026-11-25 08:30:00' );
throws( 'feed: broken XML throws', fn() => Youtube::parse_feed( '<feed><entry>' ) );

// ---- Output_Parser
$good = [
	'title'            => 'Cara aman upload',
	'slug'             => 'cara-aman-upload',
	'meta_description' => 'Ringkas.',
	'summary'          => 'Ringkasan.',
	'content_html'     => '<p>Isi artikel.</p>',
	'faq'              => [ [ 'question' => 'Apa?', 'answer' => 'Ini.' ], [ 'q' => '', 'a' => 'kosong' ] ],
	'tags'             => [ 'a', 'b', [ 'nested' ], 'c', 'd', 'e', 'f' ],
];
$json   = json_encode( [ 'id' => $good, 'en' => $good ] );
$parsed = Output_Parser::parse( "```json\n{$json}\n```" );
t( 'parser: fence stripped', $parsed['id']['title'], 'Cara aman upload' );
t( 'parser: alias question/answer', $parsed['id']['faq'], [ [ 'q' => 'Apa?', 'a' => 'Ini.' ] ] );
t( 'parser: max 5 tags and arrays dropped', $parsed['en']['tags'], [ 'a', 'b', 'c', 'd', 'e' ] );
throws( 'parser: en section missing', fn() => Output_Parser::parse( json_encode( [ 'id' => $good ] ) ) );
throws( 'parser: not JSON', fn() => Output_Parser::parse( 'maaf, tidak bisa' ) );
throws( 'parser: empty content', fn() => Output_Parser::normalize( [ 'id' => [ 'title' => 'x' ] + $good, 'en' => [ 'content_html' => '' ] + $good ] ) );

// ---- Quality_Gate
$para    = '<p>' . str_repeat( 'Kamu bisa menggunakan fitur ini untuk membuat aplikasi yang lebih aman dan cepat. ', 4 ) . '</p>';
$flat_id = '<p>' . str_repeat( 'Kamu bisa menggunakan fitur ini untuk membuat aplikasi yang lebih aman dan cepat. ', 12 ) . '</p>';
$long_id = '<p>Pembuka singkat.</p><h2>Langkah pertama</h2>' . $para . '<h2>Konfigurasi dasar</h2>' . $para . '<h2>Kesimpulan akhir</h2>' . $para;
$art_id  = [ 'title' => 'Judul fitur aman', 'focus_keyword' => 'fitur', 'meta_description' => 'Meta', 'summary' => 'Ringkasan', 'content_html' => $long_id, 'faq' => array_fill( 0, 3, [ 'q' => 'q', 'a' => 'a' ] ) ];
t( 'gate: good article passes', Quality_Gate::check( $art_id, 'id', 120 ), [] );
t( 'gate: wrong language detected', (bool) array_filter( Quality_Gate::check( $art_id, 'en', 120 ), fn( $m ) => str_contains( $m, 'wrong language' ) ), true );
t( 'gate: too short', (bool) array_filter( Quality_Gate::check( [ 'content_html' => '<p>Pendek saja.</p>' ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'only' ) ), true );
t( 'gate: fewer than 3 FAQs', (bool) array_filter( Quality_Gate::check( [ 'faq' => [] ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'FAQ' ) ), true );
t( 'gate: model refusal', (bool) array_filter( Quality_Gate::check( [ 'summary' => 'Maaf, saya tidak dapat menonton video ini.' ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'refusal' ) ), true );
t( 'gate: word count ignores tags', Quality_Gate::word_count( Quality_Gate::plain( '<p>satu</p><p>dua</p>' ) ), 2 );

// ---- Schema (FAQ)
$node = Schema::faq( [ [ 'q' => '<b>Apa?</b>', 'a' => 'Ini.' ], [ 'q' => '', 'a' => 'x' ] ] );
t( 'schema: type', $node['@type'], 'FAQPage' );
t( 'schema: empty items dropped and tags stripped', $node['mainEntity'][0]['name'], 'Apa?' );
t( 'schema: empty yields null', Schema::faq( [] ), null );
$ld = Schema::json_ld( Schema::faq( [ [ 'q' => 'Q', 'a' => 'A </script><script>alert(1)</script>' ] ] ) );
t( 'schema: safe from script close', str_contains( $ld, '</script>' ), false );
t( 'schema: JSON valid', json_decode( $ld, true )['@context'], 'https://schema.org' );

// ---- Duplicate_Detector
t( 'dup: normalize', Duplicate_Detector::normalize( ' Tips  Laravel!! ' ), 'tips laravel' );
t( 'dup: identical titles', Duplicate_Detector::similarity( 'tips laravel', 'tips laravel' ), 1.0 );
t( 'dup: similar titles pass threshold', Duplicate_Detector::similarity( 'cara upload foto base64 di flutter', 'cara upload foto base64 di flutter 2' ) >= Duplicate_Detector::SIMILARITY_THRESHOLD, true );
t( 'dup: different titles below threshold', Duplicate_Detector::similarity( 'tips laravel', 'resep nasi goreng' ) < Duplicate_Detector::SIMILARITY_THRESHOLD, true );

// ---- Scheduler::next_run_timestamp (Monday 30 Nov 2026 10:00 WIB)
$tz  = new DateTimeZone( 'Asia/Jakarta' );
$now = new DateTimeImmutable( '2026-11-30 10:00:00', $tz );
$fmt = fn( int $ts ) => ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d H:i' );
t( 'schedule: Monday 07:00 already passed -> next Monday', $fmt( Scheduler::next_run_timestamp( $now, 1, 7 ) ), '2026-12-07 07:00' );
t( 'schedule: Monday 12:00 not yet passed -> today', $fmt( Scheduler::next_run_timestamp( $now, 1, 12 ) ), '2026-11-30 12:00' );
t( 'schedule: Wednesday 07:00', $fmt( Scheduler::next_run_timestamp( $now, 3, 7 ) ), '2026-12-02 07:00' );
t( 'schedule: Sunday 23:00', $fmt( Scheduler::next_run_timestamp( $now, 0, 23 ) ), '2026-12-06 23:00' );

// ---- Notifier::group_key
t( 'notifier: same error on different videos grouped', Notifier::group_key( 'process_failed', 'Gagal memproses video: HTTP 401: API key not valid' ), Notifier::group_key( 'process_failed', 'Gagal memproses video: HTTP 401: API key not valid' ) );
t( 'notifier: video ID normalized', Notifier::group_key( 'e', 'Video dQw4w9WgXcQ gagal' ), Notifier::group_key( 'e', 'Video aBcDeFgHiJk gagal' ) );
t( 'notifier: different events not grouped', Notifier::group_key( 'a', 'x' ) !== Notifier::group_key( 'b', 'x' ), true );


// ---- Changelog::to_html
$html = Changelog::to_html( "# Changelog\n\n## [0.2.0] - 2026-12-01\n\n### Added\n- Tombol **tes** untuk `AI`\n- Link [web](https://ravidwiputra.web.id)\n\nParagraf <script>x</script>" );
t( 'changelog: title h2', str_contains( $html, '<h2>Changelog</h2>' ), true );
t( 'changelog: version h3', str_contains( $html, '<h3>[0.2.0] - 2026-12-01</h3>' ), true );
t( 'changelog: section h4', str_contains( $html, '<h4>Added</h4>' ), true );
t( 'changelog: bold and code', str_contains( $html, '<strong>tes</strong>' ) && str_contains( $html, '<code>AI</code>' ), true );
t( 'changelog: link https', str_contains( $html, 'href="https://ravidwiputra.web.id"' ), true );
t( 'changelog: raw HTML escaped', str_contains( $html, '<script>' ), false );
t( 'changelog: lists closed', substr_count( $html, '<ul>' ), substr_count( $html, '</ul>' ) );

// ---- Supadata::normalize and clean
$r = Supadata::normalize( [ 'content' => 'Halo [Music] dunia &amp; semua >> ya', 'lang' => 'ID' ] );
t( 'supadata: text cleaned', $r['text'], 'Halo dunia & semua ya' );
t( 'supadata: language lowercased', $r['lang'], 'id' );
t( 'supadata: word count', $r['words'], 5 );
t( 'supadata: segment array content joined', Supadata::normalize( [ 'content' => [ [ 'text' => 'satu', 'offset' => 0 ], [ 'text' => 'dua' ] ], 'lang' => 'en' ] )['text'], 'satu dua' );
throws( 'supadata: error without content throws', fn() => Supadata::normalize( [ 'error' => 'transcript-unavailable', 'message' => 'tidak ada caption' ] ) );
throws( 'supadata: empty content throws', fn() => Supadata::normalize( [ 'content' => '', 'lang' => 'id' ] ) );
throws( 'supadata: empty array throws', fn() => Supadata::normalize( [ 'content' => [] ] ) );
t( 'supadata: readable error message', ( function () { try { Supadata::normalize( [ 'error' => 'x', 'message' => 'tidak ada caption' ] ); } catch ( \Throwable $e ) { return $e->getMessage(); } } )(), 'Supadata: tidak ada caption' );

// ---- Plain_Article
$sent = implode( ' ', array_map( fn( $i ) => "Kalimat nomor {$i} dalam transkrip.", range( 1, 9 ) ) );
t( 'plain: 9 sentences become 3 paragraphs (4,4,1)', count( Plain_Article::paragraphs( $sent ) ), 3 );
$nopunct = implode( ' ', array_fill( 0, 100, 'kata' ) );
$chunks  = Plain_Article::paragraphs( $nopunct );
t( 'plain: no punctuation split every 45 words', array_map( fn( $c ) => str_word_count( $c ), $chunks ), [ 45, 45, 10 ] );
$art = Plain_Article::build( 'Judul', '<b>x</b> halo dunia.' );
t( 'plain: HTML escaped', str_contains( $art['content_html'], '&lt;b&gt;' ), true );
t( 'plain: no FAQ or tags', [ $art['faq'], $art['tags'], $art['summary'] ], [ [], [], '' ] );
t( 'plain: meta description max 155', mb_strlen( Plain_Article::build( 'J', str_repeat( 'kata ', 80 ) )['meta_description'] ) <= 155, true );
t( 'plain: no FAQ passes gate when require_faq=false', Quality_Gate::check( [ 'faq' => [] ] + $art_id, 'id', 120, false ), [] );
t( 'plain: no FAQ fails gate when require_faq=true', (bool) array_filter( Quality_Gate::check( [ 'faq' => [] ] + $art_id, 'id', 120, true ), fn( $m ) => str_contains( $m, 'FAQ' ) ), true );

// ---- Quality_Gate::structure (heading)
$good_html = '<p>Intro.</p><h2>Langkah awal</h2><p>a</p><h3>Detail</h3><p>b</p><h2>Konfigurasi server</h2><p>c</p><h2>Kesimpulan</h2><p>d</p>';
t( 'heading: good structure has no issues', Quality_Gate::structure( $good_html, 3 ), [] );
t( 'heading: fewer than minimum H2', (bool) array_filter( Quality_Gate::structure( '<p>x</p><h2>Satu</h2><p>y</p>', 3 ), fn( $m ) => str_contains( $m, 'only 1 <h2>' ) ), true );
t( 'heading: H1 forbidden', (bool) array_filter( Quality_Gate::structure( '<h1>Judul</h1><h2>A</h2><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, '<h1>' ) ), true );
t( 'heading: H3 before H2', (bool) array_filter( Quality_Gate::structure( '<h3>Dulu</h3><h2>A</h2><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, 'before' ) ), true );
t( 'heading: duplicate detected', (bool) array_filter( Quality_Gate::structure( '<h2>Sama</h2><h2>sama</h2><h2>Lain</h2>', 3 ), fn( $m ) => str_contains( $m, 'duplicate' ) ), true );
t( 'heading: empty detected', (bool) array_filter( Quality_Gate::structure( '<h2> </h2><h2>A</h2><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, 'empty heading' ) ), true );
t( 'gate: strict flags heading structure', (bool) array_filter( Quality_Gate::check( [ 'content_html' => $flat_id ] + $art_id, 'id', 120, true ), fn( $m ) => str_contains( $m, 'structure' ) ), true );
t( 'gate: non-strict skips heading check', (bool) array_filter( Quality_Gate::check( [ 'content_html' => $flat_id ] + $art_id, 'id', 120, false ), fn( $m ) => str_contains( $m, 'structure' ) ), false );

// ---- Polylang_Bridge::resolve_in
$pll = [
	[ 'slug' => 'id', 'locale' => 'id_ID', 'name' => 'Indonesia' ],
	[ 'slug' => 'english', 'locale' => 'en_US', 'name' => 'English' ],
];
t( 'polylang: exact slug match', Polylang_Bridge::resolve_in( $pll, 'id', 'id' ), 'id' );
t( 'polylang: en matches via locale (different slug)', Polylang_Bridge::resolve_in( $pll, 'en', 'en' ), 'english' );
t( 'polylang: case-insensitive code', Polylang_Bridge::resolve_in( $pll, 'ID', 'id' ), 'id' );
t( 'polylang: language missing', Polylang_Bridge::resolve_in( $pll, 'fr', 'fr' ), null );
t( 'polylang: slug with iso prefix', Polylang_Bridge::resolve_in( [ [ 'slug' => 'en-gb', 'locale' => '', 'name' => 'UK' ] ], 'en', 'en' ), 'en-gb' );
t( 'polylang: empty list', Polylang_Bridge::resolve_in( [], 'en', 'en' ), null );

// ---- Languages
t( 'languages: parse and normalize', Languages::parse( ' ID, en ;ms, xx!, en, abcd ' ), [ 'id', 'en', 'ms' ] );
t( 'languages: max 6', count( Languages::parse( 'id,en,ms,ar,ja,ko,es,fr' ) ), 6 );
t( 'languages: parse empty', Languages::parse( '' ), [] );
t( 'languages: default targets', Languages::targets(), [ 'id', 'en' ] );
t( 'languages: missing ones', Languages::missing( [ 'id', 'en', 'ms' ], [ 'id' => 5 ] ), [ 'en', 'ms' ] );
t( 'languages: all present', Languages::missing( [ 'id', 'en' ], [ 'id' => 5, 'en' => 6 ] ), [] );
t( 'languages: post ID 0 counts as missing', Languages::missing( [ 'id', 'en' ], [ 'id' => 5, 'en' => 0 ] ), [ 'en' ] );
t( 'languages: posts_map from posts_json', Languages::posts_map( [ 'posts_json' => '{"id":5,"en":6,"ms":0}' ] ), [ 'id' => 5, 'en' => 6 ] );
t( 'languages: posts_map from legacy columns', Languages::posts_map( [ 'post_id_id' => 5, 'post_id_en' => 0 ] ), [ 'id' => 5 ] );
t( 'languages: posts_map empty', Languages::posts_map( [] ), [] );
t( 'languages: name', [ Languages::name( 'id' ), Languages::name( 'xx' ) ], [ 'Indonesian', 'XX' ] );

// ---- Output_Parser multiple languages
$three = json_encode( [ 'id' => $good, 'en' => $good, 'ms' => $good ] );
t( 'parser: three languages', array_keys( Output_Parser::parse( $three, [ 'id', 'en', 'ms' ] ) ), [ 'id', 'en', 'ms' ] );
throws( 'parser: requested language missing from output', fn() => Output_Parser::parse( json_encode( [ 'id' => $good, 'en' => $good ] ), [ 'id', 'en', 'ms' ] ) );
t( 'parser: only requested languages', array_keys( Output_Parser::parse( $three, [ 'en' ] ) ), [ 'en' ] );

// ---- Dynamic prompt
$sys = Prompt::system( [ 'id', 'en', 'ms' ] );
t( 'prompt: schema includes every language', str_contains( $sys, '"ms":{"title"' ) && str_contains( $sys, '"id":{"title"' ), true );
t( 'prompt: language name mentioned', str_contains( $sys, 'Malay' ), true );
t( 'prompt: placeholders replaced', preg_match( '/\{(MIN|MAX|TASK|SCHEMA)\}/', $sys ), 0 );
t( 'prompt: heading structure rule present', str_contains( $sys, '<h2>' ) && str_contains( $sys, 'TANPA heading' ), true );
t( 'prompt: complete-languages mode', str_contains( Prompt::system( [ 'en' ], true ), 'adaptasi alami' ), true );
t( 'prompt: normal mode does not mention source article', str_contains( Prompt::system( [ 'en' ], false ), 'adaptasi alami' ), false );
$usr = Prompt::user( [ 'video_id' => 'AAAAAAAAAAA', 'title' => 'T' ], 'isi transkrip', '', [ 'lang' => 'id', 'title' => 'Judul sumber', 'content_html' => '<h2>A</h2>', 'faq' => [ [ 'q' => 'Q?', 'a' => 'A.' ] ] ] );
t( 'prompt: source article and transcript in user prompt', str_contains( $usr, '<source_article>' ) && str_contains( $usr, 'Judul sumber' ) && str_contains( $usr, '<transcript>' ), true );
t( 'prompt: never mentions an attached video', str_contains( Prompt::user( [ 'video_id' => 'AAAAAAAAAAA', 'title' => 'T' ], '' ), 'video yang dilampirkan' ), false );
t( 'prompt: humanizer rules present', str_contains( $sys, 'humanizer' ) && str_contains( $sys, 'bukan X, tapi Y' ), true );
t( 'prompt: SEO minimum enforced even if old setting is lower', str_contains( $sys, 'minimal 600 kata' ), true );
t( 'settings: SEO lower bound', Shortsmith\Settings::min_words() >= Shortsmith\Settings::SEO_MIN_WORDS, true );

// ---- Lock: lock goes stale after TTL without a heartbeat
t( 'lock: no lock (0) counts as stale', Shortsmith\Lock::is_stale( 0, 1000000 ), true );
t( 'lock: fresh heartbeat still alive', Shortsmith\Lock::is_stale( 1000000, 1000000 + 60 ), false );
t( 'lock: past TTL is stale', Shortsmith\Lock::is_stale( 1000000, 1000000 + Shortsmith\Lock::TTL ), true );

// ---- Logger::exception_context
$ctx = Shortsmith\Logger::exception_context( new \RuntimeException( 'x', 429 ), [ 'step' => 'generate_ai' ] );
t( 'log: exception class', $ctx['exception'], 'RuntimeException' );
t( 'log: HTTP code', $ctx['code'], 429 );
t( 'log: step included', $ctx['step'], 'generate_ai' );
t( 'log: relative location without server path', str_starts_with( $ctx['location'], 'run.php:' ), true );

// ---- Settings::schema is cached but content is identical
t( 'settings: schema cache consistent', Shortsmith\Settings::schema() === Shortsmith\Settings::schema(), true );
t( 'settings: secret keys', in_array( 'youtube_api_key', Shortsmith\Settings::secret_keys(), true ), true );


// ---- v0.7: discovery via uploads playlist
$pl = Youtube::parse_playlist( [ 'items' => [
	[ 'snippet' => [ 'title' => 'Baru', 'publishedAt' => '2026-12-20T09:00:00Z' ], 'contentDetails' => [ 'videoId' => 'CCCCCCCCCCC', 'videoPublishedAt' => '2026-12-19T08:00:00Z' ] ],
	[ 'snippet' => [ 'title' => 'Tanpa ID' ], 'contentDetails' => [] ],
] ] );
t( 'playlist: entries without a video ID are skipped', count( $pl ), 1 );
t( 'playlist: video publish date preferred over playlist date', $pl[0]['published'], '2026-12-19 08:00:00' );

// ---- v0.8: multiple channels
$uc = 'UC' . str_repeat( 'a', 22 );
t( 'channels: single legacy ID', Youtube::parse_channels( $uc ), [ $uc ] );
t( 'channels: ID, handle, and URLs, deduplicated', Youtube::parse_channels( "{$uc}\r\n@satu, https://www.youtube.com/@dua/shorts\nhttps://youtube.com/channel/{$uc}?x=1\n" ), [ $uc, '@satu', '@dua' ] );
t( 'channels: empty', Youtube::parse_channels( " \n" ), [] );
t( 'channels: valid ID needs no lookup', Youtube::resolve_channel( $uc, '' ), $uc );
throws( 'channels: unrecognized entry is reported', fn() => Youtube::resolve_channel( 'bukan-channel', '' ) );

// ---- v0.8.1: Shorts detection
t( 'probe: 200 is a Short', Youtube::parse_probe( 200, '' ), true );
t( 'probe: redirect to watch is a regular video', Youtube::parse_probe( 303, 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ), false );
t( 'probe: consent redirect is unknown', Youtube::parse_probe( 302, 'https://consent.youtube.com/m?continue=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3Dx' ), null );
t( 'probe: rate limit and missing video are unknown', [ Youtube::parse_probe( 429, '' ), Youtube::parse_probe( 404, '' ) ], [ null, null ] );
t( 'probe: over 180 seconds needs no request', Youtube::probe_short( 'AAAAAAAAAAA', 181 ), false );
t( 'guess: short landscape video is not a Short', Youtube::looks_short( [ 'duration' => 60, 'landscape' => true ] ), false );
t( 'guess: short portrait video is a Short', Youtube::looks_short( [ 'duration' => 60, 'landscape' => false ] ), true );

// ---- v0.7: languages without spaces, script detection
t( 'words: Chinese characters converted to words', Quality_Gate::word_count( str_repeat( '这是一个测试', 100 ), 'zh' ), 300 );
t( 'words: Latin text unchanged without language', Quality_Gate::word_count( 'satu dua tiga' ), 3 );
t( 'lang: Japanese needs kana', [ Quality_Gate::language_matches( 'これはテストです。日本語の文章。', 'ja' ), Quality_Gate::language_matches( '这是中文文章内容', 'ja' ) ], [ true, false ] );
t( 'lang: Arabic script', Quality_Gate::language_matches( 'هذا نص عربي للاختبار', 'ar' ), true );
t( 'lang: English text rejected for Spanish', Quality_Gate::language_matches( 'This is the guide for you and it is on the page with the tools you can use.', 'es' ), false );
t( 'lang: Spanish text accepted for Spanish', Quality_Gate::language_matches( 'Esta es la guía para configurar el servidor y proteger el formulario de contacto.', 'es' ), true );
t( 'labels: localized and English fallback', [ Languages::label( 'ja', 'faq' ), Languages::label( 'xx', 'faq' ) ], [ 'よくある質問', 'Frequently asked questions' ] );

// ---- v0.7: SEO and hierarchy checks
t( 'seo: keyword in title and intro passes', Quality_Gate::keyword( 'Laravel Queue', 'Cara Pakai Laravel Queue', 'Laravel queue membantu menjalankan job.' ), [] );
t( 'seo: missing keyword reported twice', count( Quality_Gate::keyword( 'Laravel Queue', 'Judul lain', 'Isi lain.' ) ), 2 );
t( 'seo: punctuation ignored', Quality_Gate::keyword( 'laravel-12', 'Fitur Laravel 12', 'Di Laravel 12 ada fitur baru.' ), [] );
t( 'seo: empty keyword fails', Quality_Gate::keyword( '', 'T', 'x' ), [ 'focus keyword is empty' ] );
t( 'heading: body must open with a paragraph', (bool) array_filter( Quality_Gate::structure( '<h2>A</h2><p>x</p><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, 'opening paragraph' ) ), true );
t( 'heading: h4 rejected', (bool) array_filter( Quality_Gate::structure( '<p>x</p><h2>A</h2><h4>Z</h4><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, '<h4>' ) ), true );
t( 'gate: strict mode needs focus keyword', (bool) array_filter( Quality_Gate::check( [ 'focus_keyword' => '' ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'focus keyword' ) ), true );
t( 'gate: plain mode ignores focus keyword', Quality_Gate::check( [ 'focus_keyword' => '', 'faq' => [] ] + $art_id, 'id', 120, false ), [] );
t( 'parser: focus keyword kept', Output_Parser::parse( json_encode( [ 'id' => [ 'focus_keyword' => ' kata kunci ' ] + $good ] ), [ 'id' ] )['id']['focus_keyword'], 'kata kunci' );

// ---- v0.7: VideoObject schema
$vo = Schema::video( [ 'video_id' => 'AAAAAAAAAAA', 'name' => 'Tips', 'description' => '', 'published_at' => '2026-12-01 10:00:00', 'duration' => 45 ] );
t( 'video schema: required fields', [ $vo['@type'], $vo['uploadDate'], $vo['duration'], $vo['description'] ], [ 'VideoObject', '2026-12-01T10:00:00Z', 'PT45S', 'Tips' ] );
t( 'video schema: no date = no node', Schema::video( [ 'video_id' => 'A', 'name' => 'T', 'published_at' => '' ] ), null );

// ---- v0.7: duplicate detection ignores series numbers
t( 'dup: different episode numbers are not duplicates', Duplicate_Detector::same_title( 'tips laravel bagian 3', 'tips laravel bagian 4' ), false );
t( 'dup: same title is a duplicate', Duplicate_Detector::same_title( 'tips laravel bagian 3', 'tips laravel bagian 3' ), true );

// ---- v0.7: prompt, glossary, primary language
t( 'prompt: SEO focus keyword and expansion rules', str_contains( $sys, 'focus_keyword' ) && str_contains( $sys, 'KEMBANGKAN' ) && str_contains( $sys, 'DILARANG mengarang' ), true );
t( 'prompt: json schema has every language and strict article', array_keys( Prompt::json_schema( [ 'id', 'en' ] )['properties'] ) === [ 'id', 'en' ] && in_array( 'focus_keyword', Prompt::json_schema( [ 'id' ] )['properties']['id']['required'], true ), true );
t( 'glossary: language-tagged lines filtered', Prompt::glossary( "Laravel\n[en] Form validation\n[id] Validasi formulir\n", [ 'id' ] ), "Laravel\nValidasi formulir" );
t( 'prompt: description included', str_contains( Prompt::user( [ 'video_id' => 'A', 'title' => 'T', 'description' => 'Isi deskripsi' ], 'x' ), '<description>' ), true );
t( 'primary: transcript language when targeted', Pipeline::primary( 'en-US', [ 'id', 'en' ] ), 'en' );
t( 'primary: first target otherwise', Pipeline::primary( 'ja', [ 'id', 'en' ] ), 'id' );
t( 'primary first: order', Pipeline::primary_first( 'en', [ 'id', 'en', 'ms' ] ), [ 'en', 'id', 'ms' ] );

// ---- v0.15.1: failed languages note and broken JSON reason
$note_dry  = Pipeline::failed_languages_note( [ 'en' => 'Broken' ], true );
$note_live = Pipeline::failed_languages_note( [ 'en' => 'Broken' ], false );
t( 'failed languages: none = no note', Pipeline::failed_languages_note( [], true ), '' );
t( 'failed languages: dry-run never points to the button that needs an article', str_contains( $note_dry, 'EN (Broken)' ) && ! str_contains( $note_dry, 'Create missing languages' ) && str_contains( $note_dry, 'Create article (AI)' ), true );
t( 'failed languages: published points to the button', str_contains( $note_live, 'EN (Broken)' ) && str_contains( $note_live, 'Create missing languages' ), true );
$reason = '';
try {
	Output_Parser::parse( "{\"en\":{\"title\":\"a\nb\"}}", [ 'en' ] );
} catch ( \RuntimeException $e ) {
	$reason = $e->getMessage();
}
t( 'parser: broken JSON names the reason', str_contains( $reason, 'Control character error' ), true );

// ---- v0.12: article title must differ from the video title
$title_issue = fn( string $title, string $source, bool $strict = true ) => (bool) array_filter( Quality_Gate::check( [ 'title' => $title ] + $art_id, 'id', 120, $strict, $source ), fn( $m ) => str_contains( $m, 'video title' ) );
t( 'title: exact copy flagged', $title_issue( 'Judul fitur aman', 'Judul fitur aman' ), true );
t( 'title: case, punctuation, emoji, and hashtags do not hide a copy', $title_issue( 'Judul Fitur Aman', 'JUDUL fitur aman!! 🔥 #shorts #laravel' ), true );
t( 'title: small edit flagged', $title_issue( 'Cara upload foto base64 di Flutter', 'Cara upload foto base64 di Flutter 2' ), true );
t( 'title: rewritten title passes', $title_issue( 'Fitur validasi form: cegah input kosong di aplikasi', 'Jangan lakukan ini di form kamu!' ), false );
t( 'title: no source title skips the check', $title_issue( 'Judul fitur aman', '' ), false );
t( 'title: plain mode keeps the video title', $title_issue( 'Judul fitur aman', 'Judul fitur aman', false ), false );
t( 'prompt: forbids copying the video title', str_contains( $sys, 'DILARANG menyalin judul video' ), true );

// ---- Ajax::can_process
t( 'process: skipped video without articles', Shortsmith\Ajax::can_process( 'skipped', [] ), true );
t( 'process: skipped video with articles is blocked', Shortsmith\Ajax::can_process( 'skipped', [ 'id' => 5 ] ), false );
t( 'process: published video is blocked', Shortsmith\Ajax::can_process( 'published', [ 'id' => 5 ] ), false );

t( 'process: articles deleted in WordPress', Shortsmith\Ajax::can_process( 'drafted', [] ), true );

// ---- Publisher::slot_minutes
t( 'slot: 3 hours for a few articles', Shortsmith\Publisher::slot_minutes( 2 ), 180 );
t( 'slot: 20 per day still end on the same day', 9 * 60 + 19 * Shortsmith\Publisher::slot_minutes( 20 ) < 24 * 60, true );

// ---- Post_Sync::video_status
t( 'post sync: one live language is enough', Shortsmith\Post_Sync::video_status( [ 'draft', 'publish' ] ), 'published' );
t( 'post sync: scheduled', Shortsmith\Post_Sync::video_status( [ 'draft', 'future' ] ), 'scheduled' );
t( 'post sync: drafts, trash, and deleted posts', Shortsmith\Post_Sync::video_status( [ 'draft', 'trash', '' ] ), 'drafted' );

// ---- Scheduler::out_of_time
$request_time             = $_SERVER['REQUEST_TIME'];
$_SERVER['REQUEST_TIME'] = time();
t( 'request budget: a new request may work', Shortsmith\Scheduler::out_of_time(), false );
$_SERVER['REQUEST_TIME'] = time() - Shortsmith\Scheduler::WORK_SECONDS;
t( 'request budget: used up', Shortsmith\Scheduler::out_of_time(), true );
$_SERVER['REQUEST_TIME'] = $request_time;

// ---- Jobs::label
$label = fn( array $job ) => Shortsmith\Jobs::label( $job + Shortsmith\Jobs::DEFAULTS );
t( 'job label: general run', $label( [] ), 'Process videos' );
t( 'job label: refresh all', $label( [ 'kind' => 'refresh' ] ), 'Update old articles' );
t( 'job label: one video without AI', $label( [ 'video_id' => 'abc', 'mode' => 'plain', 'title' => 'Tips' ] ), 'Create article without AI: Tips' );
t( 'job label: video without a title', $label( [ 'kind' => 'complete', 'video_id' => 'abc', 'langs' => 'en', 'title' => null ] ), 'Complete languages (EN): abc' );

// ---- Title::clean
foreach ( [
	'Cara pakai Laravel Queue 🔥🚀 #shorts #laravel' => 'Cara pakai Laravel Queue',
	'🔥 Belajar #laravel dari nol'                   => 'Belajar laravel dari nol',
	'Keren 🔥! Coba ini ❤️'                          => 'Keren! Coba ini',
	'Tips Laravel #3: C# dan .NET'                   => 'Tips Laravel #3: C# dan .NET',
	'Validasi form | #shorts#php'                    => 'Validasi form',
	'#Shorts Deploy 👨‍💻 Docker'                      => 'Deploy Docker',
	'1️⃣ langkah mudah 🇮🇩'                            => '1 langkah mudah',
	'#laravel #php'                                  => 'laravel php',
	'हिन्दी में सीखें'                               => 'हिन्दी में सीखें',
	'🔥🔥'                                            => '',
] as $in => $out ) {
	t( "title clean: {$in}", Title::clean( $in ), $out );
}
t( 'title clean: applied to AI output', Output_Parser::parse( json_encode( [ 'id' => [ 'title' => 'Judul baru 🔥 #shorts' ] + $good ] ), [ 'id' ] )['id']['title'], 'Judul baru' );
t( 'title clean: applied to plain articles', Plain_Article::build( 'Judul 🔥 #shorts', 'Halo dunia.' )['title'], 'Judul' );
t( 'title clean: emoji-only video title falls back to the transcript', Plain_Article::build( '🔥', 'Halo dunia.' )['title'], 'Halo dunia.' );

// ---- Title_Card
$long = 'Cara Aman Upload File di Laravel Tanpa Membuka Celah Keamanan pada Server Produksi Milik Perusahaan Anda';
t( 'card: entities decoded', Title_Card::text( "Tips &amp; <b>Trik</b>\n Laravel" ), 'Tips & Trik Laravel' );
foreach ( [ 'Cara Aman: 5 Tips & “Trik”', 'Où développer en français ?', 'Hướng dẫn tải tệp', 'Yazılım İpuçları' ] as $s ) {
	t( "card: covers {$s}", Title_Card::covers( $s ), true );
}
foreach ( [ 'よくある質問', 'Привет', 'الأسئلة', 'हिन्दी', 'คำถาม', 'Tips 🔥' ] as $s ) {
	t( "card: does not cover {$s}", Title_Card::covers( $s ), false );
}
t( 'card: color is stable per video', Title_Card::color( 'AAAAAAAAAAA' ), Title_Card::color( 'AAAAAAAAAAA' ) );

$lum = static function ( string $hex ): float {
	$c = array_map( static fn( $h ) => ( $v = hexdec( $h ) / 255 ) <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4, str_split( $hex, 2 ) );
	return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
foreach ( Title_Card::COLORS as $hex ) {
	t( "card: contrast on {$hex}", ( $lum( $hex ) + 0.05 ) / ( $lum( Title_Card::INK ) + 0.05 ) >= 4.5, true );
}

t( 'card: GD with FreeType and WebP is available for the tests', Title_Card::supported(), true );
$overlap = static fn( $a, $b ) => $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
foreach ( [
	'short'         => [ 'Apa Itu Cloudflare Turnstile?', 'Turnstile' ],
	'long title'    => [ $long, 'upload file' ],
	'long word'     => [ str_repeat( 'Keamanan', 12 ), str_repeat( 'keamanan', 6 ) ],
	'long keyword'  => [ 'Cara Aman Upload File di Laravel', 'cara upload file aman di laravel' ],
	'no keyword'    => [ $long, '' ],
	'short, no key' => [ 'Laravel', '' ],
] as $name => [ $title, $keyword ] ) {
	$lines  = Title_Card::layout( $title, $keyword, 'domain-yang-cukup-panjang.example.com' );
	$inside = true;
	$clear  = true;
	foreach ( $lines as $i => $a ) {
		$bottom = 'keyword' === $a['role'] ? $a['box'][3] <= 660 : $a['box'][3] <= 600;
		$inside = $inside && $a['box'][0] >= 40 && $a['box'][1] >= 30 && $a['box'][2] <= 1160 && $bottom;
		foreach ( array_slice( $lines, $i + 1 ) as $b ) {
			$clear = $clear && ( $a['role'] === $b['role'] || ! $overlap( $a['box'], $b['box'] ) );
		}
	}
	$text = static fn( $role ) => implode( ' ', array_column( array_filter( $lines, static fn( $l ) => $role === $l['role'] ), 'text' ) );
	t( "card layout, {$name}: inside the card", $inside, true );
	t( "card layout, {$name}: nothing overlaps", $clear, true );
	t( "card layout, {$name}: full title kept", $text( 'title' ), $title );
	t( "card layout, {$name}: full keyword kept", $text( 'keyword' ), $keyword );
}
$key = array_filter( Title_Card::layout( 'Cara Aman Upload File di Laravel', 'cara upload file aman di laravel', 'a.com' ), static fn( $l ) => 'keyword' === $l['role'] );
t( 'card layout: long keyword uses two lines', count( $key ), 2 );

$webp = Title_Card::render( 'Apa Itu Cloudflare Turnstile?', 'Turnstile', 'a.com', 'AAAAAAAAAAA' );
$info = getimagesizefromstring( $webp );
t( 'card: 1200x630 WebP', [ $info[0], $info[1], $info['mime'] ], [ 1200, 630, 'image/webp' ] );

// ---- Featured_Image
$fp = Featured_Image::fingerprint( 'Judul', 'kunci', 'a.com', 'AAAAAAAAAAA' );
t( 'featured: same input, same card', Featured_Image::fingerprint( 'Judul', 'kunci', 'a.com', 'AAAAAAAAAAA' ), $fp );
t( 'featured: new title, new card', Featured_Image::fingerprint( 'Judul baru', 'kunci', 'a.com', 'AAAAAAAAAAA' ) === $fp, false );
t( 'featured: new keyword, new card', Featured_Image::fingerprint( 'Judul', 'lain', 'a.com', 'AAAAAAAAAAA' ) === $fp, false );
t( 'featured: YouTube source', Featured_Image::is_youtube( 'https://i.ytimg.com/vi/AAAAAAAAAAA/maxresdefault.jpg' ), true );
t( 'featured: other source', Featured_Image::is_youtube( 'https://example.com/i.ytimg.com/vi/a.jpg' ), false );
t( 'featured: no source', Featured_Image::is_youtube( '' ), false );

t( 'card: "<" before a number is kept', Title_Card::text( 'Kompres Gambar <100KB Tanpa Aplikasi' ), 'Kompres Gambar <100KB Tanpa Aplikasi' );
t( 'card: "<" before a letter is kept', Title_Card::text( 'Jika a<b di <b>PHP</b>' ), 'Jika a<b di PHP' );
foreach ( [ 'Wi‑Fi' => 'Wi-Fi', 'PHP 7 → 8' => 'PHP 7 -> 8', 'PHP ≥ 8.1' => 'PHP ≥ 8.1', "Satu\u{200B}Dua" => 'SatuDua' ] as $in => $out ) {
	t( "card: special characters in {$out}", Title_Card::text( $in ), $out );
	t( "card: covers {$out}", Title_Card::covers( Title_Card::text( $in ) ), true );
}
if ( class_exists( 'Normalizer' ) ) {
	t( 'card: separate accents are joined', Title_Card::text( "Cafe\u{301}" ), 'Café' );
}

require __DIR__ . '/featured-image.php';
require __DIR__ . '/terms.php';
require __DIR__ . '/secrets.php';

// ---- Categories in the AI answer and the prompt
$many = Output_Parser::parse( json_encode( [ 'id' => [ 'categories' => [ 'A', '', [ 'x' ], 'B', 'C', 'D' ] ] + $good ] ), [ 'id' ] );
t( 'parser: max 3 categories', $many['id']['categories'] ?? null, [ 'A', 'B', 'C' ] );
t( 'parser: categories are optional', Output_Parser::parse( json_encode( [ 'id' => $good ] ), [ 'id' ] )['id']['categories'] ?? null, [] );
t( 'plain: no categories', Plain_Article::build( 'Judul', 'Halo.' )['categories'] ?? null, [] );
t( 'prompt: schema requires categories', in_array( 'categories', Prompt::json_schema( [ 'id' ] )['properties']['id']['required'], true ), true );
t( 'prompt: output example has categories', str_contains( Prompt::system( [ 'id' ] ), '"categories":[""]' ), true );
$usr = Prompt::user( [ 'video_id' => 'A', 'title' => 'T' ], 'x', '', null, [ 'id' ], [ 'category' => [ 'Laravel' ], 'post_tag' => [ 'php', 'api' ] ] );
t( 'prompt: existing terms listed', str_contains( $usr, '["Laravel"]' ) && str_contains( $usr, '["php","api"]' ), true );
t( 'prompt: empty lists left out', str_contains( Prompt::user( [ 'video_id' => 'A', 'title' => 'T' ], 'x', '', null, [ 'id' ], [ 'category' => [], 'post_tag' => [] ] ), '<categories>' ), false );
$usr = Prompt::user( [ 'video_id' => 'A', 'title' => 'T' ], '', '', [ 'lang' => 'id', 'title' => 'J', 'content_html' => '', 'faq' => [], 'categories' => [ 'Keamanan' ] ] );
t( 'prompt: source categories listed', str_contains( $usr, '["Keamanan"]' ), true );

// ---- Http: how long to wait before a retry
use Shortsmith\{Http, Settings};
$now = strtotime( '2026-12-29 10:00:00 UTC' );
t( 'http: Retry-After seconds', Http::asked_wait( '30', '', $now ), 30 );
t( 'http: Retry-After date', Http::asked_wait( 'Tue, 29 Dec 2026 10:01:00 GMT', '', $now ), 60 );
t( 'http: Retry-After in the past', Http::asked_wait( 'Tue, 29 Dec 2026 09:00:00 GMT', '', $now ), 0 );
t( 'http: Gemini retryDelay, rounded up', Http::asked_wait( '', '[{"error":{"details":[{"retryDelay": "34.07s"}]}}]', $now ), 35 );
t( 'http: no wait asked', Http::asked_wait( 'soon', '{"error":{}}', $now ), 0 );

// ---- Settings::missing_secrets
$labels = static function ( array $s ): array {
	Settings::override( $s );
	return array_values( Settings::missing_secrets() );
};
t( 'missing keys: nothing before a channel is set', $labels( [] ), [] );
t( 'missing keys: default setup', $labels( [ 'channel_id' => '@a' ] ), [ 'YouTube Data API key', 'Supadata API key', 'Gemini API key' ] );
t( 'missing keys: only what the settings use', $labels( [ 'channel_id' => '@a', 'enabled' => 0, 'ai_enabled' => 0, 'youtube_api_key' => 'x' ] ), [] );
t( 'missing keys: other provider and SMTP', $labels( [ 'channel_id' => '@a', 'youtube_api_key' => 'x', 'supadata_api_key' => 'x', 'provider' => 'openai', 'smtp_enabled' => 1, 'smtp_user' => 'u' ] ), [ 'OpenAI-compatible: API key', 'SMTP password' ] );
Settings::override( [] );

// ---- Languages: an emptied Polylang slug falls back to the ISO code
Settings::override( [ 'lang_id' => '', 'lang_en' => 'en-gb' ] );
t( 'languages: site codes', [ Languages::configured_code( 'id' ), Languages::configured_code( 'en' ), Languages::configured_code( 'ms' ) ], [ 'id', 'en-gb', 'ms' ] );
Settings::override( [] );

// ---- Publisher::read_faq
$faq_html = '<p>x</p><section class="shortsmith-faq"><h2>FAQ</h2>' . "\n" . '<h3 class="wp-block-heading">A &lt;b&gt;?</h3><p>Satu.</p><p>Dua.</p>' . "\n" . '<h3>B?</h3><p>Tiga.</p></section><h3>C?</h3>';
t( 'faq: read from the article', Shortsmith\Publisher::read_faq( $faq_html ), [ [ 'q' => 'A <b>?', 'a' => 'Satu. Dua.' ], [ 'q' => 'B?', 'a' => 'Tiga.' ] ] );
t( 'faq: no section', Shortsmith\Publisher::read_faq( '<h3>C?</h3><p>x</p>' ), [] );

// ---- Duplicate_Detector::same_words
$speech = implode( ' ', array_map( static fn( $n ) => 'kata' . chr( 97 + $n ), range( 0, 24 ) ) );
t( 'transcripts: the same', Duplicate_Detector::same_words( $speech, strtoupper( $speech ) . '.' ), true );
t( 'transcripts: one word differs', Duplicate_Detector::same_words( $speech, str_replace( 'kataa', 'lain', $speech ) ), true );
t( 'transcripts: many words differ', Duplicate_Detector::same_words( $speech, preg_replace( '/kata([a-h])/', 'lain$1', $speech ) ), false );
t( 'transcripts: another number', Duplicate_Detector::same_words( "{$speech} 100", "{$speech} 200" ), false );
t( 'transcripts: too short to compare', Duplicate_Detector::same_words( 'halo semua', 'halo semua' ), false );

// ---- Search_Console
$gsc = Shortsmith\Search_Console::by_url( [ [ 'keys' => [ 'https://a.com/%D8%A7/' ], 'clicks' => 2, 'impressions' => 30, 'position' => 9.16 ] ] );
t( 'search: rows by address', $gsc, [ 'https://a.com/' . rawurldecode( '%d8%a7' ) => [ 'clicks' => 2, 'impressions' => 30, 'position' => 9.2 ] ] );
$at = static fn( float $position, int $impressions ) => [ 'clicks' => 0, 'impressions' => $impressions, 'position' => $position ];
t( 'search: close to the top', array_keys( Shortsmith\Search_Console::close_to_top( [ 1 => $at( 3, 900 ), 2 => $at( 9, 50 ), 3 => $at( 15, 80 ), 4 => $at( 25, 900 ), 5 => $at( 12, 2 ) ] ) ), [ 3, 2 ] );

require __DIR__ . '/errors.php';
require __DIR__ . '/links.php';

// ---- Seo::x_default
t( 'hreflang: no x-default for one language', Shortsmith\Seo::x_default( [ 'id' => 'https://a/1' ] ), '' );
t( 'hreflang: x-default is the first language', Shortsmith\Seo::x_default( [ 'id' => 'https://a/1', 'en' => 'https://a/2' ] ), 'https://a/1' );

echo "\n{$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );

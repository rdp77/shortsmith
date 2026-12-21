<?php
/**
 * Test sederhana untuk logika murni (tanpa WordPress): php tests/run.php
 * Mencakup parser RSS, durasi, output AI, quality gate, schema FAQ, deteksi duplikasi, jadwal, dan penggabungan error.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'SHORTSMITH_DIR', dirname( __DIR__ ) . '/' );
require SHORTSMITH_DIR . 'includes/autoload.php';

// Stub minimal agar Settings::get() bisa dipakai di test (tanpa WordPress, semua nilai = default).
function get_option( $key, $default = false ) {
	return $default;
}

use Shortsmith\{Youtube, Output_Parser, Quality_Gate, Faq_Schema, Duplicate_Detector, Scheduler, Notifier, Changelog, Supadata, Plain_Article, Polylang_Bridge, Languages, Prompt};

$pass = 0;
$fail = 0;

function t( string $name, $actual, $expected ): void {
	global $pass, $fail;
	if ( $actual === $expected ) {
		++$pass;
		return;
	}
	++$fail;
	echo "GAGAL: {$name}\n  diharapkan: " . var_export( $expected, true ) . "\n  didapat   : " . var_export( $actual, true ) . "\n";
}

function throws( string $name, callable $fn ): void {
	try {
		$fn();
		t( $name, 'tidak melempar', 'melempar' );
	} catch ( \Throwable $e ) {
		t( $name, true, true );
	}
}

// ---- Youtube::parse_duration
t( 'durasi 59 detik', Youtube::parse_duration( 'PT59S' ), 59 );
t( 'durasi 1m5s', Youtube::parse_duration( 'PT1M5S' ), 65 );
t( 'durasi 3 menit = batas Shorts', Youtube::parse_duration( 'PT3M' ), 180 );
t( 'durasi 1 jam', Youtube::parse_duration( 'PT1H' ), 3600 );
t( 'durasi live P0D', Youtube::parse_duration( 'P0D' ), 0 );
t( 'durasi sampah', Youtube::parse_duration( 'abc' ), 0 );

// ---- Youtube::parse_feed
$xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns="http://www.w3.org/2005/Atom">
 <entry><id>yt:video:AAAAAAAAAAA</id><yt:videoId>AAAAAAAAAAA</yt:videoId><title>Tips Laravel</title><published>2026-11-20T10:00:00+00:00</published></entry>
 <entry><id>yt:video:BBBBBBBBBBB</id><yt:videoId>BBBBBBBBBBB</yt:videoId><title>Cloudflare &amp; Turnstile</title><published>2026-11-25T08:30:00+00:00</published></entry>
</feed>
XML;
$feed = Youtube::parse_feed( $xml );
t( 'feed: jumlah entri', count( $feed ), 2 );
t( 'feed: video id', $feed[0]['video_id'], 'AAAAAAAAAAA' );
t( 'feed: judul di-decode', $feed[1]['title'], 'Cloudflare & Turnstile' );
t( 'feed: tanggal UTC', $feed[1]['published'], '2026-11-25 08:30:00' );
throws( 'feed: XML rusak melempar', fn() => Youtube::parse_feed( '<feed><entry>' ) );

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
t( 'parser: fence dibuang', $parsed['id']['title'], 'Cara aman upload' );
t( 'parser: alias question/answer', $parsed['id']['faq'], [ [ 'q' => 'Apa?', 'a' => 'Ini.' ] ] );
t( 'parser: tag maks 5 dan buang array', $parsed['en']['tags'], [ 'a', 'b', 'c', 'd', 'e' ] );
throws( 'parser: bagian en hilang', fn() => Output_Parser::parse( json_encode( [ 'id' => $good ] ) ) );
throws( 'parser: bukan JSON', fn() => Output_Parser::parse( 'maaf, tidak bisa' ) );
throws( 'parser: isi kosong', fn() => Output_Parser::normalize( [ 'id' => [ 'title' => 'x' ] + $good, 'en' => [ 'content_html' => '' ] + $good ] ) );

// ---- Quality_Gate
$para    = '<p>' . str_repeat( 'Kamu bisa menggunakan fitur ini untuk membuat aplikasi yang lebih aman dan cepat. ', 4 ) . '</p>';
$flat_id = '<p>' . str_repeat( 'Kamu bisa menggunakan fitur ini untuk membuat aplikasi yang lebih aman dan cepat. ', 12 ) . '</p>';
$long_id = '<p>Pembuka singkat.</p><h2>Langkah pertama</h2>' . $para . '<h2>Konfigurasi dasar</h2>' . $para . '<h2>Kesimpulan akhir</h2>' . $para;
$art_id  = [ 'title' => 'Judul', 'meta_description' => 'Meta', 'summary' => 'Ringkasan', 'content_html' => $long_id, 'faq' => array_fill( 0, 3, [ 'q' => 'q', 'a' => 'a' ] ) ];
t( 'gate: artikel bagus lolos', Quality_Gate::check( $art_id, 'id', 120 ), [] );
t( 'gate: bahasa salah terdeteksi', (bool) array_filter( Quality_Gate::check( $art_id, 'en', 120 ), fn( $m ) => str_contains( $m, 'bahasa' ) ), true );
t( 'gate: terlalu pendek', (bool) array_filter( Quality_Gate::check( [ 'content_html' => '<p>Pendek saja.</p>' ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'kata' ) ), true );
t( 'gate: FAQ kurang dari 3', (bool) array_filter( Quality_Gate::check( [ 'faq' => [] ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'FAQ' ) ), true );
t( 'gate: penolakan model', (bool) array_filter( Quality_Gate::check( [ 'summary' => 'Maaf, saya tidak dapat menonton video ini.' ] + $art_id, 'id', 120 ), fn( $m ) => str_contains( $m, 'penolakan' ) ), true );
t( 'gate: hitung kata mengabaikan tag', Quality_Gate::word_count( Quality_Gate::plain( '<p>satu</p><p>dua</p>' ) ), 2 );

// ---- Faq_Schema
$node = Faq_Schema::build( [ [ 'q' => '<b>Apa?</b>', 'a' => 'Ini.' ], [ 'q' => '', 'a' => 'x' ] ] );
t( 'schema: tipe', $node['@type'], 'FAQPage' );
t( 'schema: item kosong dibuang dan tag dibersihkan', $node['mainEntity'][0]['name'], 'Apa?' );
t( 'schema: kosong menghasilkan null', Faq_Schema::build( [] ), null );
$ld = Faq_Schema::json_ld( [ [ 'q' => 'Q', 'a' => 'A </script><script>alert(1)</script>' ] ] );
t( 'schema: aman dari penutupan script', str_contains( $ld, '</script>' ), false );
t( 'schema: JSON valid', json_decode( $ld, true )['@context'], 'https://schema.org' );

// ---- Duplicate_Detector
t( 'dup: normalisasi', Duplicate_Detector::normalize( ' Tips  Laravel!! ' ), 'tips laravel' );
t( 'dup: judul identik', Duplicate_Detector::similarity( 'tips laravel', 'tips laravel' ), 1.0 );
t( 'dup: judul mirip melewati ambang', Duplicate_Detector::similarity( 'cara upload foto base64 di flutter', 'cara upload foto base64 di flutter 2' ) >= Duplicate_Detector::SIMILARITY_THRESHOLD, true );
t( 'dup: judul beda di bawah ambang', Duplicate_Detector::similarity( 'tips laravel', 'resep nasi goreng' ) < Duplicate_Detector::SIMILARITY_THRESHOLD, true );

// ---- Scheduler::next_run_timestamp (Senin 30 Nov 2026 10:00 WIB)
$tz  = new DateTimeZone( 'Asia/Jakarta' );
$now = new DateTimeImmutable( '2026-11-30 10:00:00', $tz );
$fmt = fn( int $ts ) => ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d H:i' );
t( 'jadwal: Senin 07:00 sudah lewat -> Senin depan', $fmt( Scheduler::next_run_timestamp( $now, 1, 7 ) ), '2026-12-07 07:00' );
t( 'jadwal: Senin 12:00 belum lewat -> hari ini', $fmt( Scheduler::next_run_timestamp( $now, 1, 12 ) ), '2026-11-30 12:00' );
t( 'jadwal: Rabu 07:00', $fmt( Scheduler::next_run_timestamp( $now, 3, 7 ) ), '2026-12-02 07:00' );
t( 'jadwal: Minggu 23:00', $fmt( Scheduler::next_run_timestamp( $now, 0, 23 ) ), '2026-12-06 23:00' );

// ---- Notifier::group_key
t( 'notifier: error sama beda video digabung', Notifier::group_key( 'process_failed', 'Gagal memproses video: HTTP 401: API key not valid' ), Notifier::group_key( 'process_failed', 'Gagal memproses video: HTTP 401: API key not valid' ) );
t( 'notifier: ID video dinormalkan', Notifier::group_key( 'e', 'Video dQw4w9WgXcQ gagal' ), Notifier::group_key( 'e', 'Video aBcDeFgHiJk gagal' ) );
t( 'notifier: event beda tidak digabung', Notifier::group_key( 'a', 'x' ) !== Notifier::group_key( 'b', 'x' ), true );


// ---- Changelog::to_html
$html = Changelog::to_html( "# Changelog\n\n## [0.2.0] - 2026-12-01\n\n### Added\n- Tombol **tes** untuk `AI`\n- Link [web](https://ravidwiputra.web.id)\n\nParagraf <script>x</script>" );
t( 'changelog: judul h2', str_contains( $html, '<h2>Changelog</h2>' ), true );
t( 'changelog: versi h3', str_contains( $html, '<h3>[0.2.0] - 2026-12-01</h3>' ), true );
t( 'changelog: bagian h4', str_contains( $html, '<h4>Added</h4>' ), true );
t( 'changelog: bold dan code', str_contains( $html, '<strong>tes</strong>' ) && str_contains( $html, '<code>AI</code>' ), true );
t( 'changelog: link https', str_contains( $html, 'href="https://ravidwiputra.web.id"' ), true );
t( 'changelog: HTML mentah di-escape', str_contains( $html, '<script>' ), false );
t( 'changelog: daftar ditutup', substr_count( $html, '<ul>' ), substr_count( $html, '</ul>' ) );

// ---- Supadata::normalize dan clean
$r = Supadata::normalize( [ 'content' => 'Halo [Music] dunia &amp; semua >> ya', 'lang' => 'ID' ] );
t( 'supadata: teks dibersihkan', $r['text'], 'Halo dunia & semua ya' );
t( 'supadata: bahasa huruf kecil', $r['lang'], 'id' );
t( 'supadata: jumlah kata', $r['words'], 5 );
t( 'supadata: content array segmen digabung', Supadata::normalize( [ 'content' => [ [ 'text' => 'satu', 'offset' => 0 ], [ 'text' => 'dua' ] ], 'lang' => 'en' ] )['text'], 'satu dua' );
throws( 'supadata: error tanpa content melempar', fn() => Supadata::normalize( [ 'error' => 'transcript-unavailable', 'message' => 'tidak ada caption' ] ) );
throws( 'supadata: content kosong melempar', fn() => Supadata::normalize( [ 'content' => '', 'lang' => 'id' ] ) );
throws( 'supadata: array kosong melempar', fn() => Supadata::normalize( [ 'content' => [] ] ) );
t( 'supadata: pesan error terbaca', ( function () { try { Supadata::normalize( [ 'error' => 'x', 'message' => 'tidak ada caption' ] ); } catch ( \Throwable $e ) { return $e->getMessage(); } } )(), 'Supadata: tidak ada caption' );

// ---- Plain_Article
$sent = implode( ' ', array_map( fn( $i ) => "Kalimat nomor {$i} dalam transkrip.", range( 1, 9 ) ) );
t( 'plain: 9 kalimat menjadi 3 paragraf (4,4,1)', count( Plain_Article::paragraphs( $sent ) ), 3 );
$nopunct = implode( ' ', array_fill( 0, 100, 'kata' ) );
$chunks  = Plain_Article::paragraphs( $nopunct );
t( 'plain: tanpa tanda baca dipecah per 45 kata', array_map( fn( $c ) => str_word_count( $c ), $chunks ), [ 45, 45, 10 ] );
$art = Plain_Article::build( 'Judul', '<b>x</b> halo dunia.' );
t( 'plain: HTML di-escape', str_contains( $art['content_html'], '&lt;b&gt;' ), true );
t( 'plain: tanpa FAQ dan tag', [ $art['faq'], $art['tags'], $art['summary'] ], [ [], [], '' ] );
t( 'plain: meta description maks 155', mb_strlen( Plain_Article::build( 'J', str_repeat( 'kata ', 80 ) )['meta_description'] ) <= 155, true );
t( 'plain: tanpa FAQ lolos gate jika require_faq=false', Quality_Gate::check( [ 'faq' => [] ] + $art_id, 'id', 120, false ), [] );
t( 'plain: tanpa FAQ gagal gate jika require_faq=true', (bool) array_filter( Quality_Gate::check( [ 'faq' => [] ] + $art_id, 'id', 120, true ), fn( $m ) => str_contains( $m, 'FAQ' ) ), true );

// ---- Quality_Gate::structure (heading)
$good_html = '<p>Intro.</p><h2>Langkah awal</h2><p>a</p><h3>Detail</h3><p>b</p><h2>Konfigurasi server</h2><p>c</p><h2>Kesimpulan</h2><p>d</p>';
t( 'heading: struktur baik tanpa masalah', Quality_Gate::structure( $good_html, 3 ), [] );
t( 'heading: kurang dari minimum H2', (bool) array_filter( Quality_Gate::structure( '<p>x</p><h2>Satu</h2><p>y</p>', 3 ), fn( $m ) => str_contains( $m, 'hanya 1 <h2>' ) ), true );
t( 'heading: H1 dilarang', (bool) array_filter( Quality_Gate::structure( '<h1>Judul</h1><h2>A</h2><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, '<h1>' ) ), true );
t( 'heading: H3 sebelum H2', (bool) array_filter( Quality_Gate::structure( '<h3>Dulu</h3><h2>A</h2><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, 'sebelum' ) ), true );
t( 'heading: ganda terdeteksi', (bool) array_filter( Quality_Gate::structure( '<h2>Sama</h2><h2>sama</h2><h2>Lain</h2>', 3 ), fn( $m ) => str_contains( $m, 'ganda' ) ), true );
t( 'heading: kosong terdeteksi', (bool) array_filter( Quality_Gate::structure( '<h2> </h2><h2>A</h2><h2>B</h2><h2>C</h2>', 3 ), fn( $m ) => str_contains( $m, 'kosong' ) ), true );
t( 'gate: strict menandai struktur heading', (bool) array_filter( Quality_Gate::check( [ 'content_html' => $flat_id ] + $art_id, 'id', 120, true ), fn( $m ) => str_contains( $m, 'struktur' ) ), true );
t( 'gate: tidak strict tidak memeriksa heading', (bool) array_filter( Quality_Gate::check( [ 'content_html' => $flat_id ] + $art_id, 'id', 120, false ), fn( $m ) => str_contains( $m, 'struktur' ) ), false );

// ---- Polylang_Bridge::resolve_in
$pll = [
	[ 'slug' => 'id', 'locale' => 'id_ID', 'name' => 'Indonesia' ],
	[ 'slug' => 'english', 'locale' => 'en_US', 'name' => 'English' ],
];
t( 'polylang: slug sama persis', Polylang_Bridge::resolve_in( $pll, 'id', 'id' ), 'id' );
t( 'polylang: en cocok lewat locale (slug berbeda)', Polylang_Bridge::resolve_in( $pll, 'en', 'en' ), 'english' );
t( 'polylang: kode besar kecil', Polylang_Bridge::resolve_in( $pll, 'ID', 'id' ), 'id' );
t( 'polylang: bahasa tidak ada', Polylang_Bridge::resolve_in( $pll, 'fr', 'fr' ), null );
t( 'polylang: slug berawalan iso', Polylang_Bridge::resolve_in( [ [ 'slug' => 'en-gb', 'locale' => '', 'name' => 'UK' ] ], 'en', 'en' ), 'en-gb' );
t( 'polylang: daftar kosong', Polylang_Bridge::resolve_in( [], 'en', 'en' ), null );

// ---- Languages
t( 'bahasa: parse dan normalisasi', Languages::parse( ' ID, en ;ms, xx!, en, abcd ' ), [ 'id', 'en', 'ms' ] );
t( 'bahasa: maksimal 6', count( Languages::parse( 'id,en,ms,ar,ja,ko,es,fr' ) ), 6 );
t( 'bahasa: parse kosong', Languages::parse( '' ), [] );
t( 'bahasa: target default', Languages::targets(), [ 'id', 'en' ] );
t( 'bahasa: yang belum ada', Languages::missing( [ 'id', 'en', 'ms' ], [ 'id' => 5 ] ), [ 'en', 'ms' ] );
t( 'bahasa: semua sudah ada', Languages::missing( [ 'id', 'en' ], [ 'id' => 5, 'en' => 6 ] ), [] );
t( 'bahasa: ID post 0 dianggap belum ada', Languages::missing( [ 'id', 'en' ], [ 'id' => 5, 'en' => 0 ] ), [ 'en' ] );
t( 'bahasa: posts_map dari posts_json', Languages::posts_map( [ 'posts_json' => '{"id":5,"en":6,"ms":0}' ] ), [ 'id' => 5, 'en' => 6 ] );
t( 'bahasa: posts_map dari kolom lama', Languages::posts_map( [ 'post_id_id' => 5, 'post_id_en' => 0 ] ), [ 'id' => 5 ] );
t( 'bahasa: posts_map kosong', Languages::posts_map( [] ), [] );
t( 'bahasa: nama', [ Languages::name( 'id' ), Languages::name( 'xx' ) ], [ 'Bahasa Indonesia', 'XX' ] );

// ---- Output_Parser banyak bahasa
$three = json_encode( [ 'id' => $good, 'en' => $good, 'ms' => $good ] );
t( 'parser: tiga bahasa', array_keys( Output_Parser::parse( $three, [ 'id', 'en', 'ms' ] ) ), [ 'id', 'en', 'ms' ] );
throws( 'parser: bahasa yang diminta tidak ada di output', fn() => Output_Parser::parse( json_encode( [ 'id' => $good, 'en' => $good ] ), [ 'id', 'en', 'ms' ] ) );
t( 'parser: hanya bahasa yang diminta', array_keys( Output_Parser::parse( $three, [ 'en' ] ) ), [ 'en' ] );

// ---- Prompt dinamis
$sys = Prompt::system( [ 'id', 'en', 'ms' ] );
t( 'prompt: skema memuat semua bahasa', str_contains( $sys, '"ms":{"title"' ) && str_contains( $sys, '"id":{"title"' ), true );
t( 'prompt: nama bahasa disebut', str_contains( $sys, 'Bahasa Melayu' ), true );
t( 'prompt: placeholder terganti', preg_match( '/\{(MIN|MAX|TASK|SCHEMA)\}/', $sys ), 0 );
t( 'prompt: aturan struktur heading ada', str_contains( $sys, '<h2>' ) && str_contains( $sys, 'TANPA heading' ), true );
t( 'prompt: mode melengkapi bahasa', str_contains( Prompt::system( [ 'en' ], true ), 'adaptasi alami' ), true );
t( 'prompt: mode normal tidak menyebut artikel sumber', str_contains( Prompt::system( [ 'en' ], false ), 'adaptasi alami' ), false );
$usr = Prompt::user( [ 'video_id' => 'AAAAAAAAAAA', 'title' => 'T' ], 'isi transkrip', '', [ 'lang' => 'id', 'title' => 'Judul sumber', 'content_html' => '<h2>A</h2>', 'faq' => [ [ 'q' => 'Q?', 'a' => 'A.' ] ] ] );
t( 'prompt: artikel sumber dan transkrip ada di user prompt', str_contains( $usr, '<source_article>' ) && str_contains( $usr, 'Judul sumber' ) && str_contains( $usr, '<transcript>' ), true );
t( 'prompt: tidak pernah menyebut video terlampir', str_contains( Prompt::user( [ 'video_id' => 'AAAAAAAAAAA', 'title' => 'T' ], '' ), 'video yang dilampirkan' ), false );
t( 'prompt: aturan humanizer ada', str_contains( $sys, 'humanizer' ) && str_contains( $sys, 'bukan X, tapi Y' ), true );
t( 'prompt: minimum SEO dipaksa walau setting lama lebih kecil', str_contains( $sys, 'minimal 600 kata' ), true );
t( 'settings: batas bawah SEO', Shortsmith\Settings::min_words() >= Shortsmith\Settings::SEO_MIN_WORDS, true );

// ---- Lock: kunci basi setelah TTL tanpa detak
t( 'lock: tanpa kunci (0) dianggap basi', Shortsmith\Lock::is_stale( 0, 1000000 ), true );
t( 'lock: detak baru masih hidup', Shortsmith\Lock::is_stale( 1000000, 1000000 + 60 ), false );
t( 'lock: lewat TTL basi', Shortsmith\Lock::is_stale( 1000000, 1000000 + Shortsmith\Lock::TTL ), true );

// ---- Logger::exception_context
$ctx = Shortsmith\Logger::exception_context( new \RuntimeException( 'x', 429 ), [ 'langkah' => 'generate_ai' ] );
t( 'log: kelas exception', $ctx['exception'], 'RuntimeException' );
t( 'log: kode HTTP', $ctx['kode'], 429 );
t( 'log: langkah ikut', $ctx['langkah'], 'generate_ai' );
t( 'log: lokasi relatif tanpa path server', str_starts_with( $ctx['lokasi'], 'run.php:' ), true );

// ---- Settings::schema di-cache tapi isinya sama
t( 'settings: schema cache konsisten', Shortsmith\Settings::schema() === Shortsmith\Settings::schema(), true );
t( 'settings: secret keys', in_array( 'youtube_api_key', Shortsmith\Settings::secret_keys(), true ), true );

echo "\n{$pass} lulus, {$fail} gagal\n";
exit( $fail > 0 ? 1 : 0 );

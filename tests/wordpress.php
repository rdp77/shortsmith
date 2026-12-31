<?php
/** One step of tests/wordpress.sh, run inside the WordPress container. Exits with 1 when a check fails. */

use Shortsmith\{Admin, Cleanup, Db, Error_Tracker, Index_Now, Keywords, Lock, Logger, Duplicate_Detector, Languages, Manual_Edits, Migrator, Pipeline, Prompt, Publisher, Scheduler, Seo, Settings};

$step = $argv[1];
if ( 'install' === $step ) {
	define( 'WP_INSTALLING', true );
}
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function check( string $name, $actual, $expected ): void {
	if ( $actual !== $expected ) {
		echo "FAIL: {$name}\n  expected: " . var_export( $expected, true ) . "\n  actual  : " . var_export( $actual, true ) . "\n";
		exit( 1 );
	}
	echo "ok: {$name}\n";
}

function notices(): string {
	wp_set_current_user( 1 );
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	set_current_screen( 'dashboard' );
	ob_start();
	Admin::notices();
	return ob_get_clean();
}

/** Answers every outgoing request with $answer( $url, $args ), so no test needs the internet or a real key. */
function fake_http( callable $answer ): void {
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( $answer ) {
			[ $code, $body, $headers ] = $answer( $url, $args ) + [ 200, [], [] ];
			return [ 'response' => [ 'code' => $code, 'message' => '' ], 'body' => wp_json_encode( $body ), 'headers' => $headers, 'cookies' => [], 'filename' => null ];
		},
		10,
		3
	);
}

/** A Shortsmith article. */
function article( string $video, string $keyword, string $status = 'publish', string $lang = 'id', string $content = 'x' ): int {
	return wp_insert_post( [ 'post_title' => $keyword, 'post_content' => $content, 'post_status' => $status, 'meta_input' => [ '_shortsmith_video_id' => $video, '_shortsmith_lang' => $lang, '_shortsmith_focus_keyword' => $keyword ] ] );
}

/** An AI answer that passes the quality gate. */
function good_answer( string $lang, string $keyword ): array {
	$line = 'en' === $lang ? 'This is the text of the article and it is for you with that in the example. ' : 'Ini adalah teks artikel yang dibuat untuk kamu dengan contoh dan penjelasan dari video itu. ';
	$html = "<p>{$keyword}. {$line}</p>";
	foreach ( range( 1, 4 ) as $n ) {
		$html .= "<h2>Bagian {$n}</h2><p>" . str_repeat( $line, 15 ) . '</p>';
	}
	$article = [ 'title' => "{$keyword} {$lang} baru", 'focus_keyword' => $keyword, 'slug' => sanitize_title( "{$keyword} {$lang}" ), 'meta_description' => 'm', 'summary' => 's', 'content_html' => $html, 'faq' => array_fill( 0, 3, [ 'q' => 'Q', 'a' => 'A' ] ), 'tags' => [], 'categories' => [] ];
	return [ 200, [ 'model' => 'fake', 'choices' => [ [ 'message' => [ 'content' => wp_json_encode( [ $lang => $article ] ) ] ] ] ] ];
}

/** A video row with stored articles (lang => post ID). */
function video( string $video, array $posts, array $data = [] ): void {
	global $wpdb;
	$wpdb->insert( Db::table( 'videos' ), $data + Languages::db_columns( $posts ) + [ 'video_id' => $video, 'title' => $video, 'status' => 'published', 'model' => 'fake', 'prompt_version' => 'old', 'transcript' => 'Halo semua.', 'transcript_lang' => 'id', 'description' => '', 'created_at' => Db::now(), 'updated_at' => Db::now() ] );
}

function video_row( string $video ): array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $video ), ARRAY_A );
}

$secrets = [ 'youtube_api_key' => 'yt', 'supadata_api_key' => 'su', 'gemini_api_key' => 'ge', 'openai_api_key' => 'op', 'smtp_pass' => 'sm' ];
$channel = 'UC' . str_repeat( 'a', 22 );

switch ( $step ) {
	case 'install':
		require ABSPATH . 'wp-admin/includes/upgrade.php';
		wp_install( 'Test', 'admin', 'admin@example.com', false, '', 'password' );
		break;

	case 'activate':
		check( 'plugin activates', activate_plugin( 'shortsmith/shortsmith.php' ), null );
		check( 'no pending migrations', Migrator::pending(), [] );
		check( 'no key warning on a new install', str_contains( notices(), 'cannot be read' ), false );
		break;

	case 'legacy': // The database as version 0.20.0 left it.
		$stored = [ 'channel_id' => $channel, 'min_words' => 700 ];
		foreach ( $secrets as $key => $plain ) {
			$nonce          = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$stored[ $key ] = 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, hash( 'sha256', wp_salt( 'auth' ) . '|shortsmith', true ) ) );
		}
		update_option( Settings::OPTION, $stored, false );
		update_option( Migrator::OPTION_APPLIED, array_slice( Migrator::all(), 0, 12 ), false );
		update_option( Migrator::OPTION_VERSION, '0.20.0', false );
		break;

	case 'migrated':
		check( 'update ran all migrations', Migrator::pending(), [] );
		check( 'update kept the keys', array_intersect_key( Settings::all(), $secrets ), $secrets );
		break;

	case 'new-salt':
		check( 'keys survive a salt change', array_intersect_key( Settings::all(), $secrets ), $secrets );
		check( 'other settings are kept', Settings::get( 'min_words' ), 700 );
		check( 'no key warning', str_contains( notices(), 'cannot be read' ), false );
		Settings::override( [ 'supadata_api_key' => '' ] + Settings::all() );
		check( 'key warning', str_contains( notices(), 'cannot be read: Supadata API key.' ), true );
		break;

	case 'uploads':
		Settings::save( [ 'uploads_limit' => 120 ] + Settings::all() );
		$pages = 0;
		fake_http(
			static function ( string $url ) use ( &$pages ): array {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
				if ( str_contains( $url, '/playlistItems' ) ) {
					++$pages;
					$page = (int) ( $q['pageToken'] ?? 0 );
					$item = static fn( $n ) => [ 'contentDetails' => [ 'videoId' => sprintf( 'video%06d', $n ), 'videoPublishedAt' => gmdate( 'c', 1700000000 - $n * 60 ) ], 'snippet' => [ 'title' => "Video {$n}" ] ];
					return [ 200, [ 'items' => array_map( $item, range( $page * 50, $page * 50 + 49 ) ), 'nextPageToken' => (string) ( $page + 1 ) ] ];
				}
				if ( str_contains( $url, '/v3/videos' ) ) {
					return [ 200, [ 'items' => array_map( static fn( $id ) => [ 'id' => $id, 'snippet' => [ 'title' => $id ], 'contentDetails' => [ 'duration' => 'PT30S' ] ], explode( ',', $q['id'] ) ) ] ];
				}
				return [ 200 ]; // The /shorts/ page.
			}
		);
		$res = ( new Pipeline() )->fetch();
		check( 'fetch succeeds', $res['ok'] && $res['done'], true );
		check( 'reads 3 pages', $pages, 3 );
		check( 'stores exactly the limit', (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::table( 'videos' ) ), 120 );
		break;

	case 'unseen':
		$post    = wp_insert_post( [ 'post_title' => 'x', 'post_status' => 'draft', 'meta_input' => [ '_shortsmith_video_id' => 'has-article' ] ] );
		$trashed = wp_insert_post( [ 'post_title' => 'x', 'post_status' => 'trash', 'meta_input' => [ '_shortsmith_video_id' => 'in-trash' ] ] );
		$new     = array_map( static fn( $n ) => "new{$n}", range( 1, 1000 ) );
		$before  = $wpdb->num_queries;
		$unseen  = ( new Duplicate_Detector() )->unseen( array_merge( [ 'video000001', 'has-article', 'in-trash' ], $new ) );
		check( 'only new videos are left', $unseen, array_merge( [ 'in-trash' ], $new ) );
		check( '2 queries for 1000 videos', $wpdb->num_queries - $before, 2 );
		wp_delete_post( $post, true );
		wp_delete_post( $trashed, true );
		break;

	case 'language-retry':
		$vid     = 'video000002';
		$limited = true;
		add_filter( 'pre_wp_mail', '__return_true' );
		$wpdb->update( Db::table( 'videos' ), [ 'transcript' => 'Halo semua.', 'transcript_lang' => 'id' ], [ 'video_id' => $vid ] );
		fake_http(
			static function ( string $url, array $args ) use ( &$limited ): array {
				if ( ! str_contains( $url, '/chat/completions' ) ) {
					return [ 404 ];
				}
				$lang = json_decode( $args['body'], true )['response_format']['json_schema']['schema']['required'][0];
				if ( 'en' === $lang && $limited ) {
					return [ 429, [ 'message' => 'quota' ], [ 'retry-after' => '3600' ] ];
				}
				$article = [ 'title' => "Title {$lang}", 'slug' => "title-{$lang}", 'meta_description' => 'm', 'summary' => 's', 'content_html' => '<p>Text.</p>', 'faq' => [], 'tags' => [], 'categories' => [] ];
				return [ 200, [ 'model' => 'fake', 'choices' => [ [ 'message' => [ 'content' => wp_json_encode( [ $lang => $article ] ) ] ] ] ] ];
			}
		);
		$langs = static function () use ( $vid, $wpdb ): array {
			return array_keys( Languages::posts_map( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ) ) );
		};
		( new Pipeline() )->run( false, $vid );
		check( 'the first language is saved', $langs(), [ 'id' ] );
		$at = (int) wp_next_scheduled( Scheduler::HOOK_RETRY, [ $vid ] );
		check( 'the limited language is planned', $at > time(), true );
		wp_unschedule_event( $at, Scheduler::HOOK_RETRY, [ $vid ] );
		$limited = false;
		Scheduler::handle_retry( $vid );
		check( 'the retry adds the language', $langs(), [ 'id', 'en' ] );
		break;

	case 'ajax-wait':
		$calls = 0;
		fake_http(
			static function () use ( &$calls ): array {
				++$calls;
				return [ 429, [], [ 'retry-after' => '20' ] ];
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		$start = time();
		try {
			Shortsmith\Http::json( 'GET', 'https://example.com' );
		} catch ( RuntimeException $e ) {
			check( 'a button does not wait 20 seconds', [ $e->getCode(), $calls, time() - $start < 5 ], [ 429, 1, true ] );
		}
		break;

	case 'rate-limit':
		$vid   = 'video000000';
		$calls = 0;
		fake_http(
			static function () use ( &$calls ): array {
				++$calls;
				return [ 429, [ 'message' => 'slow down' ], [ 'retry-after' => '3600' ] ];
			}
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		( new Pipeline() )->run( true, $vid );
		check( 'a dry-run plans no retry', wp_next_scheduled( Scheduler::HOOK_RETRY, [ $vid ] ), false );
		for ( $i = 1; $i <= Scheduler::MAX_RETRIES; $i++ ) {
			$calls = 0;
			1 === $i ? ( new Pipeline() )->run( false, $vid ) : Scheduler::handle_retry( $vid );
			check( "try {$i}: a long wait is not retried in the same request", $calls, 1 );
			$at = (int) wp_next_scheduled( Scheduler::HOOK_RETRY, [ $vid ] );
			check( "try {$i}: planned in 6 hours", abs( $at - time() - 6 * HOUR_IN_SECONDS ) < 60, true );
			wp_unschedule_event( $at, Scheduler::HOOK_RETRY, [ $vid ] ); // WordPress does this before it runs the event.
		}
		Scheduler::handle_retry( $vid );
		check( 'no retry after the last one', wp_next_scheduled( Scheduler::HOOK_RETRY, [ $vid ] ), false );
		$calls = 0;
		$wpdb->update( Db::table( 'videos' ), [ 'status' => 'skipped' ], [ 'video_id' => $vid ] );
		Scheduler::handle_retry( $vid );
		check( 'a video skipped by hand is left alone', $calls, 0 );
		Scheduler::retry_later( 'video000001' ); // For the deactivate step.
		break;

	case 'hreflang':
		$ids = [];
		foreach ( [ 'id' => 'publish', 'en' => 'draft' ] as $lang => $status ) {
			$ids[ $lang ] = wp_insert_post( [ 'post_title' => $lang, 'post_content' => 'x', 'post_status' => $status ] );
		}
		update_post_meta( $ids['id'], '_shortsmith_alts', wp_json_encode( $ids ) );
		$head = static function () use ( $ids ): string {
			$GLOBALS['wp_query'] = new WP_Query( [ 'p' => $ids['id'] ] );
			the_post();
			ob_start();
			Seo::print_head();
			return ob_get_clean();
		};
		check( 'no x-default for one published language', str_contains( $head(), 'x-default' ), false );
		wp_publish_post( $ids['en'] );
		check( 'x-default for two published languages', str_contains( $head(), 'x-default' ), true );
		break;

	case 'keywords':
		article( 'kw000000001', 'laravel queue' );
		article( 'kw000000002', 'redis cache', 'draft' );
		article( 'kw000000003', 'in the trash', 'trash' );
		article( 'kw000000004', 'english one', 'publish', 'en' );
		check( 'used keywords: other videos, same language, newest first', Keywords::used( 'id', 'kw000000009' ), [ 'redis cache', 'laravel queue' ] );
		check( 'a video does not block itself', Keywords::used( 'id', 'kw000000001' ), [ 'redis cache' ] );

		$vid     = 'video000003';
		$prompts = [];
		$wpdb->update( Db::table( 'videos' ), [ 'transcript' => 'Halo semua.', 'transcript_lang' => 'id' ], [ 'video_id' => $vid ] );
		Settings::override( [ 'target_languages' => 'id' ] + Settings::all() );
		fake_http(
			static function ( string $url, array $args ) use ( &$prompts ): array {
				if ( ! str_contains( $url, '/chat/completions' ) ) {
					return [ 404 ];
				}
				$prompts[] = json_decode( $args['body'], true )['messages'][1]['content'];
				$article   = [ 'title' => 'Laravel Queue untuk pemula', 'focus_keyword' => 'Laravel Queue', 'slug' => 'q', 'meta_description' => 'm', 'summary' => 's', 'content_html' => '<p>Text.</p>', 'faq' => [], 'tags' => [], 'categories' => [] ];
				return [ 200, [ 'model' => 'fake', 'choices' => [ [ 'message' => [ 'content' => wp_json_encode( [ 'id' => $article ] ) ] ] ] ] ];
			}
		);
		( new Pipeline() )->run( false, $vid );
		check( 'the first prompt lists used keywords', str_contains( $prompts[0], '["redis cache","laravel queue"]' ), true );
		check( 'the revision names the conflict', str_contains( $prompts[1], 'is already used by another article' ), true );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, error FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A );
		check( 'a conflict that stays is a draft', [ $row['status'], str_contains( (string) $row['error'], 'already used' ) ], [ 'drafted', true ] );
		break;

	case 'auto-links':
		$target = article( 'li000000001', 'nginx proxy' );
		article( 'li000000002', 'docker compose', 'draft' );
		article( 'li000000003', 'english phrase', 'publish', 'en' );
		$source = article( 'li000000004', 'server linux', 'publish', 'id', '<p>Server linux dengan nginx proxy, docker compose, english phrase, dan apache baru.</p>' );
		$show   = static function ( int $id ): string {
			$GLOBALS['wp_query'] = new WP_Query( [ 'p' => $id ] );
			the_post();
			return apply_filters( 'the_content', get_the_content() );
		};
		$count = static fn() => substr_count( $show( $source ), '<a ' );
		check( 'off by default', $count(), 0 );
		Settings::save( [ 'auto_links' => 1 ] + Settings::all() );
		check( 'links only to a published article in the same language', [ $count(), str_contains( $show( $source ), '<a href="' . esc_url( get_permalink( $target ) ) . '">nginx proxy</a>' ) ], [ 1, true ] );
		check( 'the stored article is unchanged', str_contains( get_post( $source )->post_content, '<a ' ), false );
		$new = article( 'li000000005', 'apache baru' );
		check( 'an old article links to a new one', $count(), 2 );
		wp_update_post( [ 'ID' => $new, 'meta_input' => [ '_shortsmith_focus_keyword' => 'lain' ] ] );
		check( 'a refreshed keyword is used at once', $count(), 1 );
		wp_trash_post( $target );
		check( 'no link to a trashed article', $count(), 0 );
		Settings::save( [ 'auto_links' => 0 ] + Settings::all() );
		break;

	case 'indexnow':
		$planned = static fn( int $id, ...$more ) => wp_next_scheduled( Index_Now::HOOK, [ $id, ...$more ] );
		update_option( 'permalink_structure', '/%postname%/' );
		$GLOBALS['wp_rewrite']->init();
		update_option( 'blog_public', 0 );
		check( 'not for a site hidden from search engines', $planned( article( 'in000000001', 'a' ) ), false );
		update_option( 'blog_public', 1 );
		check( 'not for a draft', $planned( article( 'in000000002', 'b', 'draft' ) ), false );
		check( 'not for other posts', $planned( wp_insert_post( [ 'post_title' => 'c', 'post_content' => 'c', 'post_status' => 'publish' ] ) ), false );
		update_option( 'rank_math_modules', [ 'instant-indexing' ] );
		check( 'not when Rank Math does it', $planned( article( 'in000000003', 'd' ) ), false );
		delete_option( 'rank_math_modules' );
		$id = article( 'in000000004', 'e' );
		check( 'planned after publishing', (bool) $planned( $id ), true );

		$key = Index_Now::key();
		file_put_contents( ABSPATH . '.htaccess', "FallbackResource /index.php\n" );
		$file = wp_remote_get( "http://localhost/{$key}.txt" );
		check( 'the key file is served', [ wp_remote_retrieve_response_code( $file ), wp_remote_retrieve_body( $file ) ], [ 200, $key ] );
		check( 'another key is not', wp_remote_retrieve_response_code( wp_remote_get( 'http://localhost/' . str_repeat( 'a', 32 ) . '.txt' ) ), 404 );

		$sent = [];
		$code = 202;
		fake_http( static function ( string $url, array $args ) use ( &$sent, &$code ): array {
			$sent[] = [ $url, json_decode( $args['body'], true ) ];
			return [ $code ];
		} );
		do_action( Index_Now::HOOK, $id );
		check( 'sends the URL', $sent, [ [ 'https://api.indexnow.org/indexnow', [ 'host' => 'localhost', 'key' => $key, 'keyLocation' => "http://localhost/{$key}.txt", 'urlList' => [ get_permalink( $id ) ] ] ] ] );
		$other = static fn() => 'https://en.example.com:8443/e/';
		add_filter( 'post_link', $other );
		do_action( Index_Now::HOOK, $id );
		remove_filter( 'post_link', $other );
		check( 'the key file is on the domain of the article', [ $sent[1][1]['host'], $sent[1][1]['keyLocation'] ], [ 'en.example.com', "https://en.example.com:8443/{$key}.txt" ] );
		$code = 429;
		do_action( Index_Now::HOOK, $id );
		check( 'a rate limit is tried again', (bool) $planned( $id, 2 ), true );
		do_action( Index_Now::HOOK, $id, 3 );
		check( 'but not forever', $planned( $id, 4 ), false );
		$code = 403;
		do_action( Index_Now::HOOK, $id, 5 );
		check( 'a rejected key is in the log', (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::table( 'logs' ) . " WHERE event = 'indexnow_failed' AND message LIKE '%HTTP 403%'" ), 1 );
		wp_trash_post( $id );
		$sent = [];
		do_action( Index_Now::HOOK, $id );
		Settings::save( [ 'indexnow' => 0 ] + Settings::all() );
		check( 'nothing is sent for a trashed article', $sent, [] );
		check( 'nothing is planned when off', $planned( article( 'in000000005', 'f' ) ), false );
		update_option( 'permalink_structure', '' );
		break;

	case 'network': // Requests that time out.
		add_filter( 'pre_wp_mail', '__return_true' );
		$calls = 0; // Only the first AI answer arrives.
		add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$calls ) {
			return str_contains( $url, '/transcript' ) || $calls > 1 ? new WP_Error( 'http_request_failed', 'timed out' ) : $pre;
		}, 20, 3 );
		fake_http( static function ( string $url, array $args ) use ( &$calls ): array {
			if ( ! str_contains( $url, '/chat/completions' ) ) {
				return [ 404 ];
			}
			++$calls;
			$answer = good_answer( 'id', 'kata jaringan' );
			$answer[1]['choices'][0]['message']['content'] = str_replace( 'Bagian 2', 'Bagian 1', $answer[1]['choices'][0]['message']['content'] ); // Needs a revision.
			return $answer;
		} );
		$planned = static fn( string $vid ) => (bool) wp_next_scheduled( Scheduler::HOOK_RETRY, [ $vid ] );
		video( 'net00000001', [], [ 'status' => 'pending', 'transcript' => null, 'model' => '' ] );
		( new Pipeline() )->run( false, 'net00000001' );
		check( 'a transcript timeout fails and is planned', [ video_row( 'net00000001' )['status'], $planned( 'net00000001' ) ], [ 'failed', true ] );

		Settings::override( [ 'target_languages' => 'id' ] + Settings::all() );
		video( 'net00000002', [], [ 'status' => 'pending', 'model' => '' ] );
		( new Pipeline() )->run( true, 'net00000002' );
		check( 'a dry-run keeps the first draft', [ video_row( 'net00000002' )['status'], $planned( 'net00000002' ) ], [ 'dryrun', false ] );
		$calls = 0;
		( new Pipeline() )->run( false, 'net00000002' );
		check( 'a revision that times out is tried again later', [ $calls > 1, video_row( 'net00000002' )['status'], $planned( 'net00000002' ) ], [ true, 'failed', true ] );
		foreach ( [ 'net00000001', 'net00000002' ] as $vid ) {
			wp_clear_scheduled_hook( Scheduler::HOOK_RETRY, [ $vid ] );
			$wpdb->delete( Db::table( 'videos' ), [ 'video_id' => $vid ] );
		}
		break;

	case 'edits':
		$sent = [];
		fake_http( static function ( string $url, array $args ) use ( &$sent ): array {
			if ( ! str_contains( $url, '/chat/completions' ) ) {
				return [ 404 ];
			}
			$body   = json_decode( $args['body'], true );
			$lang   = $body['response_format']['json_schema']['schema']['required'][0];
			$sent[] = [ $lang, $body['messages'][1]['content'] ];
			return good_answer( $lang, 'kata edit ' . substr( md5( $args['body'] ), 0, 8 ) ); // Unique, or it would need a revision.
		} );
		Settings::override( [ 'target_languages' => 'id,en', 'featured_image' => 0 ] + Settings::all() );
		$text = static fn( int $id ): string => get_post( $id )->post_content;
		$ids  = [ 'id' => article( 'ed000000001', 'edit satu' ), 'en' => article( 'ed000000001', 'edit one', 'publish', 'en' ) ];
		video( 'ed000000001', $ids );
		check( 'a new article is not edited', Manual_Edits::of( $ids ), [] );
		wp_update_post( [ 'ID' => $ids['id'], 'post_status' => 'draft' ] );
		wp_publish_post( $ids['id'] );
		check( 'a status change is not an edit', Manual_Edits::of( $ids ), [] );
		wp_update_post( [ 'ID' => $ids['id'], 'post_content' => 'My own text.' ] );
		check( 'a text change is an edit', array_keys( Manual_Edits::of( $ids ) ), [ 'id' ] );

		$trashed = article( 'ed000000002', 'sampah' );
		video( 'ed000000002', [ 'id' => $trashed ] );
		wp_trash_post( $trashed );
		$own = article( 'ed000000003', 'milik sendiri' );
		video( 'ed000000003', [ 'id' => $own ] );
		wp_update_post( [ 'ID' => $own, 'post_content' => 'Mine.' ] );
		check( 'edited and trashed articles are not outdated', array_column( Pipeline::outdated( 100 ), 'video_id' ), [ 'ed000000001' ] );
		check( 'the count matches', Pipeline::outdated_count(), 1 );

		( new Pipeline() )->run_refresh();
		check( 'a bulk update only writes the unedited language', array_column( $sent, 0 ), [ 'en' ] );
		check( 'and keeps the edited text', [ $text( $ids['id'] ), str_contains( $text( $ids['en'] ), 'Bagian 4' ) ], [ 'My own text.', true ] );
		check( 'the video is up to date', [ video_row( 'ed000000001' )['prompt_version'], Pipeline::outdated_count() ], [ Prompt::VERSION, 0 ] );
		( new Pipeline() )->run_refresh( 'ed000000003' );
		check( 'a requested update replaces the text', [ str_contains( $text( $own ), 'Bagian 4' ), Manual_Edits::of( [ $own ] ) ], [ true, [] ] );

		// Translations come from the article on the site, not from the stored AI answer. Trashed articles cost nothing.
		$wpdb->query( 'UPDATE ' . Db::table( 'videos' ) . " SET status = 'skipped' WHERE video_id LIKE 'video%'" );
		$wpdb->update( Db::table( 'videos' ), [ 'payload' => wp_json_encode( [ 'id' => [ 'title' => 'Old', 'content_html' => '<p>Stale text.</p>' ] ] ) ], [ 'video_id' => 'ed000000003' ] );
		wp_update_post( [ 'ID' => $own, 'post_content' => '<!-- wp:paragraph --><p>Corrected by hand.</p><!-- /wp:paragraph -->' ] );
		$sent = [];
		( new Pipeline() )->run_complete();
		check( 'only the video outside the trash is translated', array_column( $sent, 0 ), [ 'en' ] );
		check( 'from the corrected text', [ str_contains( $sent[0][1], 'Corrected by hand.' ), str_contains( $sent[0][1], 'Stale text.' ), str_contains( $sent[0][1], 'wp:paragraph' ) ], [ true, false, false ] );
		check( 'the translation is published like its source', get_post_status( Languages::posts_map( video_row( 'ed000000003' ) )['en'] ), 'publish' );
		( new Pipeline() )->run_complete( 'ed000000002' );
		check( 'a trashed article is not translated on request', count( $sent ), 1 );

		$opened = article( 'ed000000004', 'dibuka' );
		update_post_meta( $opened, '_edit_lock', time() . ':1' );
		$migration = require SHORTSMITH_DIR . 'migrations/2026_12_31_000014_mark_edited_articles.php';
		$migration['up']();
		$migration['up']();
		wp_cache_flush();
		check( 'the update marks articles opened in the editor, once', get_post_meta( $opened, Manual_Edits::META ), [ '1' ] );
		break;

	case 'dry-run-fails': // A failed dry-run must not queue a video that was not in the queue.
		add_filter( 'pre_wp_mail', '__return_true' );
		fake_http( static fn(): array => [ 400, [ 'message' => 'no' ] ] );
		foreach ( [ 'skipped', 'duplicate', 'dryrun', 'needs_transcript', 'pending' ] as $i => $status ) {
			$vid = "dry0000000{$i}";
			video( $vid, [], [ 'status' => $status, 'model' => '' ] );
			( new Pipeline() )->run( true, $vid );
			$row = video_row( $vid );
			check( "a failed dry-run of a {$status} video", [ $row['status'], str_contains( (string) $row['error'], '[generate_ai]' ) ], [ 'pending' === $status ? 'failed' : $status, true ] );
		}
		video( 'dry00000009', [], [ 'status' => 'skipped', 'model' => '' ] );
		( new Pipeline() )->run( false, 'dry00000009' );
		check( 'a failed real run is still retried', video_row( 'dry00000009' )['status'], 'failed' );
		$wpdb->query( 'DELETE FROM ' . Db::table( 'videos' ) . " WHERE video_id LIKE 'dry%'" );
		break;

	case 'temperature': // Reasoning models only accept their default temperature.
		$sent = [];
		fake_http( static function ( string $url, array $args ) use ( &$sent ): array {
			$body   = json_decode( $args['body'], true );
			$sent[] = [ isset( $body['temperature'] ), $body['response_format']['type'] ?? '' ];
			return isset( $body['temperature'] )
				? [ 400, [ 'error' => [ 'message' => "Unsupported value: 'temperature' does not support 0.5 with this model." ] ] ]
				: good_answer( 'id', 'kata suhu' );
		} );
		$res = ( new Shortsmith\Provider_Openai() )->generate( [ 'video_id' => 'x' ], 'Halo.', '', [ 'langs' => [ 'id' ] ] );
		check( 'the request is repeated without temperature, in the same format', [ $res['model'], $sent ], [ 'fake', [ [ true, 'json_schema' ], [ false, 'json_schema' ] ] ] );
		break;

	case 'edited-faq':
		$section = '<section class="shortsmith-faq"><h2>FAQ</h2><h3>Q&amp;A baru?</h3><p>Jawaban <em>baru</em>.</p></section>';
		$id      = article( 'fq000000001', 'faq', 'publish', 'id', "<p>Isi.</p>{$section}" );
		update_post_meta( $id, '_shortsmith_faq', wp_json_encode( [ [ 'q' => 'Lama?', 'a' => 'Lama.' ] ] ) );
		video( 'fq000000001', [ 'id' => $id ], [ 'published_at' => Db::now() ] );
		$head = static function () use ( $id ): string {
			$GLOBALS['wp_query'] = new WP_Query( [ 'p' => $id ] );
			the_post();
			ob_start();
			Seo::print_head();
			return ob_get_clean();
		};
		check( 'the schema has the FAQ on the page', [ str_contains( $head(), '"Q\u0026A baru?"' ), str_contains( $head(), 'Jawaban baru.' ), str_contains( $head(), 'Lama' ) ], [ true, true, false ] );
		$source = ( new ReflectionMethod( Pipeline::class, 'source_article' ) )->invoke( new Pipeline(), [ 'id' => $id ] );
		check( 'translations use it too', $source['faq'], [ [ 'q' => 'Q&A baru?', 'a' => 'Jawaban baru.' ] ] );
		wp_update_post( [ 'ID' => $id, 'post_content' => '<p>Isi.</p>' ] );
		check( 'no FAQ schema after the FAQ was removed', str_contains( $head(), 'FAQPage' ), false );
		break;

	case 'reuse': // Dry-run results and duplicates.
		$calls = 0;
		fake_http( static function ( string $url ) use ( &$calls ): array {
			if ( ! str_contains( $url, '/chat/completions' ) ) {
				return [ 404 ];
			}
			++$calls;
			return good_answer( 'id', 'kata ulang' );
		} );
		Settings::override( [ 'target_languages' => 'id', 'featured_image' => 0 ] + Settings::all() );
		$text = 'Halo semua ' . implode( ' ', array_map( static fn( $n ) => 'kata' . chr( 97 + $n ), range( 0, 24 ) ) );
		video( 'ru000000001', [], [ 'status' => 'pending', 'model' => '', 'transcript' => $text ] );
		$run = static function ( string $vid, bool $dry = false, string $mode = '' ): array {
			( new Pipeline() )->run( $dry, $vid, null, 0, '', $mode );
			$row = video_row( $vid );
			return [ $row['status'], count( Languages::posts_map( $row ) ) ];
		};
		check( 'dry-run', $run( 'ru000000001', true ), [ 'dryrun', 0 ] );
		$calls = 0;
		Settings::override( [ 'monthly_token_budget' => 1 ] + Settings::all() );
		update_option( 'shortsmith_usage', [ 'month' => wp_date( 'Y-m' ), 'in' => 5, 'out' => 5 ] );
		$run( 'ru000000001', false, 'saved' );
		$row = video_row( 'ru000000001' );
		check( 'the result becomes the article without AI, also over the budget', [ $calls, $row['status'], str_contains( get_post( Languages::posts_map( $row )['id'] )->post_content, 'Bagian 4' ), $row['model'] ], [ 0, 'published', true, 'fake' ] );
		delete_option( 'shortsmith_usage' );

		video( 'ru000000002', [], [ 'status' => 'pending', 'model' => '', 'transcript' => $text ] );
		check( 'the same transcript is a duplicate', $run( 'ru000000002' ), [ 'duplicate', 0 ] );
		check( 'found before the AI is used', $calls, 0 );
		$made = $run( 'ru000000002', false, 'anyway' );
		check( 'create anyway writes the article', [ in_array( $made[0], Shortsmith\Post_Sync::SYNCED, true ), $made[1], $calls > 0 ], [ true, 1, true ] );

		remove_all_filters( 'pre_http_request' );
		fake_http( static fn(): array => [ 400, [ 'message' => 'no' ] ] );
		add_filter( 'pre_wp_mail', '__return_true' );
		video( 'ru000000003', [], [ 'status' => 'duplicate', 'model' => '', 'transcript' => $text ] );
		check( 'a failure keeps the video out of the queue', $run( 'ru000000003', false, 'anyway' ), [ 'duplicate', 0 ] );
		break;

	case 'list-failed': // The YouTube list fails and the job goes on in a second request.
		$wpdb->query( 'UPDATE ' . Db::table( 'videos' ) . " SET status = 'skipped', is_short = 0" );
		fake_http( static fn( string $url ): array => str_contains( $url, '/chat/completions' ) ? good_answer( 'id', 'kata daftar' ) : [ 400, [ 'message' => 'no' ] ] );
		add_filter( 'pre_wp_mail', '__return_true' );
		Settings::override( [ 'target_languages' => 'id', 'featured_image' => 0, 'channel_id' => $channel, 'youtube_api_key' => 'x' ] + Settings::all() );
		foreach ( [ 1, 2 ] as $n ) {
			video( "lf00000000{$n}", [], [ 'status' => 'pending', 'model' => '', 'is_short' => 1 ] );
		}
		update_option( 'shortsmith_last_run', 1, false );
		Shortsmith\Jobs::add( [ 'kind' => 'run' ] );
		$_SERVER['REQUEST_TIME'] = 0; // Out of time after the first video.
		$job = Shortsmith\Jobs::next();
		( new Pipeline( (int) $job['id'] ) )->run();
		$job = Shortsmith\Jobs::next();
		check( 'the job waits and knows about the failure', [ (int) $job['failed'], '' !== $job['since'] ], [ 1, true ] );
		$_SERVER['REQUEST_TIME'] = time();
		( new Pipeline( (int) $job['id'] ) )->run( false, '', null, (int) $job['video_limit'], $job['since'] );
		check( 'the job is finished', Shortsmith\Jobs::next(), null );
		check( 'but the run does not count as successful', (int) get_option( 'shortsmith_last_run' ), 1 );
		break;

	case 'migration-lock':
		$applied = Migrator::applied();
		update_option( Migrator::OPTION_APPLIED, array_slice( $applied, 0, -1 ), false );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = 'shortsmith_' . md5( DB_NAME . $wpdb->prefix );
		check( 'another request has the lock', $other->get_var( "SELECT GET_LOCK( '{$name}', 0 )" ), '1' );
		check( 'migrations wait for it', [ Migrator::run(), count( Migrator::pending() ) ], [ [], 1 ] );
		$other->query( "SELECT RELEASE_LOCK( '{$name}' )" );
		check( 'and run afterwards', [ count( Migrator::run() ), Migrator::pending() ], [ 1, [] ] );
		break;

	case 'search-console':
		$pair = openssl_pkey_new( [ 'private_key_bits' => 2048 ] );
		openssl_pkey_export( $pair, $private );
		$id   = article( 'gs000000001', 'peringkat' );
		$sent = [];
		$code = 200;
		fake_http( static function ( string $url, array $args ) use ( &$sent, &$code, $id ): array {
			$sent[] = [ $url, $args ];
			return str_contains( $url, 'oauth2' )
				? [ 200, [ 'access_token' => 'tok' ] ]
				: [ $code, 200 === $code ? [ 'rows' => [ [ 'keys' => [ get_permalink( $id ) ], 'clicks' => 3, 'impressions' => 40, 'position' => 11.23 ] ] ] : [ 'error' => [ 'message' => 'no access' ] ] ];
		} );
		Shortsmith\Search_Console::daily();
		check( 'nothing is sent without a key', $sent, [] );
		Settings::save( Settings::sanitize( [ 'gsc_key' => str_replace( "\n", '', wp_json_encode( [ 'client_email' => 'a@b.c', 'private_key' => $private ], JSON_PRETTY_PRINT ) ), 'gsc_site' => 'sc-domain:example.com' ] + Settings::all() ) );
		Shortsmith\Search_Console::daily();
		parse_str( $sent[0][1]['body'], $form );
		[ $head, $claims, $signature ] = explode( '.', $form['assertion'] );
		$decode = static fn( string $s ) => base64_decode( strtr( $s, '-_', '+/' ) );
		check( 'the request is signed by the key', openssl_verify( "{$head}.{$claims}", $decode( $signature ), openssl_pkey_get_details( $pair )['key'], OPENSSL_ALGO_SHA256 ), 1 );
		check( 'read-only access', json_decode( $decode( $claims ), true )['scope'], 'https://www.googleapis.com/auth/webmasters.readonly' );
		check( 'the property is in the address', [ str_contains( $sent[1][0], '/sites/sc-domain%3Aexample.com/searchAnalytics/query' ), $sent[1][1]['headers']['Authorization'] ], [ true, 'Bearer tok' ] );
		$numbers = [ 'clicks' => 3, 'impressions' => 40, 'position' => 11.2 ];
		check( 'numbers per article', Shortsmith\Search_Console::stored()['posts'], [ $id => $numbers ] );
		wp_set_current_user( 1 );
		check( 'shown with the article', str_contains( Admin::lang_badge( 'id', $id ), '3 clicks, 40 impressions, position 11.2' ), true );
		$code = 403;
		add_filter( 'pre_wp_mail', '__return_true' );
		Shortsmith\Search_Console::daily();
		$stored = Shortsmith\Search_Console::stored();
		check( 'an error keeps the last numbers', [ str_contains( $stored['error'], 'no access' ), $stored['posts'] ], [ true, [ $id => $numbers ] ] );
		Settings::save( [ 'gsc_key' => '' ] + Settings::all() );
		break;

	case 'cleanup':
		$old  = gmdate( 'Y-m-d H:i:s', time() - 5 * YEAR_IN_SECONDS );
		$data = [ 'created_at' => $old, 'payload' => '{}', 'payload_pruned_at' => $old ];
		video( 'cl000000001', [], $data + [ 'updated_at' => $old ] );
		video( 'cl000000002', [], $data );
		Cleanup::run();
		check( 'data that came back is pruned again', [ video_row( 'cl000000001' )['payload'], video_row( 'cl000000001' )['transcript'] ], [ null, null ] );
		check( 'recently used data stays', video_row( 'cl000000002' )['payload'], '{}' );
		check( 'the second run finds nothing', Cleanup::run()['pruned'], 0 );
		break;

	case 'lock':
		$value = static fn() => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lock::NAME ) );
		check( 'lock acquired', Lock::acquire(), true );
		sleep( 1 );
		Lock::touch();
		check( 'the heartbeat moves', abs( time() - (int) $value() ) < 1 && Lock::mine(), true );
		$wpdb->update( $wpdb->options, [ 'option_value' => '9999999999' ], [ 'option_name' => Lock::NAME ] ); // Another process took over.
		sleep( 1 );
		Lock::touch();
		Lock::release();
		check( 'the lock of another process stays', [ $value(), Lock::mine() ], [ '9999999999', false ] );
		$wpdb->delete( $wpdb->options, [ 'option_name' => Lock::NAME ] );
		Lock::acquire();
		Lock::release();
		check( 'the own lock is released', $value(), null );
		break;

	case 'full-slots':
		Settings::override( [ 'publish_mode' => 'auto', 'publish_per_day' => 1, 'featured_image' => 0 ] + Settings::all() );
		for ( $i = 0; $i <= 61; $i++ ) {
			video( "sl{$i}", [], [ 'publish_at' => wp_date( 'Y-m-d 09:00:00', time() + $i * DAY_IN_SECONDS ) ] );
		}
		$article = json_decode( good_answer( 'id', 'slot penuh' )[1]['choices'][0]['message']['content'], true );
		$res     = ( new Publisher() )->publish( [ 'video_id' => 'sl-new' ], $article, false );
		check( 'without a free slot the draft says why', [ $res['status'], str_contains( implode( $res['warnings'] ), 'no free publish slot' ) ], [ 'drafted', true ] );
		$wpdb->query( 'DELETE FROM ' . Db::table( 'videos' ) . " WHERE video_id LIKE 'sl%'" );
		break;

	case 'emails':
		$mails = [];
		add_filter( 'pre_wp_mail', static function ( $pre, $mail ) use ( &$mails ) {
			$mails[] = $mail['subject'];
			return true;
		}, 10, 2 );
		$key = Logger::exception_context( new RuntimeException( 'x', 401 ) );
		Logger::warning( 'run_summary', 'Run summary' );
		Logger::error( 'process_failed', 'HTTP 503 from a.com: x', 'v1', Logger::exception_context( new RuntimeException( 'x', 503 ) ) );
		check( 'no email for a summary or a retried failure', $mails, [] );
		Logger::warning( 'language_failed', 'HTTP 401 from a.com: x', 'v1', $key );
		Logger::error( 'process_failed', 'HTTP 401 from a.com: x', 'v2', $key );
		check( 'one email for a rejected key', $mails, [ '[Shortsmith] Action needed: language_failed' ] );

		$wpdb->insert( Db::table( 'videos' ), [ 'video_id' => 'stuck000001', 'title' => 'S', 'status' => 'processing', 'attempts' => 3 ] );
		$recover = new ReflectionMethod( Pipeline::class, 'recover_stuck' );
		$recover->invoke( new Pipeline() );
		check( 'a stuck video without attempts left fails', $wpdb->get_var( 'SELECT status FROM ' . Db::table( 'videos' ) . " WHERE video_id = 'stuck000001'" ), 'failed' );
		check( 'and is emailed', count( $mails ), 2 );
		$wpdb->update( Db::table( 'videos' ), [ 'status' => 'processing', 'attempts' => 1 ], [ 'video_id' => 'stuck000001' ] );
		$recover->invoke( new Pipeline() );
		check( 'one with attempts left waits', $wpdb->get_var( 'SELECT status FROM ' . Db::table( 'videos' ) . " WHERE video_id = 'stuck000001'" ), 'pending' );
		check( 'without an email', count( $mails ), 2 );
		$wpdb->delete( Db::table( 'videos' ), [ 'video_id' => 'stuck000001' ] );
		break;

	case 'tracker':
		$sent   = [];
		$status = [ 200, [] ];
		fake_http( static function ( string $url, array $args ) use ( &$sent, &$status ): array {
			$sent[] = [ $url, $args ];
			return $status;
		} );
		$bug = static fn( string $event ) => Logger::error( $event, 'Broke with key yt-secret-key', 'v1', Logger::exception_context( new LogicException( 'x' ) ) );
		$bug( 'off' );
		check( 'nothing is sent while the switch is off', $sent, [] );

		Settings::save( [ 'youtube_api_key' => 'yt-secret-key', 'sentry_enabled' => 1, 'sentry_dsn' => 'https://abc@sentry.test/7' ] + Settings::all() );
		$bug( 'bug' );
		$bug( 'bug' );
		check( 'the same bug is sent once', count( $sent ), 1 );
		check( 'to the endpoint of the DSN', $sent[0][0], 'https://sentry.test/api/7/envelope/' );
		$lines = explode( "\n", trim( $sent[0][1]['body'] ) );
		$event = json_decode( $lines[2], true );
		check( 'envelope length', json_decode( $lines[1], true )['length'], strlen( $lines[2] ) );
		check( 'keys are masked', $event['exception']['values'][0]['value'], 'Broke with key ***' );
		check( 'the event has a stack trace', count( $event['exception']['values'][0]['stacktrace']['frames'] ) > 0, true );
		check( 'test event works', Error_Tracker::send_test(), '' );

		$status = [ 429, [], [ 'retry-after' => '120' ] ];
		$bug( 'limited' );
		$count = count( $sent );
		$bug( 'after-limit' );
		check( 'sending pauses after a rate limit', count( $sent ), $count );
		check( 'for as long as asked', abs( (int) get_option( '_transient_timeout_' . Error_Tracker::PAUSE ) - time() - 120 ) <= 2, true );
		delete_transient( Error_Tracker::PAUSE );
		$status = [ 200, [] ];
		$bug( 'limited' );
		check( 'an event that was not delivered can be sent later', count( $sent ), $count + 1 );
		break;

	case 'fatal-job': // An uncaught error outside the plugin files, while a job runs.
	case 'fatal-memory':
		fake_http( static function ( string $url, array $args ): array {
			update_option( 'test_sent', $args['body'], false );
			return [ 200, [] ];
		} );
		delete_option( 'test_sent' );
		Lock::acquire();
		if ( 'fatal-job' === $step ) {
			( static function ( string $secret ): void {
				throw new LogicException( 'boom' );
			} )( 'TOPSECRET' );
		}
		ini_set( 'memory_limit', '64M' );
		for ( $hog = []; ; ) {
			$hog[] = str_repeat( 'x', 1000 );
		}

	case 'fatal-job-check':
	case 'fatal-memory-check':
		$wpdb->delete( $wpdb->options, [ 'option_name' => Lock::NAME ] ); // Left by the process that died.
		$body = (string) get_option( 'test_sent' );
		$log  = (string) $wpdb->get_var( 'SELECT message FROM ' . Db::table( 'logs' ) . " WHERE event = 'php_fatal' ORDER BY id DESC LIMIT 1" );
		$text = 'fatal-job-check' === $step ? 'boom' : 'Allowed memory size';
		check( "{$step}: logged", str_contains( $log, $text ), true );
		check( "{$step}: sent", str_contains( $body, $text ) && str_contains( $body, '"level":"fatal"' ), true );
		check( "{$step}: no arguments", str_contains( $body, 'TOPSECRET' ), false );
		break;

	case 'deactivate':
		check( 'a retry is planned', (bool) wp_next_scheduled( Scheduler::HOOK_RETRY, [ 'video000001' ] ), true );
		deactivate_plugins( 'shortsmith/shortsmith.php' );
		check( 'deactivating removes it', wp_next_scheduled( Scheduler::HOOK_RETRY, [ 'video000001' ] ), false );
		break;
}

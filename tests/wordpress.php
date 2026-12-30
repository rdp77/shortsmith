<?php
/** One step of tests/wordpress.sh, run inside the WordPress container. Exits with 1 when a check fails. */

use Shortsmith\{Admin, Db, Error_Tracker, Lock, Logger, Duplicate_Detector, Languages, Migrator, Pipeline, Scheduler, Seo, Settings};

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
		Lock::release();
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

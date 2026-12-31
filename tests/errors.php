<?php
/** Which problems are emailed, which go to the error tracker, and what is sent. Loaded by tests/run.php. */

use Shortsmith\{Config_Error, Error_Tracker, Failure, Logger, Notifier, Temporary_Error};

$http  = static fn( int $code, string $msg = 'x' ): array => Logger::exception_context( new RuntimeException( $msg, $code ) );
$other = Logger::exception_context( new TypeError( 'bad type' ) );
$gone  = Logger::exception_context( new Temporary_Error( 'timeout' ) );
$unset = Logger::exception_context( new Config_Error( 'no key' ) );

// ---- Failure
foreach ( [ 401, 402, 403 ] as $code ) {
	t( "failure: HTTP {$code} is an account problem", Failure::is_account( $http( $code ) ), true );
}
t( 'failure: HTTP 400 for a bad key', Failure::is_account( $http( 400, 'HTTP 400 from x: API key not valid.' ) ), true );
t( 'failure: other HTTP 400', Failure::is_account( $http( 400, 'HTTP 400 from x: bad schema' ) ), false );
t( 'failure: missing setting', Failure::is_account( $unset ), true );
t( 'failure: rate limit is temporary', Failure::is_temporary( $http( 429 ) ), true );
t( 'failure: server error is temporary', Failure::is_temporary( $http( 503 ) ), true );
t( 'failure: network error is temporary', Failure::is_temporary( $gone ), true );
t( 'failure: temporary exceptions', array_map( [ Failure::class, 'temporary' ], [ new Temporary_Error( 'x' ), new RuntimeException( 'x', 429 ), new RuntimeException( 'x', 503 ), new RuntimeException( 'x', 404 ), new RuntimeException( 'x' ) ] ), [ true, true, true, false, false ] );
t( 'failure: code error is neither', [ Failure::is_temporary( $other ), Failure::is_account( $other ) ], [ false, false ] );

// ---- Email rules
foreach ( [ 'job_given_up', 'config_missing', 'budget_exceeded', 'polylang_warning', 'run_crashed', 'refresh_crashed' ] as $event ) {
	t( "email: {$event}", Notifier::is_serious( $event, [] ), true );
}
foreach ( [ 'run_summary', 'video_changed', 'video_missing', 'quality_gate', 'duplicate_content', 'needs_transcript', 'languages_failed', 'stuck_recovered', 'mail_failed', 'php_fatal' ] as $event ) {
	t( "no email: {$event}", Notifier::is_serious( $event, [] ), false );
}
t( 'no email: failure that is retried', Notifier::is_serious( 'process_failed', $other + [ 'action_needed' => false ] ), false );
t( 'email: last attempt failed', Notifier::is_serious( 'process_failed', $other + [ 'action_needed' => true ] ), true );
t( 'no email: rate limit', Notifier::is_serious( 'process_failed', $http( 429 ) ), false );
t( 'email: rejected key in any event', Notifier::is_serious( 'language_failed', $http( 401 ) ), true );
t( 'email: one per service for a rejected key', Notifier::mail_key( 'a', 'A: HTTP 401 from api.x.com: no', $http( 401 ) ), Notifier::mail_key( 'b', 'B: HTTP 401 from api.x.com: no', $http( 401 ) ) );
t( 'email: other service is separate', Notifier::mail_key( 'a', 'HTTP 401 from api.x.com: no', $http( 401 ) ) === Notifier::mail_key( 'a', 'HTTP 401 from api.y.com: no', $http( 401 ) ), false );

// ---- Tracker rules
t( 'tracker: code error', Error_Tracker::should_report( 'error', 'process_failed', $other ), true );
t( 'tracker: caught code error in a warning', Error_Tracker::should_report( 'warning', 'transcript_failed', $other ), true );
t( 'tracker: invalid AI output', Error_Tracker::should_report( 'warning', 'output_invalid', [] ), true );
t( 'tracker: fatal error', Error_Tracker::should_report( 'error', 'php_fatal', [] ), true );
foreach ( [ 401, 402, 403, 429, 500 ] as $code ) {
	t( "tracker: not HTTP {$code}", Error_Tracker::should_report( 'error', 'process_failed', $http( $code ) ), false );
}
t( 'tracker: not a network error', Error_Tracker::should_report( 'error', 'process_failed', $gone ), false );
t( 'tracker: not a missing setting', Error_Tracker::should_report( 'error', 'process_failed', $unset ), false );
t( 'tracker: not a video without speech', Error_Tracker::should_report( 'warning', 'transcript_failed', $http( 0 ) ), false );
t( 'tracker: not a plain warning', Error_Tracker::should_report( 'warning', 'run_summary', [] ), false );
t( 'tracker: not info', Error_Tracker::should_report( 'info', 'run_start', [] ), false );
t( 'tracker: not a mail failure', Error_Tracker::should_report( 'error', 'mail_failed', [] ), false );

// ---- DSN
t( 'dsn: sentry.io', Error_Tracker::parse_dsn( 'https://abc123@o1.ingest.sentry.io/42' ), [ 'url' => 'https://o1.ingest.sentry.io/api/42/envelope/', 'key' => 'abc123' ] );
t( 'dsn: own server with port and path', Error_Tracker::parse_dsn( 'http://k:old@host:9000/sub/7' ), [ 'url' => 'http://host:9000/sub/api/7/envelope/', 'key' => 'k' ] );
foreach ( [ '', 'abc', 'https://o1.ingest.sentry.io/42', 'https://k@host', 'https://k@host/', 'ftp://k@host/1', 'https://k@host/1/?x' ] as $bad ) {
	t( "dsn: invalid '{$bad}'", Error_Tracker::parse_dsn( $bad ), null );
}

// ---- Stack traces: no arguments, oldest call first
function errors_test_inner( string $secret ): array {
	return Logger::exception_context( new RuntimeException( 'x' ) );
}
$ctx = errors_test_inner( 'TOPSECRET' );
t( 'trace: no arguments', str_contains( (string) json_encode( $ctx ), 'TOPSECRET' ), false );
$frames = Error_Tracker::frames( $ctx );
$last   = end( $frames );
t( 'trace: newest frame is the throw location', [ $last['filename'], $last['function'] ], [ 'errors.php', 'errors_test_inner' ] );
t( 'trace: caller comes before it', $frames[ count( $frames ) - 2 ]['filename'], 'errors.php' );
t( 'trace: none without a location', Error_Tracker::frames( [] ), [] );

// ---- PHP fatal errors
$fatal = Error_Tracker::parse_fatal(
	[
		'type'    => E_ERROR,
		'message' => "Uncaught TypeError: bad in " . ABSPATH . "a.php:12\nStack trace:\n#0 " . ABSPATH . "b.php(7): Foo->bar('TOPSECRET')\n#1 {main}\n  thrown",
		'file'    => ABSPATH . 'a.php',
		'line'    => 12,
	]
);
t( 'fatal: message', $fatal['message'], 'bad in a.php:12' );
t( 'fatal: context', $fatal['context'], [ 'exception' => 'TypeError', 'code' => 0, 'location' => 'a.php:12', 'trace' => [ 'b.php:7 Foo->bar()' ] ] );
$fatal = Error_Tracker::parse_fatal( [ 'type' => E_ERROR, 'message' => 'Allowed memory size of 1 bytes exhausted', 'file' => ABSPATH . 'a.php', 'line' => 3 ] );
t( 'fatal: without exception', [ $fatal['message'], $fatal['context']['exception'], $fatal['context']['trace'] ], [ 'Allowed memory size of 1 bytes exhausted', 'PHP Fatal error', [] ] );
$err = [ 'type' => E_ERROR, 'message' => 'x', 'file' => SHORTSMITH_DIR . 'includes/class-seo.php', 'line' => 1 ];
t( 'fatal: plugin file', Error_Tracker::is_ours( $err, false ), true );
t( 'fatal: other plugin', Error_Tracker::is_ours( [ 'file' => '/other/x.php' ] + $err, false ), false );
t( 'fatal: other file during a job', Error_Tracker::is_ours( [ 'file' => '/other/x.php' ] + $err, true ), true );
t( 'fatal: a warning is not fatal', Error_Tracker::is_ours( [ 'type' => E_WARNING ] + $err, true ), false );
t( 'fatal: no error', Error_Tracker::is_ours( null, true ), false );

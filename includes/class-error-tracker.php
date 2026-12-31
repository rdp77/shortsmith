<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Sends plugin bugs to Sentry or a compatible service through its HTTP API. No SDK: a bundled one can clash with other plugins.
 * Logger::add() passes every log entry; should_report() picks the ones that point to a bug.
 */
class Error_Tracker {
	const PAUSE = 'shortsmith_tracker_pause';

	/** The same problem is sent once per this time, to save the quota of the service. */
	const WINDOW = HOUR_IN_SECONDS;

	private const FATAL = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ];

	/** Warnings without an exception that still point to a bug. */
	private const ALSO = [ 'output_invalid', 'job_save_failed', 'term_failed' ];

	/** Expected problems of a video, the server, or the settings. A PHP error (TypeError etc.) in them is still sent. */
	private const EXPECTED = [ 'config_missing', 'mail_failed', 'transcript_failed', 'title_card_failed', 'search_console_failed' ];

	public static function boot(): void {
		register_shutdown_function( [ self::class, 'on_shutdown' ] );
	}

	/** Never throws: a broken tracker must not stop a run. */
	public static function capture( string $level, string $event, string $message, string $video_id, array $context ): void {
		try {
			if ( ! Settings::get( 'sentry_enabled' ) || ! self::should_report( $level, $event, $context ) || get_transient( self::PAUSE ) ) {
				return;
			}
			$sent = 'shortsmith_sent_' . md5( implode( '|', [ $event, $context['exception'] ?? '', $context['location'] ?? '', $context['code'] ?? '' ] ) );
			if ( get_transient( $sent ) ) {
				return;
			}
			$error = self::send( self::payload( $level, $event, $message, $video_id, $context ), 3 );
			if ( '' === $error ) {
				set_transient( $sent, 1, self::WINDOW );
				return;
			}
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
		}
		// Not through Logger: that would call this function again.
		error_log( "[Shortsmith] The error tracker did not receive {$event}: {$error}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	/** @return string Error message, empty when the service accepted the event. */
	public static function send_test(): string {
		return self::send( self::payload( 'info', 'test_event', 'Test event from the Shortsmith settings.', '', [] ), 10 );
	}

	/** Pure function. */
	public static function should_report( string $level, string $event, array $context ): bool {
		if ( Failure::is_a( $context, \Error::class ) ) {
			return true;
		}
		if ( in_array( $event, self::EXPECTED, true ) || Failure::is_temporary( $context ) || Failure::is_account( $context ) ) {
			return false;
		}
		return 'error' === $level || ( 'warning' === $level && ( isset( $context['exception'] ) || in_array( $event, self::ALSO, true ) ) );
	}

	/**
	 * https://KEY@HOST/PROJECT => endpoint and key. Pure function.
	 *
	 * @return array{url:string,key:string}|null null when the DSN is not valid.
	 */
	public static function parse_dsn( string $dsn ): ?array {
		if ( ! preg_match( '#^(https?)://([\w-]+)(?::[\w-]*)?@([\w.-]+(?::\d+)?)((?:/[\w.-]+)*)/([\w-]+)$#', $dsn, $m ) ) {
			return null;
		}
		return [ 'url' => "{$m[1]}://{$m[3]}{$m[4]}/api/{$m[5]}/envelope/", 'key' => $m[2] ];
	}

	/** Log context => stack frames, oldest first as the API wants. Pure function. */
	public static function frames( array $context ): array {
		// PHP names the function that was called on a line, the API wants the function that contains the line: shift by one.
		$place  = (string) ( $context['location'] ?? '' );
		$frames = [];
		foreach ( array_merge( (array) ( $context['trace'] ?? [] ), [ '' ] ) as $call ) {
			[ $next, $function ] = array_pad( explode( ' ', (string) $call, 2 ), 2, '' );
			if ( preg_match( '/^(.+):(\d+)$/', $place, $m ) ) {
				$frames[] = array_filter( [ 'filename' => $m[1], 'lineno' => (int) $m[2], 'function' => rtrim( $function, '()' ) ] );
			}
			$place = $next;
		}
		return array_reverse( $frames );
	}

	/** Only these fields leave the site. The rest of the context (AI output, titles) stays in the log. */
	private static function payload( string $level, string $event, string $message, string $video_id, array $context ): array {
		$secrets = array_map( static fn( $key ) => (string) Settings::get( $key, '' ), Settings::secret_keys() );
		$message = mb_substr( Http::mask( $message, $secrets ), 0, 2000 );
		$payload = [
			'event_id'    => bin2hex( random_bytes( 16 ) ),
			'timestamp'   => time(),
			'platform'    => 'php',
			'level'       => 'php_fatal' === $event ? 'fatal' : $level,
			'logger'      => 'shortsmith',
			'release'     => 'shortsmith@' . SHORTSMITH_VERSION,
			'environment' => wp_get_environment_type(),
			'server_name' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'fingerprint' => [ '{{ default }}', $event, (string) ( $context['code'] ?? '' ) ],
			'tags'        => array_filter(
				[
					'event'     => $event,
					'video_id'  => $video_id,
					'wordpress' => get_bloginfo( 'version' ),
					'php'       => PHP_VERSION,
				]
			),
		];
		if ( ! isset( $context['exception'] ) ) {
			return $payload + [ 'logentry' => [ 'formatted' => $message ] ];
		}
		$exception = [
			'type'      => $context['exception'],
			'value'     => $message,
			'mechanism' => [ 'type' => 'generic', 'handled' => 'php_fatal' !== $event ],
		];
		$frames = self::frames( $context );
		if ( $frames ) {
			$exception['stacktrace'] = [ 'frames' => $frames ];
		}
		return $payload + [ 'exception' => [ 'values' => [ $exception ] ] ];
	}

	/** @return string Error message, empty on success. No retry: after a failure, sending pauses. */
	private static function send( array $payload, int $timeout ): string {
		$dsn = self::parse_dsn( (string) Settings::get( 'sentry_dsn', '' ) );
		if ( ! $dsn ) {
			return 'The DSN is empty or not valid. It looks like https://KEY@HOST/PROJECT.';
		}
		$item = (string) wp_json_encode( $payload );
		$body = wp_json_encode( [ 'event_id' => $payload['event_id'], 'sent_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ] ) . "\n"
			. wp_json_encode( [ 'type' => 'event', 'length' => strlen( $item ) ] ) . "\n"
			. $item . "\n";

		Lock::touch();
		$res = wp_remote_post(
			$dsn['url'],
			[
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => [
					'Content-Type'  => 'application/x-sentry-envelope',
					'X-Sentry-Auth' => 'Sentry sentry_version=7, sentry_client=shortsmith/' . SHORTSMITH_VERSION . ", sentry_key={$dsn['key']}",
				],
				'body'        => $body,
			]
		);
		if ( is_wp_error( $res ) ) {
			set_transient( self::PAUSE, 1, 5 * MINUTE_IN_SECONDS );
			return $res->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			return '';
		}
		$header = wp_remote_retrieve_header( $res, 'retry-after' );
		$wait   = 429 === $code ? ( Http::asked_wait( is_string( $header ) ? $header : '', '', time() ) ?: MINUTE_IN_SECONDS ) : 5 * MINUTE_IN_SECONDS;
		set_transient( self::PAUSE, 1, $wait );
		return "HTTP {$code}: " . mb_substr( trim( wp_strip_all_tags( wp_remote_retrieve_body( $res ) ) ), 0, 200 );
	}

	/* ---------- PHP fatal errors ---------- */

	public static function on_shutdown(): void {
		$error = error_get_last();
		if ( ! self::is_ours( $error, Lock::mine() ) ) {
			return;
		}
		@ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 32 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP -- The limit may be what killed the process.
		$fatal = self::parse_fatal( $error );
		Logger::error( 'php_fatal', 'PHP stopped with a fatal error: ' . $fatal['message'], '', $fatal['context'] );
	}

	/** Whether PHP died in a plugin file, or in any file while this process ran a plugin job. Pure function. */
	public static function is_ours( ?array $error, bool $in_job ): bool {
		return $error && in_array( $error['type'], self::FATAL, true ) && ( $in_job || str_starts_with( $error['file'], SHORTSMITH_DIR ) );
	}

	/**
	 * error_get_last() => message and log context. The text of an uncaught exception holds call arguments, which are dropped. Pure function.
	 *
	 * @return array{message:string,context:array}
	 */
	public static function parse_fatal( array $error ): array {
		[ $message, $calls ] = array_pad( explode( "\nStack trace:\n", str_replace( ABSPATH, '', $error['message'] ), 2 ), 2, '' );
		preg_match_all( '/^#\d+ (.+?)\((\d+)\): (.+?)\(/m', $calls, $m, PREG_SET_ORDER );
		$class = 'PHP Fatal error';
		if ( preg_match( '/^Uncaught ([\w\\\\]+)(?:: | )(.*)$/s', $message, $u ) ) {
			[ , $class, $message ] = $u;
		}
		return [
			'message' => $message,
			'context' => [
				'exception' => $class,
				'code'      => 0,
				'location'  => str_replace( ABSPATH, '', $error['file'] ) . ':' . $error['line'],
				'trace'     => array_map( static fn( $c ) => "{$c[1]}:{$c[2]} {$c[3]}()", array_slice( $m, 0, Logger::TRACE_LINES ) ),
			],
		];
	}
}

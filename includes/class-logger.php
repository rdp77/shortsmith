<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Logger {
	/** Calls kept from a stack trace. */
	const TRACE_LINES = 12;

	/** Single entry point: Notifier and Error_Tracker decide here which entries are also emailed or tracked. */
	public static function add( string $level, string $event, string $message, string $video_id = '', array $context = [] ): void {
		global $wpdb;
		$saved = $wpdb->insert(
			Db::table( 'logs' ),
			[
				'level'      => substr( $level, 0, 10 ),
				'event'      => substr( $event, 0, 50 ),
				'video_id'   => substr( $video_id, 0, 20 ),
				'message'    => $message,
				'context'    => $context ? wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : null,
				'created_at' => Db::now(),
			]
		);
		// Log table is not writable (not migrated yet, DB error): do not lose the trail entirely.
		if ( false === $saved ) {
			error_log( "[Shortsmith] {$level} {$event} {$video_id}: {$message} | could not write to the log table: {$wpdb->last_error}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		Notifier::maybe_mail( $event, $message, $video_id, $context );
		Error_Tracker::capture( $level, $event, $message, $video_id, $context );
	}

	/** Exception details for log context: class, code (HTTP status), location, and a stack trace excerpt without call arguments (they can hold secrets). */
	public static function exception_context( \Throwable $e, array $extra = [] ): array {
		$root  = defined( 'ABSPATH' ) ? ABSPATH : '';
		$trace = array_map(
			static fn( $c ) => str_replace( $root, '', $c['file'] ?? '[internal]' ) . ':' . ( $c['line'] ?? 0 ) . ' ' . ( $c['class'] ?? '' ) . ( $c['type'] ?? '' ) . $c['function'] . '()',
			array_slice( $e->getTrace(), 0, self::TRACE_LINES )
		);
		return $extra + [
			'exception' => get_class( $e ),
			'code'      => $e->getCode(),
			'location'  => str_replace( $root, '', $e->getFile() ) . ':' . $e->getLine(),
			'trace'     => $trace,
		] + ( 400 === $e->getCode() && preg_match( '/api.?key/i', $e->getMessage() ) ? [ 'key_rejected' => true ] : [] );
	}

	public static function info( string $event, string $message, string $video_id = '', array $context = [] ): void {
		self::add( 'info', $event, $message, $video_id, $context );
	}

	public static function warning( string $event, string $message, string $video_id = '', array $context = [] ): void {
		self::add( 'warning', $event, $message, $video_id, $context );
	}

	public static function error( string $event, string $message, string $video_id = '', array $context = [] ): void {
		self::add( 'error', $event, $message, $video_id, $context );
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Logger {
	public static function add( string $level, string $event, string $message, string $video_id = '', array $context = [] ): void {
		global $wpdb;
		$wpdb->insert(
			Db::table( 'logs' ),
			[
				'level'      => substr( $level, 0, 10 ),
				'event'      => substr( $event, 0, 50 ),
				'video_id'   => substr( $video_id, 0, 20 ),
				'message'    => $message,
				'context'    => $context ? wp_json_encode( $context ) : null,
				'created_at' => Db::now(),
			]
		);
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

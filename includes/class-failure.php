<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Tells whose problem a logged exception is, from the context made by Logger::exception_context(). Pure functions. */
class Failure {
	/** Rate limit, server error, or network error: goes away without anyone doing something. */
	public static function is_temporary( array $context ): bool {
		$code = (int) ( $context['code'] ?? 0 );
		return self::is_a( $context, Temporary_Error::class ) || 429 === $code || $code >= 500;
	}

	/** The same for an exception that was not logged yet. */
	public static function temporary( \Throwable $e ): bool {
		return self::is_temporary( [ 'exception' => get_class( $e ), 'code' => $e->getCode() ] );
	}

	/** Missing setting, rejected key, or used-up credit: only the site owner can fix it. */
	public static function is_account( array $context ): bool {
		$code = (int) ( $context['code'] ?? 0 );
		return self::is_a( $context, Config_Error::class )
			|| in_array( $code, [ 401, 402, 403 ], true )
			|| ( 400 === $code && ! empty( $context['key_rejected'] ) ); // Google answers 400 for an invalid key.
	}

	public static function is_a( array $context, string $class ): bool {
		return is_a( (string) ( $context['exception'] ?? '' ), $class, true );
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** wp_remote_request wrapper with retry (exponential backoff) for 429/5xx/network errors. */
class Http {
	/** A longer wait asked by the server is not worth blocking the run for: fail now, the video is tried again later. */
	const MAX_WAIT = 60;

	/** The same when a browser waits for the answer: proxies cut a request off after about 60 seconds. */
	const MAX_WAIT_AJAX = 10;

	/**
	 * @param string[] $mask Secret values to mask out of error messages.
	 * @throws \RuntimeException Exception code = HTTP status (0 for network errors).
	 */
	public static function json( string $method, string $url, array $headers = [], $body = null, int $timeout = 120, int $attempts = 3, array $mask = [] ): array {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST ); // Named in error messages so it is clear which service failed.
		$last = new \RuntimeException( "HTTP request to {$host} failed." );

		for ( $i = 1; $i <= $attempts; $i++ ) {
			$args = [
				'method'  => $method,
				'timeout' => $timeout,
				'headers' => $headers,
			];
			if ( null !== $body ) {
				$args['body'] = is_string( $body ) ? $body : wp_json_encode( $body );
			}

			Lock::touch();
			$res  = wp_remote_request( $url, $args );
			$wait = 2 ** $i;

			if ( is_wp_error( $res ) ) {
				$last = new Temporary_Error( self::mask( "Network error for {$host}: " . $res->get_error_message(), $mask ), 0 );
			} else {
				$code = (int) wp_remote_retrieve_response_code( $res );
				$raw  = (string) wp_remote_retrieve_body( $res );

				if ( $code >= 200 && $code < 300 ) {
					$data = json_decode( $raw, true );
					if ( ! is_array( $data ) ) {
						throw new \RuntimeException( self::mask( "Response from {$host} (HTTP {$code}) is not valid JSON: " . mb_substr( trim( wp_strip_all_tags( $raw ) ), 0, 200 ), $mask ) );
					}
					return $data;
				}

				$last = new \RuntimeException( self::mask( "HTTP {$code} from {$host}: " . self::extract_error( $raw ), $mask ), $code );
				if ( 429 !== $code && $code < 500 ) {
					throw $last; // Other 4xx errors are permanent, do not retry.
				}
				$header = wp_remote_retrieve_header( $res, 'retry-after' );
				$wait   = max( $wait, self::asked_wait( is_string( $header ) ? $header : '', $raw, time() ) );
				if ( $wait > ( wp_doing_ajax() ? self::MAX_WAIT_AJAX : self::MAX_WAIT ) ) {
					throw $last;
				}
			}

			if ( $i < $attempts ) {
				Logger::warning( 'http_retry', "Attempt {$i}/{$attempts} failed, retrying in {$wait} seconds: " . $last->getMessage(), '', [ 'method' => $method, 'host' => $host, 'code' => $last->getCode() ] );
				sleep( $wait );
			}
		}

		throw $last;
	}

	/** Seconds the server asks to wait: the Retry-After header (seconds or a date), or retryDelay in a Google error. 0 = not given. Pure function. */
	public static function asked_wait( string $header, string $body, int $now ): int {
		if ( is_numeric( $header ) ) {
			return max( 0, (int) ceil( (float) $header ) );
		}
		$date = '' !== $header ? strtotime( $header ) : false;
		if ( false !== $date ) {
			return max( 0, $date - $now );
		}
		return preg_match( '/"retryDelay"\s*:\s*"([\d.]+)s"/', $body, $m ) ? (int) ceil( (float) $m[1] ) : 0;
	}

	private static function extract_error( string $raw ): string {
		$data = json_decode( $raw, true );
		if ( is_array( $data ) ) {
			$msg = $data['error']['message'] ?? ( is_string( $data['message'] ?? null ) ? $data['message'] : ( is_string( $data['error'] ?? null ) ? $data['error'] : null ) );
			if ( is_string( $msg ) && '' !== $msg ) {
				return mb_substr( $msg, 0, 300 );
			}
		}
		return mb_substr( trim( wp_strip_all_tags( $raw ) ), 0, 300 );
	}

	/** Hides secret values in a text. */
	public static function mask( string $text, array $secrets ): string {
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret ) {
				$text = str_replace( $secret, '***', $text );
			}
		}
		return $text;
	}
}

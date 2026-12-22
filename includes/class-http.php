<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** wp_remote_request wrapper with retry (exponential backoff) for 429/5xx/network errors. */
class Http {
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
			$res = wp_remote_request( $url, $args );

			if ( is_wp_error( $res ) ) {
				$last = new \RuntimeException( self::mask( "Network error for {$host}: " . $res->get_error_message(), $mask ), 0 );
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

				$last = new \RuntimeException( self::mask( "HTTP {$code} dari {$host}: " . self::extract_error( $raw ), $mask ), $code );
				if ( 429 !== $code && $code < 500 ) {
					throw $last; // Other 4xx errors are permanent, do not retry.
				}
			}

			if ( $i < $attempts ) {
				Logger::warning( 'http_retry', "Attempt {$i}/{$attempts} failed, retrying in " . ( 2 ** $i ) . ' seconds: ' . $last->getMessage(), '', [ 'method' => $method, 'host' => $host, 'code' => $last->getCode() ] );
				sleep( 2 ** $i );
			}
		}

		throw $last;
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

	private static function mask( string $text, array $secrets ): string {
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret ) {
				$text = str_replace( $secret, '***', $text );
			}
		}
		return $text;
	}
}

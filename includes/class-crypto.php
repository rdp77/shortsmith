<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts API keys and the SMTP password (sodium secretbox) with a random key owned by the plugin.
 * The key does not come from the WordPress salts, because security plugins and hosts change those.
 */
class Crypto {
	/** Returns the given base64 key when it is usable, otherwise a new random one. */
	public static function ensure_key( string $key ): string {
		return null !== self::raw_key( $key ) ? $key : base64_encode( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) );
	}

	/** @param string $key From ensure_key(). */
	public static function encrypt( string $plain, string $key ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'v2:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::raw_key( $key ) ) );
	}

	/** Returns '' when the value cannot be read. */
	public static function decrypt( string $stored, string $key ): string {
		$secret = match ( substr( $stored, 0, 3 ) ) {
			'v2:'   => self::raw_key( $key ),
			'v1:'   => hash( 'sha256', wp_salt( 'auth' ) . '|shortsmith', true ), // Version 0.20.0 and older.
			default => null,
		};
		$raw = base64_decode( substr( $stored, 3 ), true );
		if ( null === $secret || false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, $secret );
		return false === $plain ? '' : $plain;
	}

	private static function raw_key( string $key ): ?string {
		$raw = base64_decode( $key, true );
		return false !== $raw && SODIUM_CRYPTO_SECRETBOX_KEYBYTES === strlen( $raw ) ? $raw : null;
	}
}

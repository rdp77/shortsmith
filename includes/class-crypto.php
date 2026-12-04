<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Enkripsi API key dan password SMTP (sodium secretbox, kunci diturunkan dari salt WP).
 * Catatan: jika salt di wp-config.php berubah, nilai terenkripsi tidak bisa dibaca lagi dan harus diisi ulang.
 */
class Crypto {
	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|shortsmith', true );
	}

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return 'v1:' . base64_encode( $nonce . $cipher );
	}

	public static function decrypt( string $stored ): string {
		if ( 0 !== strpos( $stored, 'v1:' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 3 ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}
}

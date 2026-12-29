<?php
/** Stored API keys and the SMTP password: they survive a change of the WordPress salts. Loaded by tests/run.php. */

use Shortsmith\Settings;

$salt = 'old salt';
function wp_salt( $scheme = 'auth' ) {
	return $GLOBALS['salt'];
}
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ] = $value;
	return true;
}

/** Starts a "new request" with these stored settings and this salt. */
$request = static function ( array $stored, string $new_salt ): void {
	$GLOBALS['options'][ Settings::OPTION ] = $stored;
	$GLOBALS['salt']                        = $new_salt;
	( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, null );
};
/** A value as stored by version 0.20.0 and older. */
$legacy = static function ( string $plain, string $with_salt ): string {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, hash( 'sha256', $with_salt . '|shortsmith', true ) ) );
};
$migrate = ( require SHORTSMITH_DIR . 'migrations/2026_12_29_000013_make_secrets_independent_of_salts.php' )['up'];

// ---- New values
$request( [], 'old salt' );
$secrets = array_fill_keys( Settings::secret_keys(), 'my-secret' );
Settings::save( $secrets );
$saved = $options[ Settings::OPTION ];
t( 'secrets: not stored as plain text', str_contains( serialize( $saved ), 'my-secret' ), false );
$request( $saved, 'new salt' );
foreach ( Settings::secret_keys() as $key ) {
	t( "secrets: {$key} survives a salt change", Settings::get( $key ), 'my-secret' );
}
Settings::save( [ 'youtube_api_key' => 'changed' ] + Settings::all() );
$request( $options[ Settings::OPTION ], 'third salt' );
t( 'secrets: changed value', Settings::get( 'youtube_api_key' ), 'changed' );
t( 'secrets: other value kept', Settings::get( 'smtp_pass' ), 'my-secret' );

// ---- Values from older versions
$request( [ 'youtube_api_key' => $legacy( 'yt', 'old salt' ), 'smtp_pass' => $legacy( 'mail', 'lost salt' ), 'min_words' => 700 ], 'old salt' );
$migrate();
$migrated = $options[ Settings::OPTION ];
t( 'secrets: migration does not store defaults', isset( $migrated['ai_provider'] ), false );
$request( $migrated, 'new salt' );
t( 'secrets: migrated value survives a salt change', Settings::get( 'youtube_api_key' ), 'yt' );
t( 'secrets: other settings kept', Settings::get( 'min_words' ), 700 );
t( 'secrets: unreadable value is reported', Settings::is_unreadable( 'smtp_pass' ), true );
t( 'secrets: readable value is not reported', Settings::is_unreadable( 'youtube_api_key' ), false );
t( 'secrets: empty value is not reported', Settings::is_unreadable( 'openai_api_key' ), false );
Settings::save( Settings::all() );
$request( $options[ Settings::OPTION ], 'lost salt' );
t( 'secrets: saving does not erase an unreadable value', Settings::get( 'smtp_pass' ), 'mail' );

// ---- Edge cases
$request( [ 'crypto_key' => 'broken' ] + $saved, 'old salt' );
t( 'secrets: broken key reads as empty', Settings::get( 'youtube_api_key' ), '' );
Settings::save( [ 'youtube_api_key' => 'again' ] );
$request( $options[ Settings::OPTION ], 'old salt' );
t( 'secrets: broken key is replaced on save', Settings::get( 'youtube_api_key' ), 'again' );
$request( [], 'old salt' );
$migrate();
t( 'secrets: migration leaves a new install alone', $options[ Settings::OPTION ], [] );

unset( $options[ Settings::OPTION ] );
( new ReflectionProperty( Settings::class, 'cache' ) )->setValue( null, null );

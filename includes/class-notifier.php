<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Notifikasi email. Setiap error langsung dikirim. Error identik dalam 1 jam digabung
 * (email pertama langsung terkirim, sisanya dihitung dan dilaporkan di email berikutnya).
 */
class Notifier {
	const OPTION_STATE = 'shortsmith_err_state';
	const WINDOW       = HOUR_IN_SECONDS;

	public static function boot(): void {
		add_action( 'phpmailer_init', [ self::class, 'configure_smtp' ] );
		add_action( 'wp_mail_failed', [ self::class, 'on_mail_failed' ] );
		add_filter(
			'wp_mail_from',
			static fn( $from ) => ( Settings::get( 'smtp_enabled' ) && Settings::get( 'smtp_from' ) ) ? (string) Settings::get( 'smtp_from' ) : $from
		);
		add_filter(
			'wp_mail_from_name',
			static fn( $name ) => ( Settings::get( 'smtp_enabled' ) && Settings::get( 'smtp_from' ) ) ? (string) Settings::get( 'smtp_from_name' ) : $name
		);
	}

	public static function configure_smtp( $phpmailer ): void {
		$s = Settings::all();
		if ( empty( $s['smtp_enabled'] ) || '' === $s['smtp_host'] ) {
			return;
		}
		$phpmailer->isSMTP();
		$phpmailer->Host     = (string) $s['smtp_host'];
		$phpmailer->Port     = (int) $s['smtp_port'];
		$phpmailer->SMTPAuth = '' !== $s['smtp_user'];
		if ( $phpmailer->SMTPAuth ) {
			$phpmailer->Username = (string) $s['smtp_user'];
			$phpmailer->Password = (string) $s['smtp_pass'];
		}
		if ( 'none' === $s['smtp_secure'] ) {
			$phpmailer->SMTPSecure  = '';
			$phpmailer->SMTPAutoTLS = false;
		} else {
			$phpmailer->SMTPSecure = (string) $s['smtp_secure'];
		}
	}

	public static function on_mail_failed( $error ): void {
		Logger::error( 'mail_failed', 'Email gagal terkirim: ' . $error->get_error_message() );
		set_transient( 'shortsmith_mail_failed', $error->get_error_message(), DAY_IN_SECONDS );
	}

	/** Error: dicatat ke log dan langsung dikirim lewat email. */
	public static function error( string $event, string $message, array $context = [], string $video_id = '' ): void {
		Logger::error( $event, $message, $video_id, $context );
		self::dispatch( 'ERROR', $event, $message, $context, $video_id );
	}

	/** Pemberitahuan non-error (video berubah, gate gagal, butuh transkrip, ringkasan run). */
	public static function notice( string $event, string $message, array $context = [], string $video_id = '' ): void {
		Logger::warning( $event, $message, $video_id, $context );
		self::dispatch( 'INFO', $event, $message, $context, $video_id );
	}

	public static function send_test(): bool {
		return self::send( '[Shortsmith] Email tes', "Jika email ini sampai, pengaturan notifikasi sudah benar.\n\nSitus: " . home_url() );
	}

	/** Kunci penggabungan: ID video dan angka dibuang supaya satu penyebab yang sama dihitung sekali. */
	public static function group_key( string $event, string $message ): string {
		$norm = preg_replace( '/[A-Za-z0-9_-]{11}|\d+/', '#', $message ) ?? $message;
		return md5( $event . '|' . $norm );
	}

	private static function dispatch( string $level, string $event, string $message, array $context, string $video_id ): void {
		$key   = self::group_key( $event, $message );
		$state = (array) get_option( self::OPTION_STATE, [] );
		$now   = time();

		// Buang entri kedaluwarsa.
		foreach ( $state as $k => $row ) {
			if ( ( $row['until'] ?? 0 ) < $now && 0 === (int) ( $row['suppressed'] ?? 0 ) ) {
				unset( $state[ $k ] );
			}
		}

		if ( isset( $state[ $key ] ) && $state[ $key ]['until'] > $now ) {
			++$state[ $key ]['suppressed'];
			update_option( self::OPTION_STATE, $state, false );
			return;
		}

		$suppressed = (int) ( $state[ $key ]['suppressed'] ?? 0 );
		$state[ $key ] = [ 'until' => $now + self::WINDOW, 'suppressed' => 0 ];
		update_option( self::OPTION_STATE, $state, false );

		$body  = "{$message}\n\n";
		$body .= "Event : {$event}\n";
		if ( '' !== $video_id ) {
			$body .= 'Video : ' . Youtube::shorts_url( $video_id ) . "\n";
		}
		if ( $suppressed > 0 ) {
			$body .= "Catatan: {$suppressed} kejadian identik sebelumnya digabung ke email ini.\n";
		}
		if ( $context ) {
			$body .= "\nKonteks:\n" . wp_json_encode( $context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
		}
		$body .= "\nLog lengkap: " . admin_url( 'admin.php?page=shortsmith-logs' ) . "\nSitus: " . home_url() . "\n";

		self::send( "[Shortsmith][{$level}] {$event}", $body );
	}

	private static function send( string $subject, string $body ): bool {
		return (bool) wp_mail( Settings::recipient(), $subject, $body );
	}
}

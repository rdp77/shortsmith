<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Embed facade: thumbnail first, the youtube-nocookie iframe loads on click (protects Core Web Vitals). */
class Embed {
	public static function boot(): void {
		add_shortcode( 'shortsmith_video', [ self::class, 'shortcode' ] );
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				wp_register_style( 'shortsmith-facade', SHORTSMITH_URL . 'assets/facade.css', [], SHORTSMITH_VERSION );
				wp_register_script( 'shortsmith-facade', SHORTSMITH_URL . 'assets/facade.js', [], SHORTSMITH_VERSION, true );
			}
		);
	}

	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( [ 'id' => '' ], (array) $atts, 'shortsmith_video' );
		$id   = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $atts['id'] );
		if ( '' === $id ) {
			return '';
		}
		wp_enqueue_style( 'shortsmith-facade' );
		wp_enqueue_script( 'shortsmith-facade' );

		return '<div class="shortsmith-video" data-id="' . esc_attr( $id ) . '">'
			. '<button type="button" class="shortsmith-video__play" aria-label="Putar video">'
			. '<img src="' . esc_url( "https://i.ytimg.com/vi/{$id}/hqdefault.jpg" ) . '" alt="" loading="lazy" width="480" height="360">'
			. '<span class="shortsmith-video__icon" aria-hidden="true"></span>'
			. '</button></div>';
	}
}

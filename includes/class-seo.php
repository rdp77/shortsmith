<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Outputs FAQPage schema and hreflang. Integrates with Yoast and Rank Math when active. */
class Seo {
	public static function boot(): void {
		add_action( 'wp_head', [ self::class, 'print_head' ], 20 );
		add_filter( 'wpseo_schema_graph', [ self::class, 'yoast_graph' ], 20 );
		add_filter( 'rank_math/json_ld', [ self::class, 'rank_math' ], 20 );
	}

	private static function faq(): array {
		if ( ! is_singular( 'post' ) ) {
			return [];
		}
		$raw  = (string) get_post_meta( get_the_ID(), '_shortsmith_faq', true );
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : [];
	}

	private static function seo_plugin_active(): bool {
		return defined( 'WPSEO_VERSION' ) || class_exists( '\RankMath' );
	}

	public static function print_head(): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		// FAQ schema: only when Yoast/Rank Math is inactive (both get it injected via filter, not a duplicate block).
		if ( ! self::seo_plugin_active() ) {
			$json = Faq_Schema::json_ld( self::faq() );
			if ( '' !== $json ) {
				echo '<script type="application/ld+json">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}

		// hreflang: Polylang outputs it itself.
		if ( function_exists( 'pll_the_languages' ) ) {
			return;
		}
		$id   = get_the_ID();
		$alts = json_decode( (string) get_post_meta( $id, '_shortsmith_alts', true ), true );

		// Backward compatibility with old data (v0.4 and below): two languages via _shortsmith_alt_post.
		if ( ! is_array( $alts ) ) {
			$alt  = (int) get_post_meta( $id, '_shortsmith_alt_post', true );
			$alts = [];
			if ( $alt > 0 ) {
				$alts[ (string) get_post_meta( $id, '_shortsmith_lang', true ) ] = $id;
				$alts[ (string) get_post_meta( $alt, '_shortsmith_lang', true ) ] = $alt;
			}
		}

		foreach ( $alts as $code => $pid ) {
			if ( '' !== (string) $code && 'publish' === get_post_status( (int) $pid ) ) {
				printf( "<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\" />\n", esc_attr( (string) $code ), esc_url( get_permalink( (int) $pid ) ) );
			}
		}
	}

	public static function yoast_graph( $graph ) {
		$node = Faq_Schema::build( self::faq() );
		if ( $node && is_array( $graph ) ) {
			$node['@id'] = get_permalink() . '#shortsmith-faq';
			$graph[]     = $node;
		}
		return $graph;
	}

	public static function rank_math( $data ) {
		$node = Faq_Schema::build( self::faq() );
		if ( $node && is_array( $data ) ) {
			$data['shortsmithFaq'] = $node;
		}
		return $data;
	}
}

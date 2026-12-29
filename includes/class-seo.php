<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Outputs FAQPage + VideoObject schema and hreflang. Integrates with Yoast and Rank Math when active. */
class Seo {
	public static function boot(): void {
		add_action( 'wp_head', [ self::class, 'print_head' ], 20 );
		add_filter( 'wpseo_schema_graph', [ self::class, 'yoast_graph' ], 20 );
		add_filter( 'rank_math/json_ld', [ self::class, 'rank_math' ], 20 );
	}

	/** @return array<string,array> schema nodes for the current Shortsmith post, keyed faq / video. */
	private static function nodes(): array {
		if ( ! is_singular( 'post' ) ) {
			return [];
		}
		$id  = (int) get_the_ID();
		$vid = (string) get_post_meta( $id, '_shortsmith_video_id', true );
		if ( '' === $vid ) {
			return [];
		}

		$faq = json_decode( (string) get_post_meta( $id, '_shortsmith_faq', true ), true );

		// Upload date and duration come from the plugin table (rows are never deleted, so old posts work too).
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT title, published_at, duration_seconds FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		return array_filter(
			[
				'faq'   => Schema::faq( is_array( $faq ) ? $faq : [] ),
				'video' => Schema::video(
					[
						'video_id'     => $vid,
						'name'         => (string) ( $row['title'] ?? '' ) ?: get_the_title( $id ),
						'description'  => (string) get_post_field( 'post_excerpt', $id ),
						'published_at' => (string) ( $row['published_at'] ?? '' ) ?: (string) get_post_field( 'post_date_gmt', $id ),
						'duration'     => (int) ( $row['duration_seconds'] ?? 0 ),
					]
				),
			]
		);
	}

	private static function seo_plugin_active(): bool {
		return defined( 'WPSEO_VERSION' ) || class_exists( '\RankMath' );
	}

	public static function print_head(): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		// Schema: only when Yoast/Rank Math is inactive (both get it injected via filter, not a duplicate block).
		if ( ! self::seo_plugin_active() ) {
			foreach ( self::nodes() as $node ) {
				echo '<script type="application/ld+json">' . Schema::json_ld( $node ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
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

		$urls = [];
		foreach ( $alts as $code => $pid ) {
			if ( '' !== (string) $code && 'publish' === get_post_status( (int) $pid ) ) {
				$urls[ $code ] = (string) get_permalink( (int) $pid );
				printf( "<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\" />\n", esc_attr( (string) $code ), esc_url( $urls[ $code ] ) );
			}
		}
		$default = self::x_default( $urls );
		if ( '' !== $default ) {
			printf( "<link rel=\"alternate\" hreflang=\"x-default\" href=\"%s\" />\n", esc_url( $default ) );
		}
	}

	/**
	 * The first language is the one written from the transcript. Pure function.
	 *
	 * @param array<string,string> $urls Published languages only.
	 */
	public static function x_default( array $urls ): string {
		return count( $urls ) > 1 ? (string) reset( $urls ) : '';
	}

	public static function yoast_graph( $graph ) {
		if ( is_array( $graph ) ) {
			foreach ( self::nodes() as $key => $node ) {
				$node['@id'] = get_permalink() . '#shortsmith-' . $key;
				$graph[]     = $node;
			}
		}
		return $graph;
	}

	public static function rank_math( $data ) {
		if ( is_array( $data ) ) {
			foreach ( self::nodes() as $key => $node ) {
				$data[ 'shortsmith' . ucfirst( $key ) ] = $node;
			}
		}
		return $data;
	}
}

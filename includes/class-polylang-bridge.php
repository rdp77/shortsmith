<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Defensive Polylang integration: language slugs are matched against languages that actually exist in Polylang,
 * each post's language is verified after being set, and categories/tags/thumbnails are created per language.
 * Posts without a Polylang language do not show on the front end, so failures here must be visible.
 */
class Polylang_Bridge {
	public static function active(): bool {
		return function_exists( 'pll_set_post_language' ) && function_exists( 'pll_save_post_translations' );
	}

	/** @return array<int,array{slug:string,locale:string,name:string}> */
	public static function languages(): array {
		if ( ! self::active() || ! function_exists( 'pll_languages_list' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) pll_languages_list( [ 'fields' => '' ] ) as $l ) {
			if ( is_object( $l ) ) {
				$out[] = [ 'slug' => (string) $l->slug, 'locale' => (string) ( $l->locale ?? '' ), 'name' => (string) ( $l->name ?? $l->slug ) ];
			} elseif ( is_string( $l ) ) {
				$out[] = [ 'slug' => $l, 'locale' => '', 'name' => $l ];
			}
		}
		return $out;
	}

	/**
	 * Match the requested language code to a Polylang language. Pure function.
	 * Order: exact slug, locale prefixed by the ISO code (id_ID, en_US), slug prefixed by the ISO code (en-gb).
	 */
	public static function resolve_in( array $languages, string $wanted, string $iso ): ?string {
		$wanted = strtolower( trim( $wanted ) );
		$iso    = strtolower( trim( $iso ) );

		foreach ( $languages as $l ) {
			if ( strtolower( $l['slug'] ) === $wanted && '' !== $wanted ) {
				return $l['slug'];
			}
		}
		foreach ( $languages as $l ) {
			$loc = strtolower( $l['locale'] );
			if ( '' !== $iso && ( $loc === $iso || 0 === strpos( $loc, $iso . '_' ) || 0 === strpos( $loc, $iso . '-' ) ) ) {
				return $l['slug'];
			}
		}
		foreach ( $languages as $l ) {
			if ( '' !== $iso && 0 === strpos( strtolower( $l['slug'] ), $iso . '-' ) ) {
				return $l['slug'];
			}
		}
		return null;
	}

	/**
	 * @param array<string,array{0:string,1:string}> $wanted key => [code in settings, ISO code]
	 * @return array<string,string> key => Polylang slug
	 * @throws \RuntimeException If any language is not found in Polylang.
	 */
	public static function map( array $wanted ): array {
		$langs = self::languages();
		$out   = [];
		foreach ( $wanted as $key => [ $code, $iso ] ) {
			$slug = self::resolve_in( $langs, $code, $iso );
			if ( null === $slug ) {
				$have = $langs ? implode( ', ', array_map( fn( $l ) => $l['slug'] . ' (' . ( $l['locale'] ?: '?' ) . ')', $langs ) ) : 'none';
				throw new \RuntimeException( "Language '{$code}' was not found in Polylang. Available languages: {$have}. Add it under Languages > Languages, or change the language code in the Shortsmith settings to match." );
			}
			$out[ $key ] = $slug;
		}
		return $out;
	}

	/** Set the post language, then verify it. Returns a problem message, or '' on success. */
	public static function assign( int $post_id, string $slug ): string {
		pll_set_post_language( $post_id, $slug );
		$got = function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post_id, 'slug' ) : $slug;
		return $got === $slug ? '' : "The language of post #{$post_id} could not be set (expected {$slug}, got " . ( '' !== $got ? $got : 'none' ) . ').';
	}

	/** Link translations, then verify. Returns a problem message, or ''. */
	public static function link( array $ids_by_slug ): string {
		if ( count( $ids_by_slug ) < 2 ) {
			return '';
		}
		pll_save_post_translations( $ids_by_slug );
		if ( function_exists( 'pll_get_post_translations' ) ) {
			$first = (int) reset( $ids_by_slug );
			$got   = (array) pll_get_post_translations( $first );
			foreach ( $ids_by_slug as $slug => $id ) {
				if ( (int) ( $got[ $slug ] ?? 0 ) !== (int) $id ) {
					return "Polylang translations are not linked correctly (language {$slug} => post #{$id}).";
				}
			}
		}
		return '';
	}

	/** Category for a given language (0 = no translation exists, do not assign). */
	public static function category( int $cat_id, string $slug ): int {
		if ( $cat_id <= 0 ) {
			return 0;
		}
		return function_exists( 'pll_get_term' ) ? (int) pll_get_term( $cat_id, $slug ) : $cat_id;
	}

	/** @return int[] tag IDs for a given language (created if missing, slug gets a language suffix). */
	public static function tag_ids( array $names, string $slug ): array {
		$ids = [];
		foreach ( $names as $name ) {
			$name = sanitize_text_field( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$term_slug = sanitize_title( $name ) . '-' . $slug;
			$existing  = get_term_by( 'slug', $term_slug, 'post_tag' );
			if ( $existing ) {
				$ids[] = (int) $existing->term_id;
				continue;
			}
			$r = wp_insert_term( $name, 'post_tag', [ 'slug' => $term_slug ] );
			if ( is_wp_error( $r ) ) {
				continue;
			}
			if ( function_exists( 'pll_set_term_language' ) ) {
				pll_set_term_language( (int) $r['term_id'], $slug );
			}
			$ids[] = (int) $r['term_id'];
		}
		return $ids;
	}

	public static function media_translated(): bool {
		return function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( 'attachment' );
	}

	/**
	 * Repair languages and translation links for one video's posts.
	 *
	 * @param array<string,int> $posts language => post ID.
	 * @return string[] report lines.
	 * @throws \RuntimeException If a language does not exist in Polylang.
	 */
	public static function repair( array $posts ): array {
		$s    = Settings::all();
		$keys = array_keys( $posts );
		$map  = self::map( array_combine( $keys, array_map( static fn( $k ) => [ Languages::configured_code( $k ), $k ], $keys ) ) );
		$out  = [];
		$link = [];

		foreach ( $posts as $key => $pid ) {
			$err   = self::assign( (int) $pid, $map[ $key ] );
			$out[] = "Post #{$pid} => language {$map[$key]}" . ( $err ? " FAILED: {$err}" : ' OK' );

			$cat = self::category( (int) $s['category_id'], $map[ $key ] );
			if ( $cat > 0 ) {
				wp_set_post_categories( (int) $pid, [ $cat ] );
			}
			update_post_meta( (int) $pid, '_shortsmith_lang', $map[ $key ] );
			$link[ $map[ $key ] ] = (int) $pid;
		}

		foreach ( $posts as $pid ) {
			update_post_meta( (int) $pid, '_shortsmith_alts', wp_json_encode( $link ) );
		}
		$err   = self::link( $link );
		$out[] = 'Translation links: ' . ( $err ?: 'OK' );
		return $out;
	}
}

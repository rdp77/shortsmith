<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Integrasi Polylang yang defensif: slug bahasa dicocokkan dengan bahasa yang benar-benar ada di Polylang,
 * bahasa tiap post diverifikasi setelah diatur, dan kategori/tag/thumbnail dibuat per bahasa.
 * Post tanpa bahasa di Polylang tidak tampil di front-end, jadi kegagalan di sini harus terlihat.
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
	 * Cocokkan kode bahasa yang diminta dengan bahasa Polylang. Fungsi murni.
	 * Urutan: slug sama persis, locale berawalan kode ISO (id_ID, en_US), slug berawalan ISO (en-gb).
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
	 * @param array<string,array{0:string,1:string}> $wanted key => [kode di pengaturan, kode ISO]
	 * @return array<string,string> key => slug Polylang
	 * @throws \RuntimeException Jika ada bahasa yang tidak ditemukan di Polylang.
	 */
	public static function map( array $wanted ): array {
		$langs = self::languages();
		$out   = [];
		foreach ( $wanted as $key => [ $code, $iso ] ) {
			$slug = self::resolve_in( $langs, $code, $iso );
			if ( null === $slug ) {
				$have = $langs ? implode( ', ', array_map( fn( $l ) => $l['slug'] . ' (' . ( $l['locale'] ?: '?' ) . ')', $langs ) ) : 'tidak ada';
				throw new \RuntimeException( "Bahasa '{$code}' tidak ditemukan di Polylang. Bahasa yang ada: {$have}. Tambahkan bahasanya di Languages > Languages, atau samakan kode bahasa di pengaturan Shortsmith." );
			}
			$out[ $key ] = $slug;
		}
		return $out;
	}

	/** Atur bahasa post lalu verifikasi. Mengembalikan pesan masalah atau '' jika berhasil. */
	public static function assign( int $post_id, string $slug ): string {
		pll_set_post_language( $post_id, $slug );
		$got = function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post_id, 'slug' ) : $slug;
		return $got === $slug ? '' : "Bahasa post #{$post_id} gagal diatur (diharapkan {$slug}, hasil " . ( '' !== $got ? $got : 'kosong' ) . ').';
	}

	/** Hubungkan terjemahan lalu verifikasi. Mengembalikan pesan masalah atau ''. */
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
					return "Terjemahan Polylang tidak terhubung dengan benar (bahasa {$slug} => post #{$id}).";
				}
			}
		}
		return '';
	}

	/** Kategori versi bahasa tertentu (0 = tidak ada terjemahannya, jangan dipasang). */
	public static function category( int $cat_id, string $slug ): int {
		if ( $cat_id <= 0 ) {
			return 0;
		}
		return function_exists( 'pll_get_term' ) ? (int) pll_get_term( $cat_id, $slug ) : $cat_id;
	}

	/** @return int[] ID tag untuk bahasa tertentu (dibuat bila belum ada, slug diberi akhiran bahasa). */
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
	 * Perbaiki bahasa dan hubungan terjemahan untuk post satu video.
	 *
	 * @param array<string,int> $posts bahasa => ID post.
	 * @return string[] baris laporan.
	 * @throws \RuntimeException Jika bahasa tidak ada di Polylang.
	 */
	public static function repair( array $posts ): array {
		$s    = Settings::all();
		$keys = array_keys( $posts );
		$map  = self::map( array_combine( $keys, array_map( static fn( $k ) => [ Languages::configured_code( $k ), $k ], $keys ) ) );
		$out  = [];
		$link = [];

		foreach ( $posts as $key => $pid ) {
			$err   = self::assign( (int) $pid, $map[ $key ] );
			$out[] = "Post #{$pid} => bahasa {$map[$key]}" . ( $err ? " GAGAL: {$err}" : ' OK' );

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
		$out[] = 'Hubungan terjemahan: ' . ( $err ?: 'OK' );
		return $out;
	}
}

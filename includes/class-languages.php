<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Daftar bahasa target artikel dan pemetaan video => post per bahasa. Sebagian besar fungsi murni. */
class Languages {
	const MAX = 6;

	const NAMES = [
		'id' => 'Bahasa Indonesia',
		'en' => 'English',
		'ms' => 'Bahasa Melayu',
		'ar' => 'Arabic',
		'zh' => 'Chinese',
		'ja' => 'Japanese',
		'ko' => 'Korean',
		'es' => 'Spanish',
		'fr' => 'French',
		'de' => 'German',
		'pt' => 'Portuguese',
		'ru' => 'Russian',
		'hi' => 'Hindi',
		'tr' => 'Turkish',
		'th' => 'Thai',
		'vi' => 'Vietnamese',
		'nl' => 'Dutch',
		'it' => 'Italian',
	];

	/** "ID, en ,ms,xx!" => ['id','en','ms','xx'] (kode 2-3 huruf, unik, maksimal 6). */
	public static function parse( string $csv ): array {
		$out = [];
		foreach ( preg_split( '/[\s,;]+/', strtolower( $csv ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $code ) {
			if ( preg_match( '/^[a-z]{2,3}$/', $code ) && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return array_slice( $out, 0, self::MAX );
	}

	/** Bahasa target dari pengaturan (default id, en). */
	public static function targets(): array {
		$list = self::parse( (string) Settings::get( 'target_languages', 'id,en' ) );
		return $list ?: [ 'id', 'en' ];
	}

	public static function name( string $code ): string {
		return self::NAMES[ $code ] ?? strtoupper( $code );
	}

	/** Bahasa target yang belum punya artikel. */
	public static function missing( array $targets, array $posts ): array {
		$have = array_keys( array_filter( $posts ) );
		return array_values( array_diff( $targets, $have ) );
	}

	/**
	 * Peta bahasa => ID post dari baris video. Memakai posts_json, atau kolom lama post_id_id/post_id_en.
	 *
	 * @return array<string,int>
	 */
	public static function posts_map( array $row ): array {
		$map  = [];
		$json = json_decode( (string) ( $row['posts_json'] ?? '' ), true );
		if ( is_array( $json ) ) {
			foreach ( $json as $lang => $pid ) {
				if ( (int) $pid > 0 ) {
					$map[ (string) $lang ] = (int) $pid;
				}
			}
		}
		if ( ! $map ) {
			if ( (int) ( $row['post_id_id'] ?? 0 ) > 0 ) {
				$map['id'] = (int) $row['post_id_id'];
			}
			if ( (int) ( $row['post_id_en'] ?? 0 ) > 0 ) {
				$map['en'] = (int) $row['post_id_en'];
			}
		}
		return $map;
	}

	/** Kolom DB untuk disimpan: posts_json plus kolom lama id/en. */
	public static function db_columns( array $posts ): array {
		return [
			'posts_json' => wp_json_encode( $posts ),
			'post_id_id' => (int) ( $posts['id'] ?? 0 ),
			'post_id_en' => (int) ( $posts['en'] ?? 0 ),
		];
	}

	/** Kode bahasa yang dipakai di pengaturan Polylang untuk kode ISO tertentu. */
	public static function configured_code( string $iso ): string {
		if ( 'id' === $iso ) {
			return (string) Settings::get( 'lang_id', 'id' );
		}
		if ( 'en' === $iso ) {
			return (string) Settings::get( 'lang_en', 'en' );
		}
		return $iso;
	}

	public static function faq_heading( string $code ): string {
		return [ 'id' => 'Pertanyaan yang sering diajukan', 'ms' => 'Soalan lazim' ][ $code ] ?? 'Frequently asked questions';
	}

	public static function video_word( string $code ): string {
		return 'id' === $code ? 'video ini' : 'this video';
	}

	public static function ai_note( string $code, string $link ): string {
		return 'id' === $code ? "Artikel ini dibuat dengan bantuan AI dari {$link}." : "This article was created with AI assistance from {$link}.";
	}
}

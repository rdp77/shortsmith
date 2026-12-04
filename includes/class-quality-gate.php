<?php
namespace Shortsmith;

/**
 * Pemeriksaan kualitas sebelum terbit. Gagal = artikel tetap dibuat, tapi sebagai draft.
 * Fungsi murni (tanpa WordPress).
 */
class Quality_Gate {
	const STOP_ID = [ 'yang', 'dan', 'di', 'untuk', 'dengan', 'ini', 'itu', 'dari', 'pada', 'adalah', 'akan', 'dalam', 'tidak', 'atau', 'kamu', 'bisa' ];
	const STOP_EN = [ 'the', 'and', 'of', 'to', 'in', 'is', 'for', 'with', 'that', 'this', 'are', 'you', 'on', 'it', 'can', 'your' ];

	const REFUSAL = '/(as an ai|sebagai (sebuah )?(model )?ai\b|i (cannot|can\'t|am unable to) (help|assist|access|watch|view)|maaf,? saya tidak (dapat|bisa)|lorem ipsum|\[(insert|isi|todo|placeholder)[^\]]*\]|\bTODO\b)/iu';

	/** @return string[] daftar alasan gagal (kosong = lolos). */
	/** @param bool $strict Mode AI: FAQ 3-5 item dan struktur heading wajib. Mode tanpa AI: dilonggarkan. */
	public static function check( array $a, string $lang, int $min_words, bool $strict = true ): array {
		$fail  = [];
		$text  = self::plain( (string) ( $a['content_html'] ?? '' ) );
		$words = self::word_count( $text );

		if ( $words < $min_words ) {
			$fail[] = "[{$lang}] isi hanya {$words} kata (minimal {$min_words})";
		}

		$faq_count = count( (array) ( $a['faq'] ?? [] ) );
		if ( $strict && ( $faq_count < 3 || $faq_count > 5 ) ) {
			$fail[] = "[{$lang}] FAQ berisi {$faq_count} item (harus 3-5)";
		}

		if ( $strict ) {
			foreach ( self::structure( (string) ( $a['content_html'] ?? '' ), $min_words >= 200 ? 3 : 2 ) as $issue ) {
				$fail[] = "[{$lang}] struktur: {$issue}";
			}
		}

		if ( '' === trim( (string) ( $a['meta_description'] ?? '' ) ) ) {
			$fail[] = "[{$lang}] meta description kosong";
		}

		if ( mb_strlen( (string) ( $a['title'] ?? '' ) ) > 120 ) {
			$fail[] = "[{$lang}] judul lebih dari 120 karakter";
		}

		if ( $words > 0 && ! self::language_matches( $text, $lang ) ) {
			$fail[] = "[{$lang}] bahasa isi tidak sesuai";
		}

		$haystack = $text . ' ' . ( $a['title'] ?? '' ) . ' ' . ( $a['summary'] ?? '' );
		if ( preg_match( self::REFUSAL, $haystack ) ) {
			$fail[] = "[{$lang}] terdeteksi penolakan model atau placeholder";
		}

		return $fail;
	}

	/**
	 * Periksa struktur heading isi artikel. Judul artikel adalah H1 milik tema, jadi isi hanya boleh H2/H3.
	 *
	 * @return string[] daftar masalah (kosong = baik).
	 */
	public static function structure( string $html, int $min_h2 = 3 ): array {
		$issues = [];
		if ( preg_match( '/<h1[\s>]/i', $html ) ) {
			$issues[] = 'mengandung <h1> (judul sudah H1 dari tema)';
		}

		preg_match_all( '/<h([1-6])[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER );
		$h2     = 0;
		$titles = [];
		foreach ( $m as $h ) {
			$level = (int) $h[1];
			$text  = trim( strip_tags( $h[2] ) );
			if ( '' === $text ) {
				$issues[] = 'ada heading kosong';
				continue;
			}
			if ( 2 === $level ) {
				++$h2;
			}
			if ( 3 === $level && 0 === $h2 ) {
				$issues[] = '<h3> muncul sebelum <h2> pertama';
			}
			if ( mb_strlen( $text ) > 100 ) {
				$issues[] = 'heading lebih dari 100 karakter';
			}
			$key = mb_strtolower( $text );
			if ( isset( $titles[ $key ] ) ) {
				$issues[] = "heading ganda: {$text}";
			}
			$titles[ $key ] = true;
		}

		if ( $h2 < $min_h2 ) {
			$issues[] = "hanya {$h2} <h2> (minimal {$min_h2})";
		}
		return array_values( array_unique( $issues ) );
	}

	public static function plain( string $html ): string {
		return trim( html_entity_decode( strip_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public static function word_count( string $text ): int {
		$parts = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		return $parts ? count( $parts ) : 0;
	}

	public static function language_matches( string $text, string $lang ): bool {
		$tokens = preg_split( '/[^\p{L}]+/u', mb_strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		$id     = 0;
		$en     = 0;
		foreach ( $tokens as $t ) {
			if ( in_array( $t, self::STOP_ID, true ) ) {
				++$id;
			} elseif ( in_array( $t, self::STOP_EN, true ) ) {
				++$en;
			}
		}

		if ( 'id' !== $lang && 'en' !== $lang ) {
			return true; // Tidak ada daftar stopword untuk bahasa lain.
		}
		return 'id' === $lang ? $id > $en : $en > $id;
	}
}

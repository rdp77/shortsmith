<?php
namespace Shortsmith;

/**
 * Quality check before publishing. Failing = the article is still created, but as a draft.
 * Pure function (no WordPress).
 */
class Quality_Gate {
	const STOP_ID = [ 'yang', 'dan', 'di', 'untuk', 'dengan', 'ini', 'itu', 'dari', 'pada', 'adalah', 'akan', 'dalam', 'tidak', 'atau', 'kamu', 'bisa' ];
	const STOP_EN = [ 'the', 'and', 'of', 'to', 'in', 'is', 'for', 'with', 'that', 'this', 'are', 'you', 'on', 'it', 'can', 'your' ];

	const REFUSAL = '/(as an ai|sebagai (sebuah )?(model )?ai\b|i (cannot|can\'t|am unable to) (help|assist|access|watch|view)|maaf,? saya tidak (dapat|bisa)|lorem ipsum|\[(insert|isi|todo|placeholder)[^\]]*\]|\bTODO\b)/iu';

	/** @return string[] list of failure reasons (empty = pass). */
	/** @param bool $strict AI mode: 3-5 FAQ items and heading structure required. Non-AI mode: relaxed. */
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
	 * Check the heading structure of the article body. The article title is the theme's H1, so the body may only use H2/H3.
	 *
	 * @return string[] list of problems (empty = fine).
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
			return true; // No stopword list for other languages.
		}
		return 'id' === $lang ? $id > $en : $en > $id;
	}
}

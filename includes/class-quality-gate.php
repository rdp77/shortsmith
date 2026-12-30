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

	/** Languages written without spaces between words: characters per English-equivalent word. */
	const CHARS_PER_WORD = [ 'zh' => 2, 'ja' => 2, 'th' => 5 ];
	const NO_SPACE_CHARS = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]';

	/** Languages with their own script: most letters must be in that script. */
	const SCRIPTS = [
		'ar' => '\p{Arabic}',
		'zh' => '\p{Han}',
		'ja' => '[\p{Han}\p{Hiragana}\p{Katakana}]',
		'ko' => '\p{Hangul}',
		'th' => '\p{Thai}',
		'ru' => '\p{Cyrillic}',
		'hi' => '\p{Devanagari}',
	];

	/** Characters from the start of the body where the focus keyword must appear (about the first 130 words). */
	const INTRO_CHARS = 800;

	/**
	 * @param bool   $strict       AI mode: 3-5 FAQ items, heading structure, focus keyword, and an original title required. Non-AI mode: relaxed.
	 * @param string $source_title Video title the article title must differ from (empty = not checked).
	 * @param string[] $used_keywords Focus keywords of other articles in this language.
	 * @return string[] list of failure reasons (empty = pass).
	 */
	public static function check( array $a, string $lang, int $min_words, bool $strict = true, string $source_title = '', array $used_keywords = [] ): array {
		$fail  = [];
		$text  = self::plain( (string) ( $a['content_html'] ?? '' ) );
		$words = self::word_count( $text, $lang );

		if ( $words < $min_words ) {
			$fail[] = "[{$lang}] content has only {$words} words (minimum {$min_words})";
		}

		$faq_count = count( (array) ( $a['faq'] ?? [] ) );
		if ( $strict && ( $faq_count < 3 || $faq_count > 5 ) ) {
			$fail[] = "[{$lang}] FAQ has {$faq_count} items (must be 3-5)";
		}

		if ( $strict ) {
			foreach ( self::structure( (string) ( $a['content_html'] ?? '' ), $min_words >= 200 ? 3 : 2 ) as $issue ) {
				$fail[] = "[{$lang}] structure: {$issue}";
			}
			foreach ( self::keyword( (string) ( $a['focus_keyword'] ?? '' ), (string) ( $a['title'] ?? '' ), $text, $used_keywords ) as $issue ) {
				$fail[] = "[{$lang}] SEO: {$issue}";
			}
			if ( self::copies_title( (string) ( $a['title'] ?? '' ), $source_title ) ) {
				$fail[] = "[{$lang}] SEO: title is too similar to the video title, rewrite it with different wording and a different angle";
			}
		}

		if ( '' === trim( (string) ( $a['meta_description'] ?? '' ) ) ) {
			$fail[] = "[{$lang}] meta description is empty";
		}

		if ( mb_strlen( (string) ( $a['title'] ?? '' ) ) > 120 ) {
			$fail[] = "[{$lang}] title is longer than 120 characters";
		}

		if ( $words > 0 && ! self::language_matches( $text, $lang ) ) {
			$fail[] = "[{$lang}] content is in the wrong language";
		}

		$haystack = $text . ' ' . ( $a['title'] ?? '' ) . ' ' . ( $a['summary'] ?? '' );
		if ( preg_match( self::REFUSAL, $haystack ) ) {
			$fail[] = "[{$lang}] model refusal or placeholder detected";
		}

		return $fail;
	}

	/**
	 * Focus keyword placement (in the title and in the opening of the body), and whether another article already has it.
	 *
	 * @param string[] $used
	 * @return string[]
	 */
	public static function keyword( string $keyword, string $title, string $text, array $used = [] ): array {
		$kw = self::fold( $keyword );
		if ( '' === $kw ) {
			return [ 'focus keyword is empty' ];
		}
		$issues = [];
		if ( ! str_contains( self::fold( $title ), $kw ) ) {
			$issues[] = "focus keyword \"{$keyword}\" is not in the title";
		}
		if ( ! str_contains( self::fold( mb_substr( $text, 0, self::INTRO_CHARS ) ), $kw ) ) {
			$issues[] = "focus keyword \"{$keyword}\" is not in the opening paragraph";
		}
		if ( in_array( $kw, array_map( [ self::class, 'fold' ], $used ), true ) ) {
			$issues[] = "focus keyword \"{$keyword}\" is already used by another article, choose a different one";
		}
		return $issues;
	}

	/** Same title apart from a small edit. Hashtags are ignored: Shorts titles often end with them. */
	private static function copies_title( string $title, string $source_title ): bool {
		return Duplicate_Detector::similarity( Duplicate_Detector::normalize( $title ), Duplicate_Detector::normalize( Title::clean( $source_title ) ) ) >= Duplicate_Detector::SIMILARITY_THRESHOLD;
	}

	/** Lowercase, punctuation as spaces, single spaces: so "Laravel-12" matches "laravel 12". */
	private static function fold( string $s ): string {
		$s = preg_replace( '/[^\p{L}\p{N}\p{M}]+/u', ' ', mb_strtolower( $s ) ) ?? $s;
		return trim( $s );
	}

	/**
	 * Check the heading structure of the article body. The article title is the theme's H1, so the body
	 * opens with a paragraph and uses only H2 sections with optional H3 subsections.
	 *
	 * @return string[] list of problems (empty = fine).
	 */
	public static function structure( string $html, int $min_h2 = 3 ): array {
		$issues = [];
		if ( preg_match( '/<h1[\s>]/i', $html ) ) {
			$issues[] = 'contains <h1> (the theme already uses H1 for the title)';
		}
		if ( '' !== trim( $html ) && ! preg_match( '/^\s*<p[\s>]/i', $html ) ) {
			$issues[] = 'content must start with an opening paragraph, not a heading or list';
		}

		preg_match_all( '/<h([1-6])[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER );
		$h2     = 0;
		$titles = [];
		foreach ( $m as $h ) {
			$level = (int) $h[1];
			$text  = trim( strip_tags( $h[2] ) );
			if ( '' === $text ) {
				$issues[] = 'has an empty heading';
				continue;
			}
			if ( 2 === $level ) {
				++$h2;
			}
			if ( 3 === $level && 0 === $h2 ) {
				$issues[] = '<h3> appears before the first <h2>';
			}
			if ( $level > 3 ) {
				$issues[] = 'uses <h4>-<h6> (only <h2> and <h3> are allowed)';
			}
			if ( mb_strlen( $text ) > 100 ) {
				$issues[] = 'heading is longer than 100 characters';
			}
			$key = mb_strtolower( $text );
			if ( isset( $titles[ $key ] ) ) {
				$issues[] = "duplicate heading: {$text}";
			}
			$titles[ $key ] = true;
		}

		if ( $h2 < $min_h2 ) {
			$issues[] = "only {$h2} <h2> (minimum {$min_h2})";
		}
		return array_values( array_unique( $issues ) );
	}

	public static function plain( string $html ): string {
		return trim( html_entity_decode( strip_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Word count. For languages without spaces (zh, ja, th) characters are converted to English-equivalent
	 * words, otherwise every such article would count as a handful of "words" and always fail the minimum.
	 */
	public static function word_count( string $text, string $lang = '' ): int {
		$ratio = self::CHARS_PER_WORD[ $lang ] ?? 0;
		$extra = 0;
		if ( $ratio ) {
			$extra = intdiv( (int) preg_match_all( '/' . self::NO_SPACE_CHARS . '/u', $text ), $ratio );
			$text  = preg_replace( '/' . self::NO_SPACE_CHARS . '+/u', ' ', $text ) ?? $text;
			return $extra + (int) preg_match_all( '/[\p{L}\p{N}]+/u', $text );
		}
		$parts = preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		return $parts ? count( $parts ) : 0;
	}

	public static function language_matches( string $text, string $lang ): bool {
		if ( isset( self::SCRIPTS[ $lang ] ) ) {
			$letters = (int) preg_match_all( '/\p{L}/u', $text );
			$script  = (int) preg_match_all( '/' . self::SCRIPTS[ $lang ] . '/u', $text );
			if ( 'ja' === $lang && 0 === (int) preg_match_all( '/[\p{Hiragana}\p{Katakana}]/u', $text ) ) {
				return false; // Han only = Chinese, not Japanese.
			}
			return $letters > 0 && $script / $letters >= 0.5;
		}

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

		if ( 'id' === $lang || 'en' === $lang ) {
			return 'id' === $lang ? $id > $en : $en > $id;
		}

		// Other Latin-script languages: the usual failure is the model answering in English (or Indonesian).
		// Natural text in these languages has well under 8% of these stopwords. Malay shares Indonesian stopwords.
		$n = max( 1, count( $tokens ) );
		if ( $en / $n > 0.08 ) {
			return false;
		}
		return 'ms' === $lang || $id / $n <= 0.08;
	}
}

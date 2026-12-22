<?php
namespace Shortsmith;

/** Cleans article titles: no emoji, no hashtags. Pure function (no WordPress). */
class Title {
	/** Explicit ranges, because \p{Extended_Pictographic} is missing from the PCRE of older supported PHP versions. */
	const EMOJI   = '[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2194}-\x{21AA}\x{231A}\x{231B}\x{2328}\x{23CF}\x{23E9}-\x{23FA}\x{24C2}\x{3030}\x{303D}\x{3297}\x{3299}\x{E0020}-\x{E007F}][\x{FE0F}\x{200D}\x{20E3}]*';
	const HASHTAG = '[#＃]\d*[\p{L}_][\p{L}\p{N}\p{M}_]*';

	/**
	 * Hashtags at the end are dropped. Inside a sentence only the # goes, because the word carries meaning
	 * ("Belajar #laravel dari nol"). "C#" and "#3" are not hashtags and stay.
	 */
	public static function clean( string $title ): string {
		$title = self::replace( '/\s*(?:' . self::EMOJI . '\s*)+(?=[!?.,:;]+(?:\s|$))/u', '', $title );
		$title = self::replace( '/(?:' . self::EMOJI . ')+/u', ' ', $title );
		$title = self::replace( '/[\x{FE0F}\x{20E3}]+/u', '', $title ); // Left over from keycap emoji: the digit stays.
		$title = self::replace( '/[#＃](?:yt|youtube)?shorts?(?![\p{L}\p{N}_])/iu', ' ', $title );

		$short = self::replace( '/(?<![\p{L}\p{N}])(?:' . self::HASHTAG . '\s*)+$/u', '', $title );
		$title = '' !== self::tidy( $short ) ? $short : $title; // A title made only of hashtags keeps its words.
		$title = self::replace( '/(?<![\p{L}\p{N}])(?:' . self::HASHTAG . ')+/u', static fn( $m ) => str_replace( [ '#', '＃' ], ' ', $m[0] ), $title );
		return self::tidy( $title );
	}

	/** Single spaces, and no separator left hanging where an emoji or hashtag was. */
	private static function tidy( string $s ): string {
		$s = self::replace( '/\s+/u', ' ', $s );
		return self::replace( '/^[\s|\-–—:,]+|[\s|\-–—:,]+$/u', '', $s );
	}

	/** preg_replace that keeps the text when it is not valid UTF-8. */
	private static function replace( string $pattern, string|callable $with, string $s ): string {
		return ( is_string( $with ) ? preg_replace( $pattern, $with, $s ) : preg_replace_callback( $pattern, $with, $s ) ) ?? $s;
	}
}

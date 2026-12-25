<?php
namespace Shortsmith;

/**
 * Draws the title card used as an article's featured image: the title on top and the focus keyword very large,
 * slightly cropped by the bottom edge. Needs GD only (no WordPress).
 */
class Title_Card {
	/** Bump when the design changes, so refreshed articles get a new card. */
	const VERSION = '1';

	const WIDTH  = 1200;
	const HEIGHT = 630;
	const INK    = '17130f';

	/** Backgrounds. Each one keeps at least 4.5:1 contrast with INK (checked in tests/run.php). */
	const COLORS = [ 'e8593a', 'f0b91f', '8fb8de', '6fbf8b', 'f29bb0', '4fb8b0' ];

	private const QUALITY = 90;
	private const MARGIN  = 60;
	private const INNER   = self::WIDTH - 2 * self::MARGIN;

	private const SEMIBOLD  = 'BarlowCondensed-SemiBold.ttf';
	private const EXTRABOLD = 'BarlowCondensed-ExtraBold.ttf';

	/** Capital letter height relative to the font size (both weights). */
	private const CAP = 0.7;

	private const TITLE_LEADING   = 1.02;
	private const KEYWORD_LEADING = 0.92;

	/** One keyword line below this size is split into two lines of at most this size. */
	private const KEYWORD_SPLIT = 170;
	private const KEYWORD_MAX   = 370;

	/** Characters that exist in both font files. Anything else would be drawn as an empty box. */
	private const COVERED = '/^[\x{20}-\x{7E}\x{A0}-\x{113}\x{116}-\x{12B}\x{12D}-\x{131}\x{133}-\x{137}\x{139}-\x{13E}\x{140}-\x{148}\x{14A}-\x{14D}\x{14F}-\x{17E}\x{1A0}\x{1A1}\x{1AF}\x{1B0}\x{218}-\x{21B}\x{1E80}-\x{1E85}\x{1EA0}-\x{1EF9}\x{2010}\x{2013}\x{2014}\x{2018}-\x{201A}\x{201C}-\x{201E}\x{2020}-\x{2022}\x{2026}\x{2032}\x{2033}\x{20AC}\x{2122}\x{2212}\x{2260}\x{2264}\x{2265}]*$/u';

	/** Characters missing from the fonts => how the card writes them. The last four are invisible. */
	private const REPLACE = [ "\u{2011}" => '-', "\u{2192}" => '->', "\u{2190}" => '<-', "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '', "\u{FEFF}" => '' ];

	public static function supported(): bool {
		return function_exists( 'imagewebp' ) && function_exists( 'imagettftext' ) && ! empty( gd_info()['WebP Support'] );
	}

	/** Plain text for the card: no tags or HTML entities, single spaces. */
	public static function text( string $s ): string {
		// A "<" that never closes is text ("<100KB"), but strip_tags() would drop everything after it.
		$s = (string) preg_replace( '/<(?![^<>]*>)/', '&lt;', $s );
		$s = html_entity_decode( strip_tags( $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = strtr( $s, self::REPLACE );
		if ( class_exists( \Normalizer::class ) ) {
			$s = \Normalizer::normalize( $s ) ?: $s; // "e" + a separate accent => "é", which the fonts have.
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	public static function covers( string $s ): bool {
		return 1 === preg_match( self::COVERED, $s );
	}

	/** Background of a video's cards. The same for every language. */
	public static function color( string $video_id ): string {
		return self::COLORS[ crc32( $video_id ) % count( self::COLORS ) ];
	}

	/**
	 * Position of every line of text. Sizes are in pixels, y is the baseline.
	 *
	 * @return array<int,array{role:string,text:string,font:string,size:float,x:int,y:int,box:int[]}> box = left, top, right, bottom.
	 */
	public static function layout( string $title, string $keyword, string $domain ): array {
		$domain_line  = self::domain_line( $domain );
		$keyword_rows = '' === $keyword ? [] : self::keyword_lines( $keyword );

		if ( $keyword_rows ) {
			$bottom      = min( array_map( static fn( $l ) => $l['box'][1], $keyword_rows ) ) - 30;
			$title_lines = self::title_lines( $title, 77, 720, self::MARGIN, $bottom );
		} else {
			$title_lines = self::title_lines( $title, 150, self::INNER, 130, self::HEIGHT - self::MARGIN );
		}
		return array_merge( $title_lines, [ $domain_line ], $keyword_rows );
	}

	/**
	 * @return string WebP bytes.
	 * @throws \RuntimeException When the image cannot be created.
	 */
	public static function render( string $title, string $keyword, string $domain, string $video_id ): string {
		if ( ! self::supported() ) {
			throw new \RuntimeException( 'PHP needs the GD extension with FreeType and WebP support.' );
		}
		$img = imagecreatetruecolor( self::WIDTH, self::HEIGHT );
		if ( ! $img ) {
			throw new \RuntimeException( 'GD could not create the image.' );
		}
		imagefill( $img, 0, 0, (int) hexdec( self::color( $video_id ) ) );
		foreach ( self::layout( $title, $keyword, $domain ) as $l ) {
			if ( false === imagettftext( $img, self::points( $l['size'] ), 0, $l['x'], $l['y'], (int) hexdec( self::INK ), self::font( $l['font'] ), $l['text'] ) ) {
				throw new \RuntimeException( 'GD could not draw the text.' );
			}
		}

		ob_start();
		$ok    = imagewebp( $img, null, self::QUALITY );
		$bytes = (string) ob_get_clean();
		if ( ! $ok || '' === $bytes ) {
			throw new \RuntimeException( 'GD could not write the WebP file.' );
		}
		return $bytes;
	}

	private static function domain_line( string $domain ): array {
		$size  = self::fit( $domain, self::SEMIBOLD, 30, 320 );
		$width = self::width( $domain, self::SEMIBOLD, $size );
		return self::line( 'domain', $domain, self::SEMIBOLD, $size, self::WIDTH - self::MARGIN - $width, self::MARGIN + (int) round( self::CAP * $size ) );
	}

	/** Largest title that fits the area. Words are never cut, so a very long word makes the text smaller. */
	private static function title_lines( string $title, int $size, int $max_width, int $top, int $bottom ): array {
		for ( ; ; $size = max( 1, $size - 2 ) ) {
			$lines = [];
			$fits  = true;
			$y     = $top + self::CAP * $size;
			foreach ( self::wrap( $title, $size, $max_width ) as $text ) {
				$line    = self::line( 'title', $text, self::SEMIBOLD, $size, self::MARGIN, (int) round( $y ) );
				$fits    = $fits && $line['box'][2] <= self::MARGIN + $max_width && $line['box'][3] <= $bottom;
				$lines[] = $line;
				$y      += self::TITLE_LEADING * $size;
			}
			if ( $fits || 1 === $size ) {
				return $lines;
			}
		}
	}

	private static function keyword_lines( string $keyword ): array {
		$rows = [ $keyword ];
		$size = self::fit( $keyword, self::EXTRABOLD, self::KEYWORD_MAX, self::INNER );
		if ( $size < self::KEYWORD_SPLIT && str_contains( $keyword, ' ' ) ) {
			$rows = self::split( $keyword );
			$size = min( array_map( static fn( $r ) => self::fit( $r, self::EXTRABOLD, self::KEYWORD_SPLIT, self::INNER ), $rows ) );
		}

		$lines = [];
		$y     = self::HEIGHT + 0.06 * self::CAP * $size - ( count( $rows ) - 1 ) * self::KEYWORD_LEADING * $size;
		foreach ( $rows as $text ) {
			$line = self::line( 'keyword', $text, self::EXTRABOLD, $size, self::MARGIN, (int) round( $y ) );
			// Letters like "p" may run off the card, so only the part above the baseline counts.
			$line['box'][3] = $line['y'];
			$lines[]        = $line;
			$y             += self::KEYWORD_LEADING * $size;
		}
		return $lines;
	}

	/** @return string[] Two lines with the most even widths. */
	private static function split( string $text ): array {
		$words = explode( ' ', $text );
		$best  = [];
		$least = PHP_INT_MAX;
		for ( $i = 1, $n = count( $words ); $i < $n; $i++ ) {
			$rows  = [ implode( ' ', array_slice( $words, 0, $i ) ), implode( ' ', array_slice( $words, $i ) ) ];
			$width = max( self::width( $rows[0], self::EXTRABOLD, 100 ), self::width( $rows[1], self::EXTRABOLD, 100 ) );
			if ( $width < $least ) {
				[ $best, $least ] = [ $rows, $width ];
			}
		}
		return $best;
	}

	/** @return string[] */
	private static function wrap( string $text, int $size, int $max_width ): array {
		$lines = [];
		$line  = '';
		foreach ( explode( ' ', $text ) as $word ) {
			$try = '' === $line ? $word : "{$line} {$word}";
			if ( '' !== $line && self::width( $try, self::SEMIBOLD, $size ) > $max_width ) {
				$lines[] = $line;
				$try     = $word;
			}
			$line = $try;
		}
		$lines[] = $line;
		return $lines;
	}

	/** Largest size up to $max at which the text fits the width. */
	private static function fit( string $text, string $font, int $max, int $max_width ): int {
		$size = (int) min( $max, floor( 100 * $max_width / max( 1, self::width( $text, $font, 100 ) ) ) );
		while ( $size > 1 && self::width( $text, $font, $size ) > $max_width ) {
			--$size;
		}
		return max( 1, $size );
	}

	/** Distance from the drawing position to the right edge of the text. */
	private static function width( string $text, string $font, float $size ): int {
		return self::bounds( $text, $font, $size )[2];
	}

	private static function line( string $role, string $text, string $font, float $size, int $x, int $y ): array {
		[ $left, $top, $right, $bottom ] = self::bounds( $text, $font, $size );
		return [
			'role' => $role,
			'text' => $text,
			'font' => $font,
			'size' => $size,
			'x'    => $x,
			'y'    => $y,
			'box'  => [ $x + $left, $y + $top, $x + $right, $y + $bottom ],
		];
	}

	/** @return int[] left, top, right, bottom relative to the drawing position. */
	private static function bounds( string $text, string $font, float $size ): array {
		$b = imagettfbbox( self::points( $size ), 0, self::font( $font ), $text );
		if ( false === $b ) {
			throw new \RuntimeException( 'GD could not read the font.' );
		}
		return [ $b[0], $b[5], $b[4], $b[1] ];
	}

	/** GD takes font sizes in points at 96 dpi. */
	private static function points( float $pixels ): float {
		return $pixels * 72 / 96;
	}

	private static function font( string $file ): string {
		return SHORTSMITH_DIR . 'assets/fonts/' . $file;
	}
}

<?php
namespace Shortsmith;

/** Validates and normalizes JSON from the AI. Pure function (no WordPress). */
class Output_Parser {
	/** @throws \RuntimeException If the structure is unusable (treated as an error, not just a failed gate). */
	public static function parse( string $text, array $langs = [ 'id', 'en' ] ): array {
		$text = trim( $text );
		if ( preg_match( '/^```(?:json)?\s*(.*?)\s*```$/si', $text, $m ) ) {
			$text = $m[1];
		}

		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			$start = strpos( $text, '{' );
			$end   = strrpos( $text, '}' );
			if ( false !== $start && false !== $end && $end > $start ) {
				$data = json_decode( substr( $text, $start, $end - $start + 1 ), true );
			}
		}
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'AI output is not valid JSON (' . json_last_error_msg() . ').' );
		}
		return self::normalize( $data, $langs );
	}

	public static function normalize( array $data, array $langs = [ 'id', 'en' ] ): array {
		$out = [];

		foreach ( $langs as $lang ) {
			$a = $data[ $lang ] ?? null;
			if ( ! is_array( $a ) ) {
				throw new \RuntimeException( "AI output has no '{$lang}' section." );
			}

			$faq = [];
			foreach ( (array) ( $a['faq'] ?? [] ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$q   = self::str( $item['q'] ?? $item['question'] ?? '' );
				$ans = self::str( $item['a'] ?? $item['answer'] ?? '' );
				if ( '' !== $q && '' !== $ans ) {
					$faq[] = [ 'q' => $q, 'a' => $ans ];
				}
			}

			$out[ $lang ] = [
				'title'            => Title::clean( self::str( $a['title'] ?? '' ) ),
				'focus_keyword'    => self::str( $a['focus_keyword'] ?? '' ),
				'slug'          => self::str( $a['slug'] ?? '' ),
				'meta_description' => self::str( $a['meta_description'] ?? '' ),
				'summary'          => self::str( $a['summary'] ?? '' ),
				'content_html'     => self::str( $a['content_html'] ?? '' ),
				'faq'              => $faq,
				'categories'       => self::names( $a['categories'] ?? [], Terms::MAX['category'] ),
				'tags'             => self::names( $a['tags'] ?? [], Terms::MAX['post_tag'] ),
			];

			if ( '' === $out[ $lang ]['title'] || '' === $out[ $lang ]['content_html'] ) {
				throw new \RuntimeException( "AI output for '{$lang}' has no title or content." );
			}
		}

		return $out;
	}

	/** @return string[] The first $max usable names. */
	private static function names( $list, int $max ): array {
		return array_slice( array_values( array_filter( array_map( [ self::class, 'str' ], (array) $list ), 'strlen' ) ), 0, $max );
	}

	private static function str( $v ): string {
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}
}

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
			throw new \RuntimeException( 'Output AI bukan JSON valid (' . json_last_error_msg() . ').' );
		}
		return self::normalize( $data, $langs );
	}

	public static function normalize( array $data, array $langs = [ 'id', 'en' ] ): array {
		$out = [];

		foreach ( $langs as $lang ) {
			$a = $data[ $lang ] ?? null;
			if ( ! is_array( $a ) ) {
				throw new \RuntimeException( "Output AI tidak memuat bagian '{$lang}'." );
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

			$tags = [];
			foreach ( (array) ( $a['tags'] ?? [] ) as $tag ) {
				$tag = self::str( $tag );
				if ( '' !== $tag ) {
					$tags[] = $tag;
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
				'tags'             => array_slice( $tags, 0, 5 ),
			];

			if ( '' === $out[ $lang ]['title'] || '' === $out[ $lang ]['content_html'] ) {
				throw new \RuntimeException( "Output AI untuk '{$lang}' tidak punya judul atau isi." );
			}
		}

		return $out;
	}

	private static function str( $v ): string {
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}
}

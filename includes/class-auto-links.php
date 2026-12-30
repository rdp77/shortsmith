<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Links the focus keywords of other articles inside the text. Added when the page is shown: old articles link to new
 * ones, and the stored article (the source for translations) stays clean.
 */
class Auto_Links {
	const MAX = 3;

	/** No links inside these. The plugin's own sections (FAQ, related articles) are <section>. */
	private const SKIP = 'a|h[1-6]|pre|code|script|style|button|textarea|figcaption|section';

	public static function boot(): void {
		add_filter( 'the_content', [ self::class, 'filter' ], 12 ); // After shortcodes (11), so their HTML is recognized.
	}

	public static function filter( $content ) {
		$id = (int) get_the_ID();
		if ( ! Settings::get( 'auto_links' ) || ! is_singular( 'post' ) || ! in_the_loop() || get_queried_object_id() !== $id ) {
			return $content;
		}
		$lang = (string) get_post_meta( $id, '_shortsmith_lang', true );
		if ( '' === $lang ) {
			return $content;
		}
		$own      = mb_strtolower( (string) get_post_meta( $id, '_shortsmith_focus_keyword', true ) );
		$keywords = [ $own => 0 ] + Keywords::published( $lang ); // 0: never link the article's own keyword, or a part of it.
		return self::apply(
			(string) $content,
			$keywords,
			static fn( int $pid ): string => $pid && $pid !== $id && 'publish' === get_post_status( $pid ) ? esc_url( (string) get_permalink( $pid ) ) : ''
		);
	}

	/**
	 * Pure function.
	 *
	 * @param array<string,int> $keywords Lowercase keyword => post ID.
	 * @param callable          $url      Post ID => escaped URL, or '' for no link. Only called for keywords in the text.
	 */
	public static function apply( string $html, array $keywords, callable $url ): string {
		$lower = mb_strtolower( $html );
		$ids   = [];
		foreach ( $keywords as $keyword => $id ) {
			$text = htmlspecialchars( (string) $keyword, ENT_NOQUOTES );
			if ( '' !== $text && str_contains( $lower, $text ) ) {
				$ids[ $text ] = $id;
			}
		}
		if ( ! $ids ) {
			return $html;
		}
		$pattern = self::pattern( array_map( 'strval', array_keys( $ids ) ) );
		$left    = self::MAX;
		$link    = static function ( array $m ) use ( &$ids, &$left, $url ): string {
			$key = mb_strtolower( $m[0] );
			$to  = $left > 0 && isset( $ids[ $key ] ) ? $url( $ids[ $key ] ) : '';
			if ( '' === $to ) {
				return $m[0];
			}
			unset( $ids[ $key ] );
			--$left;
			return "<a href=\"{$to}\">{$m[0]}</a>";
		};

		$depth = 0;
		$out   = '';
		foreach ( preg_split( '/(<!--.*?-->|<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: [ $html ] as $part ) {
			if ( str_starts_with( $part, '<' ) ) {
				if ( preg_match( '#^<(/?)(?:' . self::SKIP . ')(?=[\s>])#i', $part, $m ) ) {
					$depth = max( 0, $depth + ( '' === $m[1] ? 1 : -1 ) );
				}
				$out .= $part;
				continue;
			}
			$out .= $depth ? $part : ( preg_replace_callback( $pattern, $link, $part ) ?? $part );
		}
		return $out;
	}

	/** Whole words only, longest keyword first. Languages without spaces have no word boundaries. */
	private static function pattern( array $texts ): string {
		usort( $texts, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		$parts = array_map(
			static fn( $text ) => preg_match( '/' . Quality_Gate::NO_SPACE_CHARS . '/u', $text )
				? preg_quote( $text, '/' )
				: '(?<![\p{L}\p{N}\p{M}&])' . preg_quote( $text, '/' ) . '(?![\p{L}\p{N}\p{M}])',
			$texts
		);
		return '/' . implode( '|', $parts ) . '/iu';
	}
}

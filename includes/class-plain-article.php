<?php
namespace Shortsmith;

/** Builds an article straight from the transcript without AI (one language, no FAQ). Pure function. */
class Plain_Article {
	const SENTENCES_PER_PARAGRAPH = 4;
	const WORDS_PER_PARAGRAPH     = 45;

	public static function build( string $title, string $transcript ): array {
		$text = trim( preg_replace( '/\s+/u', ' ', $transcript ) ?? $transcript );

		$paragraphs = array_map(
			static fn( $p ) => '<p>' . htmlspecialchars( $p, ENT_QUOTES, 'UTF-8' ) . '</p>',
			self::paragraphs( $text )
		);

		return [
			'title'            => Title::clean( $title ) ?: self::excerpt( $text, 60 ),
			'focus_keyword'    => '',
			'slug'             => '',
			'meta_description' => self::excerpt( $text, 155 ),
			'summary'          => '',
			'content_html'     => implode( "\n", $paragraphs ),
			'faq'              => [],
			'categories'       => [],
			'tags'             => [],
		];
	}

	/** @return string[] */
	public static function paragraphs( string $text ): array {
		if ( '' === $text ) {
			return [];
		}

		$sentences = preg_split( '/(?<=[.!?])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [ $text ];
		$words     = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [];

		// Auto-captions often lack punctuation: split by word count.
		if ( count( $sentences ) < 2 && count( $words ) > self::WORDS_PER_PARAGRAPH ) {
			return array_map( static fn( $chunk ) => implode( ' ', $chunk ), array_chunk( $words, self::WORDS_PER_PARAGRAPH ) );
		}

		return array_map( static fn( $chunk ) => implode( ' ', $chunk ), array_chunk( $sentences, self::SENTENCES_PER_PARAGRAPH ) );
	}

	public static function excerpt( string $text, int $max ): string {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max - 1 );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( false !== $space && $space > $max / 2 ? mb_substr( $cut, 0, $space ) : $cut, " ,.;:" ) . '…';
	}
}

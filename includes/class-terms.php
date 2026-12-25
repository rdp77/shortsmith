<?php
namespace Shortsmith;

/** Categories and tags: finds the site's own term for a name, and limits how many new ones an article may add. */
class Terms {
	const MAX     = [ 'category' => 3, 'post_tag' => 5 ];
	const MAX_NEW = [ 'category' => 1, 'post_tag' => 2 ];
	const PROMPT  = [ 'category' => 100, 'post_tag' => 200 ]; // Names sent to the AI. Matching always checks all of them.

	/**
	 * Key of the term that is the same name apart from spelling, or null. Pure function.
	 * Categories also match without their version: "PHP 8" is filed under "PHP".
	 *
	 * @param array<int|string,string> $existing Key => name.
	 * @return int|string|null
	 */
	public static function find( string $name, array $existing, string $taxonomy ) {
		$tries = [ $name ];
		if ( 'category' === $taxonomy ) {
			$tries[] = self::without_version( $name );
			$tries[] = preg_replace( '/\d+(?:\.\d+)*$/', '', $name ) ?? ''; // "PHP8". Only counts when that term exists, so "S3" stays "S3".
		}
		foreach ( array_unique( $tries ) as $try ) {
			$key = self::match( $try, $existing );
			if ( null !== $key ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * Choose the terms of one article: existing terms first, new names only up to MAX_NEW. Pure function.
	 *
	 * @param string[]          $wanted
	 * @param array<int,string> $existing Term ID => name.
	 * @param int               $free     The first $free names (default tags) do not count as new.
	 * @return array<int,int|string> Index in $wanted => term ID, or the name of a new term.
	 */
	public static function pick( array $wanted, array $existing, string $taxonomy, int $free = 0 ): array {
		$out = [];
		$new = [];
		$add = 0;
		foreach ( array_values( $wanted ) as $i => $name ) {
			if ( count( $out ) >= self::MAX[ $taxonomy ] ) {
				break;
			}
			$name = ltrim( trim( $name ), '# ' );
			if ( ! self::words( $name ) ) {
				continue;
			}
			$id = self::find( $name, $existing, $taxonomy );
			if ( null !== $id ) {
				if ( ! in_array( $id, $out, true ) ) {
					$out[ $i ] = $id;
				}
				continue;
			}
			if ( null !== self::find( $name, $new, $taxonomy ) || ( $i >= $free && $add >= self::MAX_NEW[ $taxonomy ] ) ) {
				continue;
			}
			$out[ $i ] = 'category' === $taxonomy ? self::without_version( $name ) : $name;
			$new[]     = $out[ $i ];
			$add      += $i >= $free ? 1 : 0;
		}
		return $out;
	}

	/**
	 * All terms of a taxonomy, most used first.
	 *
	 * @param string $slug Polylang language, or '' for every language.
	 * @return array<int,string> Term ID => name.
	 */
	public static function existing( string $taxonomy, string $slug ): array {
		$terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'count', 'order' => 'DESC', 'fields' => 'id=>name', 'lang' => $slug ] );
		return is_array( $terms ) ? $terms : [];
	}

	/** @return array{category:string[],post_tag:string[]} Names the AI can choose from when it writes in $lang. */
	public static function for_prompt( string $lang ): array {
		$code = Languages::configured_code( $lang );
		try {
			$slug = Polylang_Bridge::active() ? Polylang_Bridge::map( [ $lang => [ $code, $lang ] ] )[ $lang ] : '';
		} catch ( \RuntimeException $e ) {
			return [ 'category' => [], 'post_tag' => [] ]; // Publishing reports the missing language.
		}
		$out = [];
		foreach ( self::PROMPT as $taxonomy => $max ) {
			$out[ $taxonomy ] = array_map( [ self::class, 'plain' ], array_values( array_slice( self::existing( $taxonomy, $slug ), 0, $max, true ) ) );
		}
		return $out;
	}

	/**
	 * Term IDs for the names of one article. Missing terms are created within the limits of pick().
	 *
	 * @param string[] $wanted
	 * @param string   $slug Polylang language, or ''.
	 * @param int      $free See pick().
	 * @return array<int,int> Index in $wanted => term ID.
	 */
	public static function resolve( string $taxonomy, array $wanted, string $slug, int $free = 0 ): array {
		$out = [];
		foreach ( self::pick( $wanted, self::existing( $taxonomy, $slug ), $taxonomy, $free ) as $i => $term ) {
			$id = is_int( $term ) ? $term : self::create( $term, $taxonomy, $slug );
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[ $i ] = $id;
			}
		}
		return $out;
	}

	/**
	 * Categories of an article in another language. Linked translations come first. The rest is found or created
	 * from the AI's translated name and linked, so both languages keep the same categories.
	 *
	 * @param array<int,int>    $source Index => term ID in $from.
	 * @param array<int,string> $names  Index => name in $to.
	 * @param int               $asked  Categories the AI had to translate. With another number of names, nobody knows which
	 *                                  name belongs to which category, so only existing links are used.
	 * @return array<int,int> Index => term ID in $to.
	 */
	public static function translate( array $source, array $names, string $from, string $to, int $asked ): array {
		$names    = count( $names ) === $asked ? $names : [];
		$out      = [];
		$existing = self::existing( 'category', $to );
		foreach ( $source as $i => $source_id ) {
			$id = (int) pll_get_term( $source_id, $to );
			if ( ! $id ) {
				$name = self::pick( [ (string) ( $names[ $i ] ?? '' ) ], $existing, 'category' )[0] ?? 0;
				$id   = is_int( $name ) ? $name : self::create( $name, 'category', $to );
				if ( ! $id ) {
					continue;
				}
				$existing += [ $id => (string) $name ]; // A new term can also fit the next category.
				if ( ! pll_get_term( $id, $from ) ) { // A match that already belongs to another category keeps its link.
					pll_save_term_translations( [ $from => $source_id, $to => $id ] + pll_get_term_translations( $source_id ) + pll_get_term_translations( $id ) );
				}
			}
			if ( ! in_array( $id, $out, true ) ) {
				$out[ $i ] = $id;
			}
		}
		return $out;
	}

	/** @return int New term ID, or 0 when it could not be created. The article is published without it. */
	private static function create( string $name, string $taxonomy, string $slug ): int {
		$name = sanitize_text_field( $name );
		$args = [];
		if ( '' !== $slug ) {
			// C++ and C# share the slug "c". WordPress would answer a taken slug with the same name in another language.
			$args['slug'] = wp_unique_term_slug( sanitize_title( $name ) . '-' . $slug, (object) [ 'taxonomy' => $taxonomy, 'parent' => 0 ] );
		}
		$r = wp_insert_term( wp_slash( $name ), $taxonomy, $args );
		if ( is_wp_error( $r ) ) {
			$id = '' === $slug ? (int) $r->get_error_data( 'term_exists' ) : 0;
			if ( ! $id ) {
				Logger::warning( 'term_failed', "Could not create the {$taxonomy} \"{$name}\": " . $r->get_error_message() );
			}
			return $id;
		}
		if ( '' !== $slug ) {
			pll_set_term_language( (int) $r['term_id'], $slug );
		}
		return (int) $r['term_id'];
	}

	/** @return array<int,string> Term ID => name. */
	public static function of_post( int $post_id, string $taxonomy ): array {
		$terms = get_the_terms( $post_id, $taxonomy );
		return is_array( $terms ) ? array_map( [ self::class, 'plain' ], array_column( $terms, 'name', 'term_id' ) ) : [];
	}

	/** WordPress stores names with HTML entities ("R&amp;D"). */
	private static function plain( string $name ): string {
		return html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** Same words, however they are spaced, wins over the same words in another order. */
	private static function match( string $name, array $existing ) {
		$words = self::words( $name );
		if ( ! $words ) {
			return null;
		}
		$joined   = implode( '', $words );
		$sorted   = self::sorted( $words );
		$shuffled = null;
		foreach ( $existing as $key => $other ) {
			$other = self::words( $other );
			if ( implode( '', $other ) === $joined ) {
				return $key;
			}
			if ( null === $shuffled && self::sorted( $other ) === $sorted ) {
				$shuffled = $key;
			}
		}
		return $shuffled;
	}

	/**
	 * Comparable words. "+" and "#" stay, so C, C++, and C# differ. A dot only stays inside a number,
	 * so "Node.js" is "nodejs" while version 1.1 is not version 11.
	 *
	 * @return string[]
	 */
	private static function words( string $name ): array {
		$s = mb_strtolower( remove_accents( self::plain( $name ) ) );
		$s = preg_replace( '/(?<!\d)\.|\.(?!\d)/', '', $s ) ?? $s;
		preg_match_all( '/[\p{L}\p{M}\p{N}+][\p{L}\p{M}\p{N}+#.]*/u', $s, $m );
		return $m[0];
	}

	private static function sorted( array $words ): array {
		sort( $words, SORT_STRING );
		return $words;
	}

	/** "Laravel v11" => "Laravel". A name that is only a number stays. */
	private static function without_version( string $name ): string {
		return preg_replace( '/[\s-]+(?:v|ver|versi|version)?\.?\s*\d+(?:\.\d+)*(?:\.x)?$/iu', '', $name ) ?: $name;
	}
}

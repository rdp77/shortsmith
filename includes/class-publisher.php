<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Creates posts (ID and/or EN), links them, and assigns publish slots. */
class Publisher {
	private const NO_SLOT = 'There is no free publish slot in the next 60 days. Raise the number of articles per day in Settings.';

	/**
	 * Publish articles from one video for every language in $articles (lang => article).
	 *
	 * @return array{status:string,posts:array<string,int>,publish_at:?string,warnings:string[]}
	 * @throws \RuntimeException Before any post is created, if a Polylang language does not match.
	 */
	public function publish( array $video, array $articles, bool $force_draft ): array {
		if ( ! $articles ) {
			throw new \RuntimeException( 'There are no articles to publish.' );
		}
		$s = Settings::all();
		$draft = $force_draft || 'draft' === $s['publish_mode'];
		[ $post_status, $when ] = $draft ? [ 'draft', null ] : $this->slot();

		$r = $this->create( $video, $articles, [], $post_status, $when );
		if ( ! $draft && 'draft' === $post_status ) {
			$r['warnings'][] = self::NO_SLOT;
			Logger::warning( 'no_publish_slot', 'The article was saved as a draft. ' . self::NO_SLOT, (string) $video['video_id'], [ 'post_ids' => $r['posts'] ] );
		}
		return [
			'status'     => 'publish' === $post_status ? 'published' : ( 'future' === $post_status ? 'scheduled' : 'drafted' ),
			'posts'      => $r['posts'],
			'publish_at' => $when ? $when->format( 'Y-m-d H:i:s' ) : null,
			'warnings'   => $r['warnings'],
		];
	}

	/**
	 * Fill in missing languages for a video that already has articles. Status follows the source article
	 * (published, scheduled, or draft), unless $force_draft.
	 *
	 * @param array<string,int> $existing    language => existing post ID.
	 * @param int               $source_post The post the new articles were translated from. They get its categories.
	 * @return array{posts:array<string,int>,new:array<string,int>,status:string,warnings:string[]}
	 */
	public function publish_missing( array $video, array $articles, array $existing, bool $force_draft, int $source_post ): array {
		if ( ! $articles || ! $existing ) {
			throw new \RuntimeException( 'There is no new article or no source article.' );
		}
		$st = get_post_status( $source_post );

		$post_status = 'draft';
		$when        = null;
		if ( ! $force_draft ) {
			if ( 'publish' === $st ) {
				[ $post_status, $when ] = [ 'publish', null ];
			} elseif ( 'future' === $st ) {
				$dt = get_post_datetime( $source_post );
				if ( $dt ) {
					[ $post_status, $when ] = [ 'future', $dt ];
				}
			}
		}

		$r = $this->create( $video, $articles, $existing, $post_status, $when, $source_post );
		return [ 'posts' => $r['posts'], 'new' => $r['new'], 'status' => $post_status, 'warnings' => $r['warnings'] ];
	}

	/**
	 * @param array<string,array> $articles lang => new article.
	 * @param array<string,int>   $existing lang => existing post ID (to link).
	 * @return array{posts:array<string,int>,new:array<string,int>,warnings:string[]}
	 */
	private function create( array $video, array $articles, array $existing, string $post_status, ?\DateTimeImmutable $when, int $source_post = 0 ): array {
		$s   = Settings::all();
		$vid = (string) $video['video_id'];
		$pll = Polylang_Bridge::active();

		// Language code per key. With Polylang: matched to existing languages BEFORE any post is created.
		$keys  = array_values( array_unique( array_merge( array_keys( $articles ), array_keys( $existing ) ) ) );
		$codes = [];
		if ( $pll ) {
			$codes = Polylang_Bridge::map( array_combine( $keys, array_map( static fn( $k ) => [ Languages::configured_code( $k ), $k ], $keys ) ) );
		} else {
			foreach ( $keys as $k ) {
				$codes[ $k ] = Languages::configured_code( $k );
			}
		}

		$warnings = [];
		$new      = [];

		// With Polylang one article decides the categories, and the other languages get their translations.
		$source_cats = $source_post ? array_slice( array_keys( Terms::of_post( $source_post, 'category' ) ), 0, Terms::MAX['category'] ) : null;
		$asked       = count( $source_cats ?? [] );
		$source_code = $codes[ array_search( $source_post, $existing, true ) ] ?? '';

		foreach ( $articles as $key => $art ) {
			$thumb = empty( $s['featured_image'] ) ? 0 : Featured_Image::create( $vid, (string) $art['title'], (string) ( $art['focus_keyword'] ?? '' ), $codes[ $key ] );

			$names = $art['categories'] ?? []; // Missing in drafts written before v0.20.
			if ( $pll && null !== $source_cats ) {
				$cats = Terms::translate( $source_cats, $names, $source_code, $codes[ $key ], $asked );
			} else {
				$cats        = Terms::resolve( 'category', $names, $pll ? $codes[ $key ] : '' );
				$source_cats = $cats;
				$source_code = $codes[ $key ];
				$asked       = count( $names );
			}

			[ $post_id, $warn ] = $this->insert_post( $vid, $art, $codes[ $key ], $key, $post_status, $when, $thumb, $pll, $cats );
			$new[ $key ]        = $post_id;
			$warnings           = array_merge( $warnings, $warn );
		}

		$all = $existing + $new;

		// Cross-language links: meta for manual hreflang, and Polylang translations.
		if ( count( $all ) > 1 ) {
			$alts = [];
			foreach ( $all as $k => $pid ) {
				$alts[ $codes[ $k ] ] = (int) $pid;
			}
			foreach ( $all as $pid ) {
				update_post_meta( (int) $pid, '_shortsmith_alts', wp_json_encode( $alts ) );
			}
			if ( $pll ) {
				$err = Polylang_Bridge::link( $alts );
				if ( '' !== $err ) {
					$warnings[] = $err;
				}
			}
		}

		if ( $warnings ) {
			Logger::error( 'polylang_warning', 'The articles were created, but the Polylang integration has problems: ' . implode( ' | ', $warnings ) . ' Use "Fix language of existing articles" in Settings > Schedule and publishing.', $vid, [ 'post_ids' => $all ] );
		}

		return [ 'posts' => $all, 'new' => $new, 'warnings' => $warnings ];
	}

	/**
	 * @param int[] $cats Category IDs. Empty = the default category from the settings.
	 * @return array{0:int,1:string[]} [post id, warnings]
	 */
	private function insert_post( string $vid, array $art, string $lang_code, string $lang_key, string $status, ?\DateTimeImmutable $when, int $thumb, bool $pll, array $cats ): array {
		$s    = Settings::all();
		$own  = array_filter( array_map( 'trim', explode( ',', (string) $s['default_tags'] ) ) );
		$tags = array_values( Terms::resolve( 'post_tag', array_merge( $own, $art['tags'] ), $pll ? $lang_code : '', count( $own ) ) );
		$warn = [];

		if ( ! $cats ) {
			$cats = array_filter( [ $pll ? Polylang_Bridge::category( (int) $s['category_id'], $lang_code ) : (int) $s['category_id'] ] );
		}
		$cats = array_values( $cats );

		$args = [
			'post_type'   => 'post',
			'post_status' => $status,
			'post_author' => get_current_user_id() ?: self::default_author(),
			'post_name'   => sanitize_title( '' !== $art['slug'] ? $art['slug'] : $art['title'] ),
		] + $this->fields( $vid, $art, $lang_code, $lang_key, $tags );

		// Without Polylang: set category and tags directly. With Polylang: assigned after the language is set.
		if ( ! $pll ) {
			$args['tags_input']    = $tags;
			$args['post_category'] = $cats;
		}
		if ( 'future' === $status && $when ) {
			$args += self::date_fields( $when );
		}

		$post_id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) ) {
			throw new \RuntimeException( 'Could not create the post: ' . $post_id->get_error_message() );
		}
		$post_id = (int) $post_id;

		if ( $pll ) {
			// Language first, then taxonomies, so terms follow the post language.
			$err = Polylang_Bridge::assign( $post_id, $lang_code );
			if ( '' !== $err ) {
				$warn[] = $err;
			}
			if ( $cats ) {
				wp_set_post_categories( $post_id, $cats );
			}
			if ( $tags ) {
				wp_set_object_terms( $post_id, $tags, 'post_tag' );
			}
		}

		if ( $thumb > 0 ) {
			set_post_thumbnail( $post_id, $thumb );
		}
		return [ $post_id, $warn ];
	}

	/** Cron has no logged-in user, which would leave the article without an author: use the first administrator. */
	private static function default_author(): int {
		$ids = get_users( [ 'role' => 'administrator', 'orderby' => 'ID', 'number' => 1, 'fields' => 'ID' ] );
		return (int) ( $ids[0] ?? 0 );
	}

	/** Record the model used on the post (called by Pipeline after publish). */
	public static function stamp_model( int $post_id, string $model ): void {
		update_post_meta( $post_id, '_shortsmith_model', $model );
	}

	/**
	 * Rewrite existing posts in place (refresh with a newer prompt). Slug, status, date, category, tags,
	 * and translation links stay as they are, so URLs and rankings are kept.
	 *
	 * @param array<string,array> $articles lang => new article.
	 * @param array<string,int>   $posts    lang => existing post ID.
	 * @return array<string,int> lang => updated post ID.
	 */
	public function update_posts( array $video, array $articles, array $posts ): array {
		$vid     = (string) $video['video_id'];
		$updated = [];
		foreach ( $articles as $key => $art ) {
			$pid = (int) ( $posts[ $key ] ?? 0 );
			if ( $pid <= 0 || ! get_post( $pid ) ) {
				continue;
			}
			$code = (string) get_post_meta( $pid, '_shortsmith_lang', true ) ?: Languages::configured_code( (string) $key );
			$res  = Manual_Edits::overwrite( wp_slash( [ 'ID' => $pid ] + $this->fields( $vid, $art, $code, (string) $key, array_keys( Terms::of_post( $pid, 'post_tag' ) ) ) ) );
			if ( is_wp_error( $res ) ) {
				throw new \RuntimeException( "Could not update post #{$pid}: " . $res->get_error_message() );
			}
			if ( ! empty( Settings::get( 'featured_image' ) ) ) {
				Featured_Image::refresh( $pid, $vid, (string) $art['title'], (string) ( $art['focus_keyword'] ?? '' ), $code );
			}
			$updated[ $key ] = $pid;
		}
		return $updated;
	}

	/** @return array<string,int> The articles that exist and are not in the trash (lang => post ID). */
	public static function live( array $posts ): array {
		return array_filter( $posts, static fn( $pid ) => ! in_array( get_post_status( (int) $pid ), [ false, 'trash' ], true ) );
	}

	/** @return array<string,int> The articles that still wait as a draft (lang => post ID). */
	public static function drafts( array $posts ): array {
		return array_filter( $posts, static fn( $pid ) => in_array( get_post_status( (int) $pid ), [ 'draft', 'pending' ], true ) );
	}

	/**
	 * Publish drafts by hand, now or at the next free slot. Post_Sync updates the video status.
	 *
	 * @param array<string,int> $drafts lang => post ID.
	 * @return \DateTimeImmutable Publish time.
	 * @throws \RuntimeException When there is no free slot or a post cannot be saved.
	 */
	public function release( array $drafts, bool $schedule ): \DateTimeImmutable {
		[ $status, $when ] = $schedule ? $this->slot( true ) : [ 'publish', new \DateTimeImmutable( 'now', wp_timezone() ) ];
		if ( ! $when ) {
			throw new \RuntimeException( self::NO_SLOT );
		}
		foreach ( $drafts as $pid ) {
			$args = [ 'ID' => (int) $pid, 'post_status' => $status ];
			// A draft that was scheduled before keeps its future date, and WordPress would schedule it again. A past date stays, so URLs with a date do not change.
			if ( $schedule || strtotime( get_post_field( 'post_date_gmt', $pid ) . ' UTC' ) > time() ) {
				$args += self::date_fields( $when );
			}
			$res = wp_update_post( $args, true );
			if ( is_wp_error( $res ) ) {
				throw new \RuntimeException( "Could not update post #{$pid}: " . $res->get_error_message() );
			}
		}
		return $when;
	}

	private static function date_fields( \DateTimeImmutable $when ): array {
		return [
			'post_date'     => $when->format( 'Y-m-d H:i:s' ),
			'post_date_gmt' => $when->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			'edit_date'     => true,
		];
	}

	/** Post fields shared by insert and refresh: title, excerpt, content, and meta (incl. Yoast / Rank Math SEO meta). $tags are tag IDs. */
	private function fields( string $vid, array $art, string $lang_code, string $lang_key, array $tags ): array {
		$meta_desc = sanitize_text_field( Plain_Article::excerpt( (string) $art['meta_description'], 160 ) );
		$keyword   = sanitize_text_field( (string) ( $art['focus_keyword'] ?? '' ) );

		$meta = [
			'_shortsmith_video_id'       => $vid,
			'_shortsmith_lang'           => $lang_code,
			'_shortsmith_model'          => '',
			'_shortsmith_prompt_version' => Prompt::VERSION,
			// Written even when the SEO plugin is inactive: harmless, and ready if it is activated later.
			'_yoast_wpseo_metadesc'      => $meta_desc,
			'rank_math_description'      => $meta_desc,
		];
		if ( '' !== $keyword ) {
			$meta += [
				'_shortsmith_focus_keyword' => $keyword,
				'_yoast_wpseo_focuskw'      => $keyword,
				'rank_math_focus_keyword'   => $keyword,
			];
		}

		return [
			'post_title'   => sanitize_text_field( $art['title'] ),
			'post_excerpt' => $meta_desc,
			'post_content' => $this->compose( $art, $vid, $lang_key, ! empty( Settings::get( 'ai_label' ) ), $this->related( $vid, $lang_code, $tags ) ),
			'meta_input'   => $meta,
		];
	}

	/**
	 * Internal links: up to 3 published Shortsmith posts in the same language, preferring shared tags,
	 * then the latest ones.
	 *
	 * @param int[] $tags Tag IDs.
	 * @return int[]
	 */
	private function related( string $vid, string $lang_code, array $tags ): array {
		$base = [
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 3,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'lang'           => '', // Polylang: no automatic language filter, the meta below decides.
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery
				[ 'key' => '_shortsmith_lang', 'value' => $lang_code ],
				[ 'key' => '_shortsmith_video_id', 'value' => $vid, 'compare' => '!=' ],
			],
		];
		$ids = $tags ? get_posts( $base + [ 'tag__in' => $tags ] ) : [];
		if ( count( $ids ) < 3 ) {
			$ids = array_merge( $ids, get_posts( [ 'post__not_in' => $ids ] + $base ) );
		}
		return array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, 3 );
	}

	/** @param int[] $related Post IDs for the "related articles" section. */
	public function compose( array $art, string $vid, string $lang_key, bool $ai_label, array $related = [] ): string {
		$html  = '' !== trim( (string) $art['summary'] ) ? '<p>' . esc_html( $art['summary'] ) . "</p>\n" : '';
		$html .= '[shortsmith_video id="' . esc_attr( $vid ) . '" lang="' . esc_attr( $lang_key ) . '"]' . "\n";
		$html .= wp_kses_post( $art['content_html'] ) . "\n";

		if ( $art['faq'] ) {
			$html .= '<section class="shortsmith-faq"><h2>' . esc_html( Languages::label( $lang_key, 'faq' ) ) . "</h2>\n";
			foreach ( $art['faq'] as $f ) {
				$html .= '<h3>' . esc_html( $f['q'] ) . '</h3><p>' . esc_html( $f['a'] ) . "</p>\n";
			}
			$html .= "</section>\n";
		}

		if ( $related ) {
			$html .= '<section class="shortsmith-related"><h2>' . esc_html( Languages::label( $lang_key, 'related' ) ) . "</h2>\n<ul>\n";
			foreach ( $related as $pid ) {
				$html .= '<li><a href="' . esc_url( get_permalink( $pid ) ) . '">' . esc_html( get_the_title( $pid ) ) . "</a></li>\n";
			}
			$html .= "</ul></section>\n";
		}

		if ( $ai_label ) {
			$link  = '<a href="' . esc_url( Youtube::shorts_url( $vid ) ) . '" rel="noopener">' . esc_html( Languages::label( $lang_key, 'video' ) ) . '</a>';
			$html .= '<p class="shortsmith-ai-note"><em>' . Languages::ai_note( $lang_key, $link ) . "</em></p>\n";
		}
		return $html;
	}

	/**
	 * The FAQ of an article as it is on the site now, with the changes made by hand. Reads the section written by
	 * compose(). Pure function.
	 *
	 * @return array<int,array{q:string,a:string}>
	 */
	public static function read_faq( string $html ): array {
		if ( ! preg_match( '#<section class="shortsmith-faq">(.*?)</section>#s', $html, $section ) ) {
			return [];
		}
		preg_match_all( '#<h3[^>]*>(.*?)</h3>(.*?)(?=<h3[\s>]|$)#s', $section[1], $items, PREG_SET_ORDER );
		$text = static fn( string $s ) => trim( preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( str_replace( '</p>', '</p> ', $s ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ?? $s );
		return array_map( static fn( $m ) => [ 'q' => $text( $m[1] ), 'a' => $text( $m[2] ) ], $items );
	}

	/**
	 * Decide the publish status and time. Max N videos per day; the overflow is scheduled for following days.
	 *
	 * @param bool $later Never "publish now": without a delay, the first slot is tomorrow.
	 * @return array{0:string,1:?\DateTimeImmutable} [post_status, time]
	 */
	public function slot( bool $later = false ): array {
		global $wpdb;
		$s        = Settings::all();
		$table    = Db::table( 'videos' );
		$per_day  = max( 1, (int) $s['publish_per_day'] );
		$delay    = max( 0, (int) $s['publish_delay_hours'] );
		$now      = new \DateTimeImmutable( 'now', wp_timezone() );
		$earliest = $now->modify( "+{$delay} hours" );
		$day      = $earliest->setTime( 0, 0, 0 );

		// One query for the whole 60-day window (previously one COUNT per day).
		$counts = [];
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DATE(publish_at) AS d, COUNT(*) AS c FROM {$table} WHERE publish_at >= %s AND publish_at < %s GROUP BY DATE(publish_at)", $day->format( 'Y-m-d H:i:s' ), $day->modify( '+60 days' )->format( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			$counts[ $r['d'] ] = (int) $r['c'];
		}

		for ( $i = 0; $i < 60; $i++, $day = $day->modify( '+1 day' ) ) {
			if ( 0 === $i && 0 === $delay && $later ) {
				continue;
			}
			$count = $counts[ $day->format( 'Y-m-d' ) ] ?? 0;

			if ( $count < $per_day ) {
				if ( 0 === $i ) {
					return 0 === $delay ? [ 'publish', $now ] : [ 'future', $earliest ];
				}
				return [ 'future', $day->setTime( 9, 0, 0 )->modify( '+' . ( $count * self::slot_minutes( $per_day ) ) . ' minutes' ) ];
			}
		}
		return [ 'draft', null ];
	}

	/** Minutes between scheduled articles: 3 hours, or less when more must fit between 09:00 and 23:00. Pure function. */
	public static function slot_minutes( int $per_day ): int {
		return min( 180, intdiv( 14 * 60, max( 1, $per_day ) ) );
	}
}

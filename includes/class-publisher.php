<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Membuat post (ID dan/atau EN), menghubungkannya, dan mengatur slot terbit. */
class Publisher {

	/**
	 * Terbitkan artikel dari satu video untuk semua bahasa di $articles (lang => artikel).
	 *
	 * @return array{status:string,posts:array<string,int>,publish_at:?string,warnings:string[]}
	 * @throws \RuntimeException Sebelum post dibuat, jika bahasa Polylang tidak cocok.
	 */
	public function publish( array $video, array $articles, bool $force_draft ): array {
		if ( ! $articles ) {
			throw new \RuntimeException( 'Tidak ada artikel untuk diterbitkan.' );
		}
		$s = Settings::all();
		[ $post_status, $when ] = ( $force_draft || 'draft' === $s['publish_mode'] ) ? [ 'draft', null ] : $this->slot();

		$r = $this->create( $video, $articles, [], $post_status, $when );
		return [
			'status'     => 'publish' === $post_status ? 'published' : ( 'future' === $post_status ? 'scheduled' : 'drafted' ),
			'posts'      => $r['posts'],
			'publish_at' => $when ? $when->format( 'Y-m-d H:i:s' ) : null,
			'warnings'   => $r['warnings'],
		];
	}

	/**
	 * Lengkapi bahasa yang belum ada untuk video yang sudah punya artikel. Status mengikuti artikel sumber
	 * (terbit, terjadwal, atau draft), kecuali $force_draft.
	 *
	 * @param array<string,int> $existing bahasa => ID post yang sudah ada.
	 * @return array{posts:array<string,int>,new:array<string,int>,status:string,warnings:string[]}
	 */
	public function publish_missing( array $video, array $articles, array $existing, bool $force_draft ): array {
		if ( ! $articles || ! $existing ) {
			throw new \RuntimeException( 'Tidak ada artikel baru atau artikel sumber.' );
		}
		$src = (int) reset( $existing );
		$st  = get_post_status( $src );

		$post_status = 'draft';
		$when        = null;
		if ( ! $force_draft ) {
			if ( 'publish' === $st ) {
				[ $post_status, $when ] = [ 'publish', null ];
			} elseif ( 'future' === $st ) {
				$dt = get_post_datetime( $src );
				if ( $dt ) {
					[ $post_status, $when ] = [ 'future', $dt ];
				}
			}
		}

		$r = $this->create( $video, $articles, $existing, $post_status, $when );
		return [ 'posts' => $r['posts'], 'new' => $r['new'], 'status' => $post_status, 'warnings' => $r['warnings'] ];
	}

	/**
	 * @param array<string,array> $articles lang => artikel baru.
	 * @param array<string,int>   $existing lang => ID post yang sudah ada (untuk dihubungkan).
	 * @return array{posts:array<string,int>,new:array<string,int>,warnings:string[]}
	 */
	private function create( array $video, array $articles, array $existing, string $post_status, ?\DateTimeImmutable $when ): array {
		$s   = Settings::all();
		$vid = (string) $video['video_id'];
		$pll = Polylang_Bridge::active();

		// Kode bahasa per kunci. Dengan Polylang: dicocokkan ke bahasa yang ada SEBELUM post apa pun dibuat.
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
		$shared   = null;
		if ( $existing && ! ( $pll && Polylang_Bridge::media_translated() ) ) {
			$shared = (int) get_post_thumbnail_id( (int) reset( $existing ) ) ?: null;
		}

		foreach ( $articles as $key => $art ) {
			$thumb = 0;
			if ( ! empty( $s['featured_image'] ) ) {
				if ( $pll && Polylang_Bridge::media_translated() ) {
					$thumb = $this->sideload_thumbnail( $vid, $art['title'] );
					if ( $thumb > 0 ) {
						pll_set_post_language( $thumb, $codes[ $key ] );
					}
				} else {
					$shared = $shared ?? $this->sideload_thumbnail( $vid, $art['title'] );
					$thumb  = (int) $shared;
				}
			}

			[ $post_id, $warn ] = $this->insert_post( $vid, $art, $codes[ $key ], $key, $post_status, $when, $thumb, $pll );
			$new[ $key ]        = $post_id;
			$warnings           = array_merge( $warnings, $warn );
		}

		$all = $existing + $new;

		// Hubungan antarbahasa: meta untuk hreflang manual, dan terjemahan Polylang.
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
			Notifier::error( 'polylang_warning', 'Artikel dibuat tetapi integrasi Polylang bermasalah: ' . implode( ' | ', $warnings ) . ' Gunakan "Perbaiki bahasa artikel" di Pengaturan > Jadwal dan penerbitan.', [ 'post_ids' => $all ], $vid );
		}

		return [ 'posts' => $all, 'new' => $new, 'warnings' => $warnings ];
	}

	/** @return array{0:int,1:string[]} [post id, peringatan] */
	private function insert_post( string $vid, array $art, string $lang_code, string $lang_key, string $status, ?\DateTimeImmutable $when, int $thumb, bool $pll ): array {
		$s    = Settings::all();
		$tags = array_merge( $art['tags'], array_filter( array_map( 'trim', explode( ',', (string) $s['default_tags'] ) ) ) );
		$warn = [];

		$args = [
			'post_type'    => 'post',
			'post_status'  => $status,
			'post_title'   => sanitize_text_field( $art['title'] ),
			'post_name'    => sanitize_title( '' !== $art['slug'] ? $art['slug'] : $art['title'] ),
			'post_excerpt' => sanitize_text_field( mb_substr( $art['meta_description'], 0, 160 ) ),
			'post_content' => $this->compose( $art, $vid, $lang_key, ! empty( $s['ai_label'] ) ),
			'meta_input'   => [
				'_shortsmith_video_id'       => $vid,
				'_shortsmith_lang'           => $lang_code,
				'_shortsmith_faq'            => wp_json_encode( $art['faq'], JSON_UNESCAPED_UNICODE ),
				'_shortsmith_model'          => '',
				'_shortsmith_prompt_version' => Prompt::VERSION,
			],
		];

		// Tanpa Polylang: kategori dan tag langsung. Dengan Polylang: dipasang setelah bahasa diatur.
		if ( ! $pll ) {
			$args['tags_input'] = array_map( 'sanitize_text_field', $tags );
			if ( (int) $s['category_id'] > 0 ) {
				$args['post_category'] = [ (int) $s['category_id'] ];
			}
		}
		if ( 'future' === $status && $when ) {
			$args['post_date']     = $when->format( 'Y-m-d H:i:s' );
			$args['post_date_gmt'] = $when->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			$args['edit_date']     = true;
		}

		$post_id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) ) {
			throw new \RuntimeException( 'Gagal membuat post: ' . $post_id->get_error_message() );
		}
		$post_id = (int) $post_id;

		if ( $pll ) {
			// Bahasa lebih dulu, baru taksonomi, supaya term mengikuti bahasa post.
			$err = Polylang_Bridge::assign( $post_id, $lang_code );
			if ( '' !== $err ) {
				$warn[] = $err;
			}
			$cat = Polylang_Bridge::category( (int) $s['category_id'], $lang_code );
			if ( $cat > 0 ) {
				wp_set_post_categories( $post_id, [ $cat ] );
			}
			$tag_ids = Polylang_Bridge::tag_ids( $tags, $lang_code );
			if ( $tag_ids ) {
				wp_set_object_terms( $post_id, $tag_ids, 'post_tag' );
			}
		}

		if ( $thumb > 0 ) {
			set_post_thumbnail( $post_id, $thumb );
		}
		return [ $post_id, $warn ];
	}

	/** Catat model yang dipakai pada post (dipanggil Pipeline setelah publish). */
	public static function stamp_model( int $post_id, string $model ): void {
		update_post_meta( $post_id, '_shortsmith_model', $model );
	}

	public function compose( array $art, string $vid, string $lang_key, bool $ai_label ): string {
		$html  = '' !== trim( (string) $art['summary'] ) ? '<p>' . esc_html( $art['summary'] ) . "</p>\n" : '';
		$html .= '[shortsmith_video id="' . esc_attr( $vid ) . '"]' . "\n";
		$html .= wp_kses_post( $art['content_html'] ) . "\n";

		if ( $art['faq'] ) {
			$html .= '<section class="shortsmith-faq"><h2>' . esc_html( Languages::faq_heading( $lang_key ) ) . "</h2>\n";
			foreach ( $art['faq'] as $f ) {
				$html .= '<h3>' . esc_html( $f['q'] ) . '</h3><p>' . esc_html( $f['a'] ) . "</p>\n";
			}
			$html .= "</section>\n";
		}

		if ( $ai_label ) {
			$link  = '<a href="' . esc_url( Youtube::shorts_url( $vid ) ) . '" rel="noopener">' . esc_html( Languages::video_word( $lang_key ) ) . '</a>';
			$html .= '<p class="shortsmith-ai-note"><em>' . Languages::ai_note( $lang_key, $link ) . "</em></p>\n";
		}
		return $html;
	}

	/**
	 * Tentukan status dan waktu terbit. Maks N video per hari; kelebihannya dijadwalkan ke hari berikutnya.
	 *
	 * @return array{0:string,1:?\DateTimeImmutable} [post_status, waktu]
	 */
	public function slot(): array {
		global $wpdb;
		$s        = Settings::all();
		$table    = Db::table( 'videos' );
		$per_day  = max( 1, (int) $s['publish_per_day'] );
		$delay    = max( 0, (int) $s['publish_delay_hours'] );
		$now      = new \DateTimeImmutable( 'now', wp_timezone() );
		$earliest = $now->modify( "+{$delay} hours" );
		$day      = $earliest->setTime( 0, 0, 0 );

		// Satu query untuk seluruh jendela 60 hari (dulu satu COUNT per hari).
		$counts = [];
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DATE(publish_at) AS d, COUNT(*) AS c FROM {$table} WHERE publish_at >= %s AND publish_at < %s GROUP BY DATE(publish_at)", $day->format( 'Y-m-d H:i:s' ), $day->modify( '+60 days' )->format( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			$counts[ $r['d'] ] = (int) $r['c'];
		}

		for ( $i = 0; $i < 60; $i++ ) {
			$count = $counts[ $day->format( 'Y-m-d' ) ] ?? 0;

			if ( $count < $per_day ) {
				if ( 0 === $i ) {
					return 0 === $delay ? [ 'publish', $now ] : [ 'future', $earliest ];
				}
				return [ 'future', $day->setTime( 9, 0, 0 )->modify( '+' . ( $count * 3 ) . ' hours' ) ];
			}
			$day = $day->modify( '+1 day' );
		}
		return [ 'draft', null ];
	}

	/** Unduh thumbnail ke media library (bukan hotlink). Kegagalan tidak menghentikan penerbitan. */
	private function sideload_thumbnail( string $vid, string $alt ): int {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		foreach ( [ 'maxresdefault', 'hqdefault' ] as $name ) {
			$url  = "https://i.ytimg.com/vi/{$vid}/{$name}.jpg";
			$head = wp_remote_head( $url, [ 'timeout' => 10 ] );
			if ( is_wp_error( $head ) || 200 !== (int) wp_remote_retrieve_response_code( $head ) ) {
				continue;
			}
			$id = media_sideload_image( $url, 0, $alt, 'id' );
			if ( ! is_wp_error( $id ) ) {
				update_post_meta( (int) $id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
				return (int) $id;
			}
		}
		Logger::warning( 'thumbnail_failed', 'Thumbnail tidak bisa diunduh, artikel terbit tanpa featured image.', $vid );
		return 0;
	}
}

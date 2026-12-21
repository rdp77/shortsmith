<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Main flow: discover new videos, filter Shorts, fetch the transcript (Supadata, stored),
 * detect duplicates, build the article (with AI or straight from the transcript), quality gate, publish.
 */
class Pipeline {
	private Duplicate_Detector $dups;
	private Publisher $publisher;

	public function __construct() {
		$this->dups      = new Duplicate_Detector();
		$this->publisher = new Publisher();
	}

	/**
	 * @param bool      $dry   Generate and store the result without creating posts.
	 * @param string    $only  A specific video ID (processed directly from the video list). Empty = normal run.
	 * @param bool|null $use_ai true = force AI, false = no AI, null = follow settings.
	 * @return array<string,int> stats per status.
	 */
	public function run( bool $dry = false, string $only = '', ?bool $use_ai = null ): array {
		if ( '' === $only ) {
			update_option( 'shortsmith_last_attempt', time(), false ); // Proof the cron fired, whether or not it succeeds.
		}

		[ $stats, $ok ] = $this->locked(
			'run',
			$dry,
			$only,
			function ( array &$stats ) use ( $dry, $only, $use_ai ): bool {
				$this->recover_stuck();
				$ai_now = $use_ai ?? ! empty( Settings::get( 'ai_enabled' ) );
				Logger::info( 'run_start', ( $dry ? 'Dry-run' : 'Run' ) . ( $only ? " untuk video {$only}" : '' ) . ( $ai_now ? ' (dengan AI)' : ' (tanpa AI)' ) . ' dimulai.' );

				$ok = true;
				if ( '' === $only ) {
					Progress::merge( [ 'message' => 'Mengambil feed YouTube dan mendeteksi video baru...' ] );
					$ok = $this->discover();
				}

				$queue = $this->queue( $only );
				Progress::merge( [ 'total' => count( $queue ), 'message' => $queue ? 'Memproses antrean...' : 'Tidak ada video untuk diproses.' ] );

				foreach ( $queue as $i => $row ) {
					Lock::touch();
					Progress::merge( [ 'processed' => $i, 'message' => 'Memproses: ' . ( $row['title'] ?: $row['video_id'] ) ] );
					$status           = $this->process( $row, $dry, $use_ai );
					$stats[ $status ] = ( $stats[ $status ] ?? 0 ) + 1;
					Progress::merge( [ 'processed' => $i + 1, 'stats' => $stats ] );
				}

				if ( '' === $only ) {
					$this->watch();
					$this->summary( $stats, $dry );
				}

				Logger::info( 'run_end', 'Run selesai.', '', $stats );
				return $ok;
			}
		);

		if ( $ok && '' === $only ) {
			update_option( 'shortsmith_last_run', time(), false );
			$this->heartbeat();
		}
		return $stats;
	}

	/**
	 * Run $work under the run lock, with the same progress and crash handling for run and complete languages.
	 *
	 * @param string                        $kind run | complete (used in the log event name).
	 * @param callable(array &$stats): bool $work Returns false when unsuccessful.
	 * @return array{0:array<string,int>,1:bool} [stats, success]
	 */
	private function locked( string $kind, bool $dry, string $only, callable $work ): array {
		$stats = [];
		if ( ! Lock::acquire() ) {
			Logger::info( 'run_locked', 'Dilewati karena run lain masih berjalan.', $only, [ 'kind' => $kind ] );
			return [ $stats, false ];
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		Progress::start( $dry, $only );

		$ok = false;
		try {
			$ok = $work( $stats );
		} catch ( \Throwable $e ) {
			$label = 'complete' === $kind ? 'Melengkapi bahasa' : 'Run';
			Notifier::error( "{$kind}_crashed", "{$label} berhenti karena error tak terduga: " . $e->getMessage(), Logger::exception_context( $e, [ 'stats' => $stats ] ), $only );
		} finally {
			Lock::release();
			Progress::finish( $stats, $ok );
		}
		return [ $stats, $ok ];
	}

	/**
	 * A "processing" row right after acquiring the lock is left over from a process that died midway (timeout, fatal error).
	 * Without this the video is stuck forever: the queue and admin buttons never pick up the processing status.
	 */
	private function recover_stuck(): void {
		global $wpdb;
		$t   = Db::table( 'videos' );
		$ids = (array) $wpdb->get_col( "SELECT video_id FROM {$t} WHERE status = 'processing'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $ids ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'failed', error = %s, updated_at = %s WHERE status = 'processing'", 'Proses sebelumnya terhenti di tengah jalan (timeout atau fatal error PHP). Dicoba ulang otomatis.', Db::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		Notifier::error( 'stuck_recovered', count( $ids ) . ' video tertahan di status processing karena run sebelumnya mati, dikembalikan ke failed agar dicoba ulang. Periksa error_log PHP server untuk penyebabnya.', [ 'video_ids' => $ids ] );
	}

	/** Find new videos in the RSS feed, store them as pending rows (Shorts) or skipped (not Shorts). */
	private function discover(): bool {
		global $wpdb;
		$s = Settings::all();

		if ( '' === $s['channel_id'] || '' === $s['youtube_api_key'] ) {
			Notifier::error( 'config_missing', 'Channel ID atau YouTube API key belum diisi di pengaturan.' );
			return false;
		}

		try {
			$feed = Youtube::fetch_feed( (string) $s['channel_id'] );
		} catch ( \Throwable $e ) {
			Notifier::error( 'feed_failed', 'RSS YouTube gagal diambil: ' . $e->getMessage(), Logger::exception_context( $e, [ 'channel_id' => $s['channel_id'] ] ) );
			return false;
		}

		$fresh = $this->dups->unseen( array_column( $feed, 'video_id' ) );
		$new   = array_values( array_filter( $feed, fn( $v ) => in_array( $v['video_id'], $fresh, true ) ) );
		if ( ! $new ) {
			Logger::info( 'no_new_videos', 'Tidak ada video baru di feed.' );
			return true;
		}

		try {
			$details = Youtube::fetch_details( array_column( $new, 'video_id' ), (string) $s['youtube_api_key'] );
		} catch ( \Throwable $e ) {
			Notifier::error( 'youtube_api_failed', 'YouTube Data API gagal: ' . $e->getMessage(), Logger::exception_context( $e, [ 'video_ids' => array_column( $new, 'video_id' ) ] ) );
			return false;
		}

		foreach ( $new as $v ) {
			$id  = $v['video_id'];
			$det = $details[ $id ] ?? null;
			if ( ! $det ) {
				Logger::warning( 'details_missing', 'Detail video tidak tersedia (private atau dihapus), dilewati.', $id );
				continue;
			}

			$is_short = $det['duration'] > 0 && $det['duration'] <= Youtube::SHORTS_MAX_SECONDS;
			$title    = '' !== $det['title'] ? $det['title'] : $v['title'];

			$saved = $wpdb->insert(
				Db::table( 'videos' ),
				[
					'video_id'          => $id,
					'title'             => $title,
					'published_at'      => $v['published'],
					'duration_seconds'  => $det['duration'],
					'status'            => $is_short ? 'pending' : 'skipped',
					'error'             => $is_short ? null : "Bukan Shorts (durasi {$det['duration']} detik).",
					'remote_title_hash' => sha1( $title ),
					'created_at'        => Db::now(),
					'updated_at'        => Db::now(),
				]
			);
			if ( false === $saved ) {
				Logger::error( 'video_insert_failed', 'Video baru gagal disimpan ke database, akan dicoba lagi di run berikutnya.', $id, [ 'db_error' => $wpdb->last_error, 'title' => $title ] );
				continue;
			}
			Logger::info( $is_short ? 'video_found' : 'video_skipped', $is_short ? 'Shorts baru ditemukan.' : "Dilewati: durasi {$det['duration']} detik.", $id );
		}
		return true;
	}

	private function queue( string $only ): array {
		global $wpdb;
		$t = Db::table( 'videos' );

		if ( '' !== $only ) {
			return array_filter( [ $this->row( $only ) ] );
		}

		$limit = max( 1, (int) Settings::get( 'max_videos_per_run' ) );
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'pending' OR ( status = 'failed' AND attempts < 3 ) ORDER BY published_at ASC, id ASC LIMIT %d", $limit ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
	}

	private function process( array $row, bool $dry, ?bool $use_ai ): string {
		$vid = (string) $row['video_id'];
		$id  = (int) $row['id'];
		$s   = Settings::all();
		$ai  = $use_ai ?? ! empty( $s['ai_enabled'] );

		$this->update( $id, [ 'status' => 'processing', 'attempts' => (int) $row['attempts'] + 1, 'error' => null, 'ai_mode' => $ai ? 'ai' : 'plain' ] );

		$step = 'transcript'; // Logged so it is clear which step failed.
		try {
			// STEP 1: the transcript (Supadata) MUST exist first and be stored in the database before processing.
			$label = (string) ( $row['title'] ?: $vid );
			Progress::merge( [ 'message' => "[1/3] Mengambil transkrip: {$label}" ] );

			$transcript   = [ 'text' => '', 'lang' => '' ];
			$transcript_e = '';
			try {
				$transcript = Transcripts::ensure( $row );
			} catch ( \Throwable $e ) {
				$transcript_e = $e->getMessage();
				Logger::warning( 'transcript_failed', 'Transkrip gagal diambil: ' . $transcript_e, $vid, Logger::exception_context( $e, [ 'mode' => Settings::get( 'supadata_mode' ) ] ) );
			}

			$step     = 'provider';
			$provider = $ai ? Provider_Factory::make() : null;

			// The transcript is always required: AI only polishes it (humanizer), it never reads the video.
			if ( '' === $transcript['text'] ) {
				$this->update( $id, [ 'status' => 'needs_transcript', 'attempts' => (int) $row['attempts'] ] );
				$why = '' !== $transcript_e ? $transcript_e : 'Supadata API key belum diisi.';
				Notifier::notice( 'needs_transcript', "Transkrip dibutuhkan sebelum artikel dibuat, tapi belum tersedia ({$why}). Perbaiki pengaturan Supadata atau tempel transkrip manual di halaman Video, lalu proses lagi.", [ 'title' => $row['title'] ], $vid );
				return 'needs_transcript';
			}

			// 2. Build the article.
			$step = $ai ? 'generate_ai' : 'build_plain';
			$min  = Settings::min_words();
			Progress::merge( [ 'message' => ( $ai ? '[2/3] AI menulis artikel dari transkrip: ' : '[2/3] Menyusun artikel dari transkrip (tanpa AI): ' ) . $label ] );
			if ( $ai ) {
				$langs = Languages::targets();
				[ $articles, $usage, $model, $rewrote ] = $this->generate( $provider, $row, $transcript['text'], $min, $langs );
				if ( $rewrote ) {
					Logger::info( 'rewrite_pass', 'Draf pertama belum memenuhi standar panjang/struktur, ditulis ulang otomatis.', $vid );
				}
				$this->update(
					$id,
					[
						'payload'        => wp_json_encode( $articles, JSON_UNESCAPED_UNICODE ),
						'model'          => substr( $model, 0, 100 ),
						'prompt_version' => Prompt::VERSION,
						'tokens_in'      => $usage['in'],
						'tokens_out'     => $usage['out'],
					]
				);
			} else {
				// Without AI there is no translation: one article in the transcript language (if it is a target language).
				$targets  = Languages::targets();
				$iso      = substr( strtolower( $transcript['lang'] ), 0, 2 );
				$lang_key = in_array( $iso, $targets, true ) ? $iso : $targets[0];
				$articles = [ $lang_key => Plain_Article::build( (string) $row['title'], $transcript['text'] ) ];
				$model    = '';
				$this->update( $id, [ 'payload' => wp_json_encode( $articles, JSON_UNESCAPED_UNICODE ), 'model' => '', 'prompt_version' => '' ] );
			}

			// STEP 3: quality gate (length, headings, FAQ), then publish. Failing the gate = draft, not an error.
			Progress::merge( [ 'message' => "[3/3] Quality gate dan penerbitan: {$label}" ] );
			$step = 'quality_gate';
			$soft = $this->problems( $articles, $min, $ai );

			// 4. Duplicate detection layer (c).
			$step  = 'duplicate_check';
			$first = reset( $articles );
			$dupe  = $this->dups->similar_post( $first['title'], $first['slug'] );
			if ( $dupe > 0 ) {
				$this->update( $id, [ 'status' => 'duplicate', 'error' => "Mirip dengan post #{$dupe}." ] );
				Notifier::notice( 'duplicate_content', "Artikel hasil generate mirip dengan post #{$dupe}, tidak diterbitkan.", [], $vid );
				return 'duplicate';
			}

			if ( $dry ) {
				$this->update( $id, [ 'status' => 'dryrun', 'error' => $soft ? implode( '; ', $soft ) : null ] );
				return 'dryrun';
			}

			// 5. Publish.
			$step = 'publish';
			$res  = $this->publisher->publish( $row, $articles, (bool) $soft );
			if ( '' !== $model ) {
				foreach ( $res['posts'] as $pid ) {
					Publisher::stamp_model( (int) $pid, $model );
				}
			}

			$this->update(
				$id,
				[
					'status'     => $res['status'],
					'publish_at' => $res['publish_at'],
					'error'      => ( $soft || $res['warnings'] ) ? mb_substr( implode( '; ', array_merge( $soft, $res['warnings'] ) ), 0, 900 ) : null,
				] + Languages::db_columns( $res['posts'] )
			);

			$summary = implode( ', ', array_map( fn( $l, $p ) => strtoupper( $l ) . " #{$p}", array_keys( $res['posts'] ), $res['posts'] ) );
			if ( $soft ) {
				Notifier::notice( 'quality_gate', 'Artikel gagal quality gate dan disimpan sebagai draft: ' . implode( '; ', $soft ), [ 'posts' => $res['posts'] ], $vid );
			} else {
				Logger::info( 'article_' . $res['status'], "Artikel {$res['status']}" . ( $ai ? '' : ' (tanpa AI)' ) . ": {$summary}.", $vid );
			}
			return $res['status'];
		} catch ( \Throwable $e ) {
			$this->update( $id, [ 'status' => 'failed', 'error' => mb_substr( "[{$step}] " . $e->getMessage(), 0, 500 ) ] );
			Notifier::error(
				'process_failed',
				"Gagal memproses video pada langkah {$step}: " . $e->getMessage(),
				Logger::exception_context( $e, [ 'step' => $step, 'attempt' => (int) $row['attempts'] + 1, 'mode' => $ai ? 'ai' : 'plain', 'dry_run' => $dry ] ),
				$vid
			);
			return 'failed';
		}
	}

	/**
	 * Generate with AI from the transcript. If the quality gate finds problems (too short, missing headings,
	 * too few FAQ items, etc.), request one rewrite with the problem list as revision notes.
	 *
	 * @param string[]   $langs  Output languages.
	 * @param array|null $source Source article (complete languages mode).
	 * @return array{0:array,1:array{in:int,out:int},2:string,3:bool} [articles per language, tokens, model, rewritten]
	 */
	private function generate( Provider $provider, array $row, string $transcript, int $min, array $langs, ?array $source = null ): array {
		$opts    = [ 'langs' => $langs, 'source' => $source ];
		$res     = $provider->generate( $row, $transcript, '', $opts );
		$parsed  = Output_Parser::parse( $res['text'], $langs );
		$usage   = $res['usage'];
		$model   = $res['model'];
		$issues  = $this->problems( $parsed, $min );
		$rewrote = false;

		if ( $issues ) {
			$feedback = 'Draf sebelumnya bermasalah: ' . implode( '; ', $issues ) . ". Tulis ulang SEMUA artikel: isi minimal {$min} kata masing-masing, struktur heading sesuai aturan (3-5 bagian <h2>, tanpa <h1>), FAQ 3-5 item, tanpa menambah fakta baru.";
			try {
				$res2    = $provider->generate( $row, $transcript, $feedback, $opts );
				$parsed2 = Output_Parser::parse( $res2['text'], $langs );
				$usage['in']  += $res2['usage']['in'];
				$usage['out'] += $res2['usage']['out'];
				if ( count( $this->problems( $parsed2, $min ) ) <= count( $issues ) ) {
					$parsed  = $parsed2;
					$model   = $res2['model'];
					$rewrote = true;
				}
			} catch ( \Throwable $e ) {
				Logger::warning( 'rewrite_failed', 'Penulisan ulang gagal, memakai draf pertama: ' . $e->getMessage(), (string) $row['video_id'], Logger::exception_context( $e, [ 'draft_issues' => $issues ] ) );
			}
		}
		return [ $parsed, $usage, $model, $rewrote ];
	}

	/** @return string[] all quality gate problems across all languages. $ai false = FAQ not required. */
	private function problems( array $parsed, int $min, bool $ai = true ): array {
		$all = [];
		foreach ( $parsed as $lang => $art ) {
			$all = array_merge( $all, Quality_Gate::check( $art, (string) $lang, $min, $ai ) );
		}
		return $all;
	}

	/* ---------- Complete missing languages ---------- */

	/**
	 * Create articles for missing languages on videos that already have an article.
	 *
	 * @param string   $only  A specific video ID, or empty for every video with missing languages.
	 * @param string[] $langs Requested languages (empty = every missing target language).
	 * @return array<string,int> stats: completed, skipped, failed.
	 */
	public function run_complete( string $only = '', array $langs = [] ): array {
		[ $stats ] = $this->locked(
			'complete',
			false,
			$only,
			function ( array &$stats ) use ( $only, $langs ): bool {
				global $wpdb;
				$targets = $langs ?: Languages::targets();
				$t       = Db::table( 'videos' );

				if ( '' !== $only ) {
					$rows = array_filter( [ $this->row( $only ) ] );
				} else {
					// Skip heavy columns (transcript, payload): only needed for videos actually processed, fetched in complete_one().
					$rows = (array) $wpdb->get_results( "SELECT id, video_id, title, posts_json, post_id_id, post_id_en FROM {$t} WHERE status IN ('published','scheduled','drafted') AND ( posts_json IS NOT NULL OR post_id_id > 0 OR post_id_en > 0 ) ORDER BY id DESC LIMIT 300", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
					$rows = array_values( array_filter( $rows, fn( $r ) => Languages::missing( $targets, Languages::posts_map( $r ) ) ) );
					$rows = array_slice( $rows, 0, max( 1, (int) Settings::get( 'max_videos_per_run' ) ) );
				}

				Logger::info( 'complete_start', 'Melengkapi bahasa (' . implode( ', ', $targets ) . ') untuk ' . ( '' === $only ? count( $rows ) . ' video' : "video {$only}" ) . '.' );
				Progress::merge( [ 'total' => count( $rows ), 'message' => $rows ? 'Melengkapi bahasa yang belum ada...' : 'Semua video sudah punya bahasa target.' ] );

				foreach ( $rows as $i => $row ) {
					Lock::touch();
					Progress::merge( [ 'processed' => $i, 'message' => 'Melengkapi bahasa: ' . ( $row['title'] ?: $row['video_id'] ) ] );
					$status           = $this->complete_one( $row, $targets );
					$stats[ $status ] = ( $stats[ $status ] ?? 0 ) + 1;
					Progress::merge( [ 'processed' => $i + 1, 'stats' => $stats ] );
				}
				Logger::info( 'complete_end', 'Melengkapi bahasa selesai.', '', $stats );
				return true;
			}
		);
		return $stats;
	}

	/** @return string completed | skipped | failed */
	private function complete_one( array $row, array $targets ): string {
		$vid   = (string) $row['video_id'];
		$id    = (int) $row['id'];
		$posts = Languages::posts_map( $row );

		$missing = Languages::missing( $targets, $posts );
		if ( ! $missing || ! $posts ) {
			return 'skipped';
		}

		$step = 'provider';
		try {
			$row = $this->row( $vid ) ?? $row; // Full row (transcript, payload, tokens) only for videos being processed.
			$provider = Provider_Factory::make();

			// The transcript stays the reference (fetched if missing and Supadata is enabled).
			$transcript = '';
			try {
				$transcript = Transcripts::ensure( $row )['text'];
			} catch ( \Throwable $e ) {
				Logger::warning( 'transcript_failed', 'Transkrip gagal diambil (dilewati, artikel sumber dipakai): ' . $e->getMessage(), $vid, Logger::exception_context( $e ) );
			}

			$step   = 'source_article';
			$source = $this->source_article( $row, $posts );
			if ( ! $source ) {
				throw new \RuntimeException( 'Artikel sumber tidak ditemukan.' );
			}

			$step = 'generate_ai';
			$min  = Settings::min_words();
			[ $articles, $usage, $model ] = $this->generate( $provider, $row, $transcript, $min, $missing, $source );

			$step = 'quality_gate';
			$soft = $this->problems( $articles, $min );

			$step = 'publish';
			$res  = $this->publisher->publish_missing( $row, $articles, $posts, (bool) $soft );
			foreach ( $res['new'] as $pid ) {
				Publisher::stamp_model( (int) $pid, $model );
			}

			$this->update(
				$id,
				[
					'tokens_in'     => (int) $row['tokens_in'] + $usage['in'],
					'tokens_out'    => (int) $row['tokens_out'] + $usage['out'],
					'model'         => substr( $model, 0, 100 ),
					'error'         => ( $soft || $res['warnings'] ) ? mb_substr( implode( '; ', array_merge( $soft, $res['warnings'] ) ), 0, 900 ) : null,
				] + Languages::db_columns( $res['posts'] )
			);

			$summary = implode( ', ', array_map( fn( $l, $p ) => strtoupper( $l ) . " #{$p}", array_keys( $res['new'] ), $res['new'] ) );
			if ( $soft ) {
				Notifier::notice( 'quality_gate', 'Bahasa tambahan gagal quality gate dan disimpan sebagai draft: ' . implode( '; ', $soft ), [ 'posts' => $res['new'] ], $vid );
			} else {
				Logger::info( 'languages_completed', "Bahasa dilengkapi ({$res['status']}): {$summary}.", $vid );
			}
			return 'completed';
		} catch ( \Throwable $e ) {
			// Video status is left unchanged: already published articles stay safe.
			$this->update( $id, [ 'error' => mb_substr( "Lengkapi bahasa gagal [{$step}]: " . $e->getMessage(), 0, 500 ) ] );
			Notifier::error( 'complete_failed', 'Gagal melengkapi bahasa (' . implode( ', ', $missing ) . ") pada langkah {$step}: " . $e->getMessage(), Logger::exception_context( $e, [ 'step' => $step, 'languages' => $missing ] ), $vid );
			return 'failed';
		}
	}

	/** Source article for completing languages: from the stored payload, or from an existing post. */
	private function source_article( array $row, array $posts ): ?array {
		$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
		if ( is_array( $payload ) ) {
			foreach ( array_keys( $posts ) as $lang ) {
				if ( ! empty( $payload[ $lang ]['content_html'] ) ) {
					$a = $payload[ $lang ];
					return [ 'lang' => $lang, 'title' => (string) $a['title'], 'content_html' => (string) $a['content_html'], 'faq' => (array) ( $a['faq'] ?? [] ) ];
				}
			}
		}

		// Payload was pruned: rebuild from the post (strip the embed, FAQ block, and AI note).
		foreach ( $posts as $lang => $pid ) {
			$post = get_post( (int) $pid );
			if ( ! $post ) {
				continue;
			}
			$html = (string) $post->post_content;
			$html = preg_replace( '/\[shortsmith_video[^\]]*\]/', '', $html ) ?? $html;
			$html = preg_replace( '#<section class="shortsmith-faq">.*?</section>#s', '', $html ) ?? $html;
			$html = preg_replace( '#<p class="shortsmith-ai-note">.*?</p>#s', '', $html ) ?? $html;
			$faq  = json_decode( (string) get_post_meta( (int) $pid, '_shortsmith_faq', true ), true );
			return [ 'lang' => $lang, 'title' => (string) $post->post_title, 'content_html' => trim( $html ), 'faq' => is_array( $faq ) ? $faq : [] ];
		}
		return null;
	}

	private function watch(): void {
		try {
			( new Video_Watch() )->check();
		} catch ( \Throwable $e ) {
			Notifier::error( 'watch_failed', 'Pemeriksaan video terbit gagal: ' . $e->getMessage(), Logger::exception_context( $e ) );
		}
	}

	private function summary( array $stats, bool $dry ): void {
		if ( ! $stats ) {
			return;
		}
		$lines = [];
		foreach ( $stats as $status => $n ) {
			$lines[] = "- {$status}: {$n}";
		}
		Notifier::notice( 'run_summary', ( $dry ? "Ringkasan dry-run:\n" : "Ringkasan run:\n" ) . implode( "\n", $lines ), $stats );
	}

	private function heartbeat(): void {
		$url = (string) Settings::get( 'heartbeat_url' );
		if ( '' !== $url ) {
			wp_remote_get( $url, [ 'timeout' => 5 ] );
		}
	}

	private function update( int $id, array $data ): void {
		Db::update( 'videos', $data, [ 'id' => $id ] );
	}

	private function row( string $video_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $video_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ?: null;
	}
}

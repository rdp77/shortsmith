<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Admin AJAX endpoints: connection tests (AI, YouTube, email) and job control.
 * Tests use the current form values (not yet saved) via Settings::override().
 */
class Ajax {
	const NONCE = 'shortsmith_ajax';

	public static function boot(): void {
		foreach ( [ 'test_ai', 'test_youtube', 'test_supadata', 'test_mail', 'run_start', 'run_sync', 'fetch_videos', 'progress', 'reveal_secret', 'fetch_transcript', 'test_polylang', 'repair_polylang', 'list_models' ] as $a ) {
			add_action( 'wp_ajax_shortsmith_' . $a, [ self::class, 'handle_' . $a ] );
		}
	}

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Tidak diizinkan.' ], 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
	}

	private static function apply_form(): void {
		if ( isset( $_POST['s'] ) && is_array( $_POST['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			Settings::override( Settings::sanitize( wp_unslash( $_POST['s'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		}
	}

	private static function result( bool $ok, string $title, array $lines = [], string $details = '' ): void {
		wp_send_json_success( [ 'ok' => $ok, 'title' => $title, 'lines' => $lines, 'details' => $details ] );
	}

	/* ---------- Tests ---------- */

	public static function handle_test_ai(): void {
		self::guard();
		self::apply_form();
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$mode     = sanitize_key( wp_unslash( $_POST['mode'] ?? 'ping' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$provider = Provider_Factory::make();
		$label    = 'openai' === Settings::get( 'provider' ) ? 'OpenAI-compatible' : 'Gemini (OpenAI-compatible)';
		$t0       = microtime( true );

		try {
			if ( 'video' === $mode ) {
				self::test_video( $provider );
				return;
			}

			$r       = $provider->ping();
			$elapsed = round( microtime( true ) - $t0, 1 );
			self::result(
				true,
				'Koneksi AI berhasil',
				[
					"Provider: {$label}",
					'Model: ' . $r['model'],
					'Balasan: ' . mb_substr( $r['reply'], 0, 80 ),
					"Latensi: {$elapsed} detik",
					'Token: ' . $r['usage']['in'] . ' masuk / ' . $r['usage']['out'] . ' keluar',
				]
			);
		} catch ( \Throwable $e ) {
			self::result( false, 'Koneksi AI gagal', [ "Provider: {$label}", $e->getMessage() ] );
		}
	}

	/** Newest video of the first channel in the settings, for tests without a video ID. */
	private static function latest_video(): ?array {
		$channels = Youtube::channels();
		$feed     = $channels ? Youtube::fetch_channel( $channels[0], (string) Settings::get( 'youtube_api_key' ) ) : [];
		return $feed ? end( $feed ) : null;
	}

	private static function test_video( Provider $provider ): void {
		global $wpdb;

		$vid   = sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$title = '';
		if ( '' === $vid ) {
			$row = $wpdb->get_row( 'SELECT video_id, title FROM ' . Db::table( 'videos' ) . ' ORDER BY id DESC LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $row ) {
				$vid   = (string) $row['video_id'];
				$title = (string) $row['title'];
			} else {
				$last = self::latest_video();
				if ( ! $last ) {
					self::result( false, 'Tes video gagal', [ 'Tidak ada video di feed. Isi channel atau masukkan ID video secara manual.' ] );
				}
				$vid   = $last['video_id'];
				$title = $last['title'];
			}
		}
		$vid = preg_replace( '/[^A-Za-z0-9_-]/', '', $vid );

		// Same flow as the pipeline: Supadata transcript and video description first, then the AI writes the
		// primary language (the other languages are adaptations of it, so one call is enough for a test).
		$tr    = Supadata::fetch( $vid, (string) Settings::get( 'supadata_api_key' ), (string) Settings::get( 'supadata_mode' ), (string) Settings::get( 'supadata_lang' ) );
		$video = [ 'video_id' => $vid, 'title' => $title ];
		$key   = (string) Settings::get( 'youtube_api_key' );
		if ( '' !== $key ) {
			try {
				$det   = Youtube::fetch_details( [ $vid ], $key )[ $vid ] ?? [];
				$video = [ 'title' => $title ?: (string) ( $det['title'] ?? '' ), 'description' => (string) ( $det['description'] ?? '' ), 'yt_tags' => (string) ( $det['tags'] ?? '' ) ] + $video;
			} catch ( \Throwable $e ) {
				unset( $e ); // Description is optional context for the test.
			}
		}
		$langs   = [ Pipeline::primary( $tr['lang'], Languages::targets() ) ];
		$t0      = microtime( true );
		$res     = $provider->generate( $video, $tr['text'], '', [ 'langs' => $langs ] );
		$elapsed = round( microtime( true ) - $t0, 1 );
		$parsed  = Output_Parser::parse( $res['text'], $langs );

		$min   = Settings::min_words();
		$gate  = [];
		$lines = [
			"Video: {$vid}",
			"Transkrip: {$tr['words']} kata",
			'Model: ' . $res['model'],
			"Latensi: {$elapsed} detik",
			'Token: ' . $res['usage']['in'] . ' masuk / ' . $res['usage']['out'] . ' keluar',
		];
		foreach ( $parsed as $lang => $a ) {
			$gate    = array_merge( $gate, Quality_Gate::check( $a, (string) $lang, $min, true, (string) $video['title'] ) );
			$lines[] = strtoupper( (string) $lang ) . ': ' . $a['title'] . ' (' . Quality_Gate::word_count( Quality_Gate::plain( $a['content_html'] ), (string) $lang ) . ' kata, ' . count( $a['faq'] ) . ' FAQ, focus keyword: ' . ( $a['focus_keyword'] ?: '-' ) . ')';
		}
		$lines[] = $gate ? 'Quality gate: GAGAL (' . implode( '; ', $gate ) . ')' : 'Quality gate: lolos';

		self::result( true, 'Tes video berhasil (tidak ada yang disimpan)', $lines, mb_substr( Quality_Gate::plain( reset( $parsed )['content_html'] ), 0, 1200 ) );
	}

	/** Model list from GET {base}/models using the form values (not yet saved). */
	public static function handle_list_models(): void {
		self::guard();
		self::apply_form();
		try {
			wp_send_json_success( [ 'models' => ( new Provider_Openai() )->models() ] );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}
	}

	public static function handle_test_youtube(): void {
		self::guard();
		self::apply_form();

		$channels = Youtube::channels();
		$key      = (string) Settings::get( 'youtube_api_key' );
		if ( ! $channels || '' === $key ) {
			self::result( false, 'Pengaturan belum lengkap', [ 'Isi channel dan YouTube API key dulu.' ] );
		}

		$failed = 0;
		$lines  = [];
		foreach ( $channels as $channel ) {
			try {
				$feed    = Youtube::fetch_uploads( Youtube::resolve_channel( $channel, $key ), $key );
				$recent  = array_slice( array_reverse( $feed ), 0, 3 );
				$details = Youtube::fetch_details( array_column( $recent, 'video_id' ), $key );
				$lines[] = "{$channel}: " . count( $feed ) . ' video terbaru terbaca';
				foreach ( $recent as $v ) {
					$d       = $details[ $v['video_id'] ] ?? null;
					$lines[] = $d
						? sprintf( '%s | %d detik | %s | %s', $v['video_id'], $d['duration'], ( Youtube::probe_short( $v['video_id'], $d['duration'] ) ?? Youtube::looks_short( $d ) ) ? 'Shorts' : 'bukan Shorts', mb_substr( $d['title'], 0, 50 ) )
						: $v['video_id'] . ' | detail tidak tersedia (private/dihapus)';
				}
			} catch ( \Throwable $e ) {
				++$failed;
				$lines[] = "{$channel}: GAGAL. " . $e->getMessage();
			}
		}
		self::result( 0 === $failed, $failed ? "{$failed} dari " . count( $channels ) . ' channel gagal' : 'YouTube berjalan', $lines );
	}

	public static function handle_test_mail(): void {
		self::guard();
		self::apply_form();
		delete_transient( 'shortsmith_mail_failed' );

		$ok  = Notifier::send_test();
		$err = get_transient( 'shortsmith_mail_failed' );
		$to  = Settings::recipient();

		if ( $ok && ! $err ) {
			self::result( true, 'Email tes dikirim', [ "Tujuan: {$to}", 'Metode: ' . ( Settings::get( 'smtp_enabled' ) ? 'SMTP ' . Settings::get( 'smtp_host' ) : 'wp_mail bawaan' ), 'Cek inbox (dan folder spam).' ] );
		}
		self::result( false, 'Email tes gagal', [ "Tujuan: {$to}", $err ? (string) $err : 'wp_mail mengembalikan false.' ] );
	}

	public static function handle_test_supadata(): void {
		global $wpdb;
		self::guard();
		self::apply_form();
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$key = (string) Settings::get( 'supadata_api_key' );
		if ( '' === $key ) {
			self::result( false, 'Pengaturan belum lengkap', [ 'Isi Supadata API key dulu.' ] );
		}

		$vid = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$row = null;
		if ( '' === $vid ) {
			$row = $wpdb->get_row( 'SELECT * FROM ' . Db::table( 'videos' ) . ' ORDER BY id DESC LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $row ) {
				$vid = (string) $row['video_id'];
			} else {
				try {
					$last = self::latest_video();
					$vid  = $last ? (string) $last['video_id'] : '';
				} catch ( \Throwable $e ) {
					$vid = '';
				}
			}
		}
		if ( '' === $vid ) {
			self::result( false, 'Tes Supadata gagal', [ 'Masukkan ID video, atau isi channel agar video terbaru bisa dipakai.' ] );
		}

		try {
			$t0      = microtime( true );
			$r       = Supadata::fetch( $vid, $key, (string) Settings::get( 'supadata_mode' ), (string) Settings::get( 'supadata_lang' ) );
			$elapsed = round( microtime( true ) - $t0, 1 );

			$saved = false;
			if ( null === $row ) {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			if ( $row && '' === trim( (string) $row['transcript'] ) ) {
				Db::update( 'videos', [ 'transcript' => $r['text'], 'transcript_lang' => $r['lang'], 'transcript_source' => 'supadata', 'transcript_at' => Db::now() ], [ 'video_id' => $vid ] );
				$saved = true;
			}

			self::result(
				true,
				'Supadata berjalan',
				[
					"Video: {$vid}",
					'Mode: ' . Settings::get( 'supadata_mode' ),
					'Bahasa transkrip: ' . ( $r['lang'] ?: '-' ),
					'Panjang: ' . $r['words'] . ' kata',
					"Latensi: {$elapsed} detik",
					$saved ? 'Transkrip disimpan ke video ini.' : 'Tidak disimpan (video belum ada di daftar atau sudah punya transkrip).',
				],
				mb_substr( $r['text'], 0, 800 )
			);
		} catch ( \Throwable $e ) {
			self::result( false, 'Supadata gagal', [ "Video: {$vid}", $e->getMessage() ] );
		}
	}

	/** Fetch (or refetch) the transcript of one video from the video list. */
	public static function handle_fetch_transcript(): void {
		global $wpdb;
		self::guard();
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$vid = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			self::result( false, 'Video tidak ditemukan', [ $vid ] );
		}
		try {
			$r = Transcripts::ensure( $row, true );
			if ( '' === $r['text'] ) {
				self::result( false, 'Supadata belum dikonfigurasi', [ 'Isi Supadata API key di tab Transkrip.' ] );
			}
			self::result( true, 'Transkrip disimpan', [ Quality_Gate::word_count( $r['text'] ) . ' kata, bahasa ' . ( $r['lang'] ?: '-' ) ] );
		} catch ( \Throwable $e ) {
			self::result( false, 'Transkrip gagal', [ $e->getMessage() ] );
		}
	}

	/** Returns the stored secret value (admins only) so the "Lihat" button can show it. */
	public static function handle_reveal_secret(): void {
		self::guard();
		$key = sanitize_key( wp_unslash( $_POST['key'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $key, Settings::secret_keys(), true ) ) {
			wp_send_json_error( [ 'message' => 'Key tidak dikenal.' ], 400 );
		}
		wp_send_json_success( [ 'value' => (string) Settings::get( $key, '' ) ] );
	}

	/** Polylang diagnostics: available languages, language code matching, and the state of the latest posts. */
	public static function handle_test_polylang(): void {
		global $wpdb;
		self::guard();
		self::apply_form();

		if ( ! Polylang_Bridge::active() ) {
			self::result( true, 'Polylang tidak terdeteksi', [ 'Tanpa Polylang, kedua artikel dibuat sebagai post biasa dan dihubungkan lewat hreflang manual.' ] );
		}

		$langs = Polylang_Bridge::languages();
		$lines = [ 'Bahasa di Polylang: ' . ( $langs ? implode( ', ', array_map( fn( $l ) => $l['slug'] . ' (' . ( $l['locale'] ?: '?' ) . ')', $langs ) ) : 'tidak ada' ) ];
		$ok    = true;

		foreach ( Languages::targets() as $iso ) {
			$code    = Languages::configured_code( $iso );
			$slug    = Polylang_Bridge::resolve_in( $langs, $code, $iso );
			$ok      = $ok && null !== $slug;
			$lines[] = "Artikel {$iso}: kode '{$code}' => " . ( $slug ? "bahasa Polylang '{$slug}'" : 'TIDAK DITEMUKAN (tambahkan bahasanya di Polylang atau ubah pengaturan)' );
		}
		$lines[] = 'Terjemahan media: ' . ( Polylang_Bridge::media_translated() ? 'aktif (thumbnail diunduh per bahasa)' : 'nonaktif (satu thumbnail dipakai bersama)' );

		$rows = (array) $wpdb->get_results( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE posts_json IS NOT NULL OR post_id_id > 0 ORDER BY id DESC LIMIT 20', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$shown = 0;
		foreach ( $rows as $r ) {
			$posts = Languages::posts_map( $r );
			if ( count( $posts ) < 2 || $shown >= 5 ) {
				continue;
			}
			++$shown;
			$detail  = [];
			$good    = true;
			foreach ( $posts as $lang => $pid ) {
				$pl       = function_exists( 'pll_get_post_language' ) ? ( pll_get_post_language( (int) $pid, 'slug' ) ?: 'KOSONG' ) : '?';
				$detail[] = "#{$pid}={$pl}";
				$good     = $good && 'KOSONG' !== $pl;
			}
			$first  = (int) reset( $posts );
			$tr     = function_exists( 'pll_get_post_translations' ) ? array_map( 'intval', (array) pll_get_post_translations( $first ) ) : [];
			$linked = ! array_diff( array_map( 'intval', $posts ), $tr );
			$ok     = $ok && $good && $linked;
			$lines[] = "Video {$r['video_id']}: " . implode( ', ', $detail ) . ', terhubung: ' . ( $linked ? 'ya' : 'TIDAK' ) . ( ( $good && $linked ) ? '' : ' <= bermasalah, gunakan "Perbaiki bahasa artikel"' );
		}

		self::result( $ok, $ok ? 'Polylang siap' : 'Polylang bermasalah', $lines );
	}

	/** Repairs language and translation links for one video, or for every video with ID + EN articles. */
	public static function handle_repair_polylang(): void {
		global $wpdb;
		self::guard();
		self::apply_form();

		if ( ! Polylang_Bridge::active() ) {
			self::result( false, 'Polylang tidak terdeteksi', [ 'Tidak ada yang perlu diperbaiki.' ] );
		}

		$vid  = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$sql  = 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE ( posts_json IS NOT NULL OR post_id_id > 0 )';
		$rows = '' !== $vid
			? $wpdb->get_results( $wpdb->prepare( $sql . ' AND video_id = %s', $vid ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL
			: $wpdb->get_results( $sql . ' ORDER BY id DESC LIMIT 200', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$rows = array_values( array_filter( (array) $rows, fn( $r ) => count( Languages::posts_map( $r ) ) >= 1 ) );
		if ( ! $rows ) {
			self::result( false, 'Tidak ada video yang punya artikel', [] );
		}

		$lines = [];
		$ok    = true;
		foreach ( $rows as $r ) {
			try {
				$lines[] = 'Video ' . $r['video_id'] . ':';
				foreach ( Polylang_Bridge::repair( Languages::posts_map( $r ) ) as $l ) {
					$lines[] = '  ' . $l;
					$ok      = $ok && false === strpos( $l, 'GAGAL' );
				}
			} catch ( \Throwable $e ) {
				$ok      = false;
				$lines[] = '  ' . $e->getMessage();
				break;
			}
		}
		Logger::info( 'polylang_repair', 'Perbaikan bahasa artikel dijalankan (' . count( $rows ) . ' video).' );
		self::result( $ok, $ok ? 'Bahasa artikel diperbaiki' : 'Perbaikan selesai dengan masalah', $lines );
	}

	/* ---------- Job ---------- */

	/** Videos that may be processed directly from the list (no article yet). */
	// "processing" is included: the button is only active when no live run exists (checked via Lock), so that status must be left over from a dead process.
	const PROCESSABLE = [ 'pending', 'processing', 'failed', 'needs_transcript', 'dryrun', 'duplicate', 'skipped' ];

	/** A skipped video can still have articles (marked "not Shorts" by hand): processing it again would duplicate them. */
	public static function can_process( string $status, array $posts ): bool {
		return in_array( $status, self::PROCESSABLE, true ) && ! ( 'skipped' === $status && $posts );
	}

	/** @return array{0:string,1:string,2:string[]} [video_id, mode, langs]; mode: ai|plain|complete|refresh|'' */
	private static function target(): array {
		$vid   = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$mode  = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$langs = Languages::parse( sanitize_text_field( wp_unslash( $_POST['langs'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		return [ (string) $vid, in_array( $mode, [ 'ai', 'plain', 'complete', 'refresh' ], true ) ? $mode : '', $langs ];
	}

	/** Prepares one video for reprocessing. Returns an error message, or '' when ready. */
	private static function prepare_video( string $vid ): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return 'Video tidak ditemukan.';
		}
		if ( ! self::can_process( (string) $row['status'], Languages::posts_map( $row ) ) ) {
			return 'Video ini sudah punya artikel; edit artikelnya langsung, tarik ke draft, atau lengkapi bahasa yang belum ada.';
		}
		$wpdb->update( Db::table( 'videos' ), [ 'status' => 'pending', 'attempts' => 0, 'error' => null, 'updated_at' => Db::now() ], [ 'video_id' => $vid ] );
		return '';
	}

	/** Validates a "complete languages" request. Returns an error message or ''. */
	private static function check_complete( string $vid, array $langs ): string {
		global $wpdb;
		if ( '' === $vid ) {
			return ''; // All videos.
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return 'Video tidak ditemukan.';
		}
		$posts = Languages::posts_map( $row );
		if ( ! $posts ) {
			return 'Video ini belum punya artikel sumber. Buat artikelnya dulu.';
		}
		if ( ! Languages::missing( $langs ?: Languages::targets(), $posts ) ) {
			return 'Semua bahasa target sudah ada untuk video ini.';
		}
		return '';
	}

	/** Validates a "refresh articles" request. Returns an error message or ''. */
	private static function check_refresh( string $vid ): string {
		global $wpdb;
		if ( '' === $vid ) {
			return Pipeline::outdated_count() ? '' : 'Semua artikel AI sudah memakai prompt ' . Prompt::VERSION . '.';
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, model, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row || ! Languages::posts_map( $row ) ) {
			return 'Video ini belum punya artikel.';
		}
		if ( '' === (string) $row['model'] ) {
			return 'Artikel ini dibuat tanpa AI, tidak ada yang diperbarui.';
		}
		return '';
	}

	public static function handle_run_start(): void {
		self::guard();
		if ( Lock::held() ) {
			wp_send_json_success( [ 'started' => false, 'message' => 'Job sedang berjalan.' ] );
		}

		[ $vid, $mode, $langs ] = self::target();
		$dry                    = ! empty( $_POST['dry'] ); // phpcs:ignore WordPress.Security.NonceVerification

		if ( 'complete' === $mode ) {
			$err = self::check_complete( $vid, $langs );
			if ( '' !== $err ) {
				wp_send_json_success( [ 'started' => false, 'message' => $err ] );
			}
			Progress::queue( false );
			Scheduler::run_complete_async( $vid, $langs );
			wp_send_json_success( [ 'started' => true ] );
		}

		if ( 'refresh' === $mode ) {
			$err = self::check_refresh( $vid );
			if ( '' !== $err ) {
				wp_send_json_success( [ 'started' => false, 'message' => $err ] );
			}
			Progress::queue( false );
			Scheduler::run_refresh_async( $vid );
			wp_send_json_success( [ 'started' => true ] );
		}

		if ( '' !== $vid ) {
			$err = self::prepare_video( $vid );
			if ( '' !== $err ) {
				wp_send_json_success( [ 'started' => false, 'message' => $err ] );
			}
		}

		Progress::queue( $dry );
		Scheduler::run_async( $dry, $vid, $mode );
		wp_send_json_success( [ 'started' => true ] );
	}

	/** Runs directly in this request (fallback when WP-Cron does not pick up the job). */
	public static function handle_run_sync(): void {
		self::guard();
		if ( Lock::held() ) {
			wp_send_json_success( [ 'stats' => [], 'message' => 'Job sedang berjalan.' ] );
		}
		ignore_user_abort( true );
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		[ $vid, $mode, $langs ] = self::target();

		if ( 'complete' === $mode ) {
			$err = self::check_complete( $vid, $langs );
			if ( '' !== $err ) {
				wp_send_json_success( [ 'stats' => [], 'message' => $err ] );
			}
			wp_send_json_success( [ 'stats' => ( new Pipeline() )->run_complete( $vid, $langs ) ] );
		}

		if ( 'refresh' === $mode ) {
			$err = self::check_refresh( $vid );
			if ( '' !== $err ) {
				wp_send_json_success( [ 'stats' => [], 'message' => $err ] );
			}
			wp_send_json_success( [ 'stats' => ( new Pipeline() )->run_refresh( $vid ) ] );
		}

		if ( '' !== $vid ) {
			$err = self::prepare_video( $vid );
			if ( '' !== $err ) {
				wp_send_json_success( [ 'stats' => [], 'message' => $err ] );
			}
		}
		$stats = ( new Pipeline() )->run( ! empty( $_POST['dry'] ), $vid, Scheduler::mode_to_ai( $mode ) ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_send_json_success( [ 'stats' => $stats ] );
	}

	/** Refreshes the video list in this request, without WP-Cron. The browser repeats the call until "done". */
	public static function handle_fetch_videos(): void {
		self::guard();
		if ( Lock::held() ) {
			wp_send_json_error( [ 'message' => 'Job lain sedang berjalan. Tunggu sampai selesai, lalu coba lagi.' ] );
		}
		$since = sanitize_text_field( wp_unslash( $_POST['since'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_send_json_success( ( new Pipeline() )->fetch( preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since ) ? $since : '' ) );
	}

	public static function handle_progress(): void {
		global $wpdb;
		self::guard();

		$p    = Progress::get();
		$logs = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT level, event, video_id, message, created_at FROM ' . Db::table( 'logs' ) . ' WHERE id > %d ORDER BY id DESC LIMIT 20', (int) $p['log_from'] ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
		$next = Scheduler::next_run();
		$last = (int) get_option( 'shortsmith_last_run', 0 );

		wp_send_json_success(
			[
				'running'   => (bool) $p['running'],
				'queued'    => ( $p['queued'] && time() - (int) $p['queued'] < 600 ) ? max( 1, time() - (int) $p['queued'] ) : 0,
				'dry'       => (bool) $p['dry'],
				'message'   => (string) $p['message'],
				'processed' => (int) $p['processed'],
				'total'     => (int) $p['total'],
				'finished'  => (int) $p['finished'],
				'ok'        => (bool) $p['ok'],
				'stats'     => (object) $p['stats'],
				'logs'      => $logs,
				'next_run'  => $next ? wp_date( 'D, d M Y H:i', $next ) : '-',
				'rev'       => Admin::videos_rev(),
				'last_run'  => $last ? wp_date( 'D, d M Y H:i', $last ) : '-',
			]
		);
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Admin AJAX endpoints: connection tests (AI, YouTube, email) and job control.
 * Tests use the current form values (not yet saved) via Settings::override().
 */
class Ajax {
	const NONCE = 'shortsmith_ajax';

	private const IN_TRASH = 'The articles of this video are in the trash. Restore them first.';

	public static function boot(): void {
		foreach ( [ 'test_ai', 'test_youtube', 'test_supadata', 'test_mail', 'test_sentry', 'run_start', 'run_sync', 'cancel_job', 'fetch_videos', 'progress', 'reveal_secret', 'fetch_transcript', 'test_polylang', 'repair_polylang', 'replace_thumbnails', 'list_models' ] as $a ) {
			add_action( 'wp_ajax_shortsmith_' . $a, [ self::class, 'handle_' . $a ] );
		}
	}

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Not allowed.' ], 403 );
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
				'AI connection works',
				[
					"Provider: {$label}",
					'Model: ' . $r['model'],
					'Reply: ' . mb_substr( $r['reply'], 0, 80 ),
					"Latency: {$elapsed} seconds",
					'Token: ' . $r['usage']['in'] . ' in / ' . $r['usage']['out'] . ' out',
				]
			);
		} catch ( \Throwable $e ) {
			self::result( false, 'AI connection failed', [ "Provider: {$label}", $e->getMessage() ] );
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
					self::result( false, 'Video test failed', [ 'There are no videos in the feed. Set a channel or enter a video ID.' ] );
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
			"Transcript: {$tr['words']} words",
			'Model: ' . $res['model'],
			"Latency: {$elapsed} seconds",
			'Token: ' . $res['usage']['in'] . ' in / ' . $res['usage']['out'] . ' out',
		];
		foreach ( $parsed as $lang => $a ) {
			$gate    = array_merge( $gate, Quality_Gate::check( $a, (string) $lang, $min, true, (string) $video['title'] ) );
			$lines[] = strtoupper( (string) $lang ) . ': ' . $a['title'] . ' (' . Quality_Gate::word_count( Quality_Gate::plain( $a['content_html'] ), (string) $lang ) . ' words, ' . count( $a['faq'] ) . ' FAQ, focus keyword: ' . ( $a['focus_keyword'] ?: '-' ) . ')';
		}
		$lines[] = $gate ? 'Quality gate: FAILED (' . implode( '; ', $gate ) . ')' : 'Quality gate: passed';

		self::result( true, 'Video test succeeded (nothing was saved)', $lines, mb_substr( Quality_Gate::plain( reset( $parsed )['content_html'] ), 0, 1200 ) );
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
			self::result( false, 'Settings are incomplete', [ 'Set the channel and the YouTube API key first.' ] );
		}

		$failed = 0;
		$lines  = [];
		foreach ( $channels as $channel ) {
			try {
				$feed    = Youtube::fetch_uploads( Youtube::resolve_channel( $channel, $key ), $key );
				$recent  = array_slice( array_reverse( $feed ), 0, 3 );
				$details = Youtube::fetch_details( array_column( $recent, 'video_id' ), $key );
				$lines[] = "{$channel}: " . count( $feed ) . ' recent videos read';
				foreach ( $recent as $v ) {
					$d       = $details[ $v['video_id'] ] ?? null;
					$lines[] = $d
						? sprintf( '%s | %d seconds | %s | %s', $v['video_id'], $d['duration'], ( Youtube::probe_short( $v['video_id'], $d['duration'] ) ?? Youtube::looks_short( $d ) ) ? 'Short' : 'not a Short', mb_substr( $d['title'], 0, 50 ) )
						: $v['video_id'] . ' | details not available (private or deleted)';
				}
			} catch ( \Throwable $e ) {
				++$failed;
				$lines[] = "{$channel}: FAILED. " . $e->getMessage();
			}
		}
		self::result( 0 === $failed, $failed ? "{$failed} of " . count( $channels ) . ' channels failed' : 'YouTube works', $lines );
	}

	public static function handle_test_mail(): void {
		self::guard();
		self::apply_form();
		delete_transient( 'shortsmith_mail_failed' );

		$ok  = Notifier::send_test();
		$err = get_transient( 'shortsmith_mail_failed' );
		$to  = Settings::recipient();

		if ( $ok && ! $err ) {
			self::result( true, 'Test email sent', [ "To: {$to}", 'Method: ' . ( Settings::get( 'smtp_enabled' ) ? 'SMTP ' . Settings::get( 'smtp_host' ) : 'default wp_mail' ), 'Check the inbox (and the spam folder).' ] );
		}
		self::result( false, 'Test email failed', [ "To: {$to}", $err ? (string) $err : 'wp_mail returned false.' ] );
	}

	public static function handle_test_sentry(): void {
		self::guard();
		self::apply_form();

		$error = Error_Tracker::send_test();
		if ( '' === $error ) {
			self::result( true, 'Test event sent', [ 'Look for "Test event from the Shortsmith settings." in your Sentry project.' ] );
		}
		self::result( false, 'Test event failed', [ $error ] );
	}

	public static function handle_test_supadata(): void {
		global $wpdb;
		self::guard();
		self::apply_form();
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$key = (string) Settings::get( 'supadata_api_key' );
		if ( '' === $key ) {
			self::result( false, 'Settings are incomplete', [ 'Set the Supadata API key first.' ] );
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
			self::result( false, 'Supadata test failed', [ 'Enter a video ID, or set a channel so the latest video can be used.' ] );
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
				'Supadata works',
				[
					"Video: {$vid}",
					'Mode: ' . Settings::get( 'supadata_mode' ),
					'Transcript language: ' . ( $r['lang'] ?: '-' ),
					'Length: ' . $r['words'] . ' words',
					"Latency: {$elapsed} seconds",
					$saved ? 'The transcript was saved to this video.' : 'Not saved (the video is not in the list yet or already has a transcript).',
				],
				mb_substr( $r['text'], 0, 800 )
			);
		} catch ( \Throwable $e ) {
			self::result( false, 'Supadata failed', [ "Video: {$vid}", $e->getMessage() ] );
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
			self::result( false, 'Video not found', [ $vid ] );
		}
		try {
			$r = Transcripts::ensure( $row, true );
			if ( '' === $r['text'] ) {
				self::result( false, 'Supadata is not configured', [ 'Set the Supadata API key in the Transcript tab.' ] );
			}
			self::result( true, 'Transcript saved', [ Quality_Gate::word_count( $r['text'] ) . ' words, language ' . ( $r['lang'] ?: '-' ) ] );
		} catch ( \Throwable $e ) {
			self::result( false, 'Transcript failed', [ $e->getMessage() ] );
		}
	}

	/** Returns the stored secret value (admins only) so the "Show" button can show it. */
	public static function handle_reveal_secret(): void {
		self::guard();
		$key = sanitize_key( wp_unslash( $_POST['key'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $key, Settings::secret_keys(), true ) ) {
			wp_send_json_error( [ 'message' => 'Unknown key.' ], 400 );
		}
		wp_send_json_success( [ 'value' => (string) Settings::get( $key, '' ) ] );
	}

	/** Polylang diagnostics: available languages, language code matching, and the state of the latest posts. */
	public static function handle_test_polylang(): void {
		global $wpdb;
		self::guard();
		self::apply_form();

		if ( ! Polylang_Bridge::active() ) {
			self::result( true, 'Polylang not detected', [ 'Without Polylang, the articles are created as regular posts and linked through manual hreflang tags.' ] );
		}

		$langs = Polylang_Bridge::languages();
		$lines = [ 'Languages in Polylang: ' . ( $langs ? implode( ', ', array_map( fn( $l ) => $l['slug'] . ' (' . ( $l['locale'] ?: '?' ) . ')', $langs ) ) : 'none' ) ];
		$ok    = true;

		foreach ( Languages::targets() as $iso ) {
			$code    = Languages::configured_code( $iso );
			$slug    = Polylang_Bridge::resolve_in( $langs, $code, $iso );
			$ok      = $ok && null !== $slug;
			$lines[] = "Articles in {$iso}: code '{$code}' => " . ( $slug ? "Polylang language '{$slug}'" : 'NOT FOUND (add the language in Polylang or change the settings)' );
		}
		$lines[] = 'Media translation: ' . ( Polylang_Bridge::media_translated() ? 'on (each image gets the language of its article)' : 'off (images have no language)' );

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
				$pl       = function_exists( 'pll_get_post_language' ) ? ( pll_get_post_language( (int) $pid, 'slug' ) ?: 'NONE' ) : '?';
				$detail[] = "#{$pid}={$pl}";
				$good     = $good && 'NONE' !== $pl;
			}
			$first  = (int) reset( $posts );
			$tr     = function_exists( 'pll_get_post_translations' ) ? array_map( 'intval', (array) pll_get_post_translations( $first ) ) : [];
			$linked = ! array_diff( array_map( 'intval', $posts ), $tr );
			$ok     = $ok && $good && $linked;
			$lines[] = "Video {$r['video_id']}: " . implode( ', ', $detail ) . ', linked: ' . ( $linked ? 'yes' : 'NO' ) . ( ( $good && $linked ) ? '' : ' <= has a problem, use "Fix language of existing articles"' );
		}

		self::result( $ok, $ok ? 'Polylang is ready' : 'Polylang has problems', $lines );
	}

	/** The next old YouTube thumbnail => title card. The page repeats the request until "next" is 0. */
	public static function handle_replace_thumbnails(): void {
		self::guard();
		if ( ! Title_Card::supported() ) {
			self::result( false, 'This server cannot create title cards', [ 'PHP needs the GD extension with FreeType and WebP support.' ] );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		wp_send_json_success( Featured_Image::replace_old( absint( $_POST['after'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** Repairs language and translation links for one video, or for every video with ID + EN articles. */
	public static function handle_repair_polylang(): void {
		global $wpdb;
		self::guard();
		self::apply_form();

		if ( ! Polylang_Bridge::active() ) {
			self::result( false, 'Polylang not detected', [ 'There is nothing to fix.' ] );
		}

		$vid  = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$sql  = 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE ( posts_json IS NOT NULL OR post_id_id > 0 )';
		$rows = '' !== $vid
			? $wpdb->get_results( $wpdb->prepare( $sql . ' AND video_id = %s', $vid ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL
			: $wpdb->get_results( $sql . ' ORDER BY id DESC LIMIT 200', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$rows = array_values( array_filter( (array) $rows, fn( $r ) => count( Languages::posts_map( $r ) ) >= 1 ) );
		if ( ! $rows ) {
			self::result( false, 'No video has an article', [] );
		}

		$lines = [];
		$ok    = true;
		foreach ( $rows as $r ) {
			try {
				$lines[] = 'Video ' . $r['video_id'] . ':';
				foreach ( Polylang_Bridge::repair( Languages::posts_map( $r ) ) as $l ) {
					$lines[] = '  ' . $l;
					$ok      = $ok && false === strpos( $l, 'FAILED' );
				}
			} catch ( \Throwable $e ) {
				$ok      = false;
				$lines[] = '  ' . $e->getMessage();
				break;
			}
		}
		Logger::info( 'polylang_repair', 'Article language fix ran (' . count( $rows ) . ' videos).' );
		self::result( $ok, $ok ? 'Article languages fixed' : 'The fix finished with problems', $lines );
	}

	/* ---------- Job ---------- */

	/** Videos that may be processed directly from the list (no article yet). */
	// "processing" is included for rows left over from a dead process; check_video() refuses it while a run is alive.
	const PROCESSABLE = [ 'pending', 'processing', 'failed', 'needs_transcript', 'dryrun', 'duplicate', 'skipped' ];

	/** Only videos without articles, whatever their status: processing one again would duplicate them. */
	public static function can_process( string $status, array $posts ): bool {
		return ! $posts && in_array( $status, array_merge( self::PROCESSABLE, Post_Sync::SYNCED ), true );
	}

	/** @return array{0:string,1:string,2:string[]} [video_id, mode, langs]; mode: ai|plain|complete|refresh|'' */
	private static function target(): array {
		$vid   = preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$mode  = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$langs = Languages::parse( sanitize_text_field( wp_unslash( $_POST['langs'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		return [ (string) $vid, in_array( $mode, [ 'ai', 'plain', 'complete', 'refresh' ], true ) ? $mode : '', $langs ];
	}

	/**
	 * Validates a request for one video. Returns an error message or ''. The status only changes when the job starts:
	 * otherwise cancelling the job would leave the video "pending" and the next run would publish it.
	 */
	private static function check_video( string $vid ): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return 'Video not found.';
		}
		if ( 'processing' === $row['status'] && Lock::held() ) {
			return 'This video is being processed.';
		}
		if ( ! self::can_process( (string) $row['status'], Languages::posts_map( $row ) ) ) {
			return 'This video already has an article. Edit the article directly, move it to draft, or create its missing languages.';
		}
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
			return 'Video not found.';
		}
		$posts = Languages::posts_map( $row );
		if ( ! $posts ) {
			return 'This video has no source article yet. Create its article first.';
		}
		if ( ! Publisher::live( $posts ) ) {
			return self::IN_TRASH;
		}
		if ( ! Languages::missing( $langs ?: Languages::targets(), $posts ) ) {
			return 'This video already has every target language.';
		}
		return '';
	}

	/** Validates a "refresh articles" request. Returns an error message or ''. */
	private static function check_refresh( string $vid ): string {
		global $wpdb;
		if ( '' === $vid ) {
			return Pipeline::outdated_count() ? '' : 'Every AI article already uses prompt ' . Prompt::VERSION . ', was edited by hand, or is in the trash.';
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, model, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row || ! Languages::posts_map( $row ) ) {
			return 'This video has no article yet.';
		}
		if ( ! Publisher::live( Languages::posts_map( $row ) ) ) {
			return self::IN_TRASH;
		}
		if ( '' === (string) $row['model'] ) {
			return 'This article was created without AI, so there is nothing to update.';
		}
		return '';
	}

	/** Adds a heavy job to the queue. It starts right away when nothing else is running. */
	public static function handle_run_start(): void {
		self::guard();
		[ $vid, $mode, $langs ] = self::target();

		if ( 'complete' === $mode ) {
			$err = self::check_complete( $vid, $langs );
			$job = [ 'kind' => 'complete', 'langs' => implode( ',', $langs ) ];
		} elseif ( 'refresh' === $mode ) {
			$err = self::check_refresh( $vid );
			$job = [ 'kind' => 'refresh' ];
		} else {
			$err = '' !== $vid ? self::check_video( $vid ) : '';
			$job = [ 'kind' => 'run', 'mode' => $mode, 'dry' => empty( $_POST['dry'] ) ? 0 : 1 ]; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( '' !== $err ) {
			wp_send_json_success( [ 'started' => false, 'message' => $err ] );
		}
		self::enqueue( $job + [ 'video_id' => $vid ] );
	}

	/** Stores the job, starts the worker, and answers the browser. */
	private static function enqueue( array $job ): void {
		try {
			$added = Jobs::add( $job );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}
		if ( ! $added ) {
			wp_send_json_success( [ 'started' => false, 'message' => 'The same job is already running or in the queue.' ] );
		}
		if ( Lock::held() ) { // The running worker continues with it.
			wp_send_json_success( [ 'started' => true, 'message' => 'Added to the queue, position ' . Jobs::count() . '. It starts automatically when the previous job is done.' ] );
		}
		Scheduler::kick();
		wp_send_json_success( [ 'started' => true, 'message' => 'Job started.' ] );
	}

	/** Works through the queue in this request (fallback when WP-Cron does not pick it up). */
	public static function handle_run_sync(): void {
		self::guard();
		ignore_user_abort( true );
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		Scheduler::work();
		wp_send_json_success( [ 'more' => Jobs::count() && ! Lock::held() ] ); // The browser repeats the call.
	}

	public static function handle_cancel_job(): void {
		self::guard();
		$removed = Jobs::cancel( absint( $_POST['job'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_send_json_success( [ 'message' => $removed ? 'Job cancelled.' : 'The job has already started or was already cancelled.' ] );
	}

	/** Refreshes the video list in this request, without WP-Cron. The browser repeats the call until "done". Queued while a job runs. */
	public static function handle_fetch_videos(): void {
		self::guard();
		$since    = sanitize_text_field( wp_unslash( $_POST['since'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$pipeline = new Pipeline();
		$res      = $pipeline->fetch( preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since ) ? $since : '' );
		if ( ! $pipeline->started ) {
			self::enqueue( [ 'kind' => 'fetch' ] );
		}
		wp_send_json_success( $res );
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
		$jobs = Jobs::waiting();
		// Waiting time counts from the end of the previous job: before that, waiting is normal.
		$idle = $jobs && ! $p['running'] ? max( 1, time() - max( (int) strtotime( $jobs[0]['created_at'] . ' UTC' ), (int) $p['finished'] ) ) : 0;

		wp_send_json_success(
			[
				'running'   => (bool) $p['running'],
				'queued'    => $idle,
				'jobs'      => array_map( fn( $j ) => [ 'id' => (int) $j['id'], 'label' => Jobs::label( $j ) ], $jobs ),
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

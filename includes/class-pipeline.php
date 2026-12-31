<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Main flow: discover new videos, filter Shorts, fetch the transcript (Supadata, stored),
 * detect duplicates, build the article (with AI or straight from the transcript), quality gate, publish.
 */
class Pipeline {
	/** Starts of one job without any progress in between. A video is given up after 3, so the rest of a general run still gets its turn. */
	const MAX_STARTS = 4;

	/** Tries of one video before it waits for the admin. */
	const MAX_ATTEMPTS = 3;

	/** Same idea for fetch(), which answers the browser directly, so it must stay below common 60 second proxy limits. */
	const FETCH_BUDGET = 25;

	/** Whether the last job got the run lock. false = nothing was done, try again later. */
	public bool $started = false;

	/** Queue row this run works for. 0 = called directly. */
	private int $job;

	/** Times the job was started since its last progress. More than 1 = the previous process died. */
	private int $starts = 0;

	/** Whether the rest of the job waits for a new request. */
	private bool $paused = false;

	/** Step of the current video, so the log tells which one failed. */
	private string $step = '';

	/** Whether an earlier request of this job could not read the YouTube list. */
	private bool $list_failed = false;

	/** '' = write the article, saved = use the stored result, anyway = the same, or write it, and allow a duplicate. */
	private string $mode = '';

	private Publisher $publisher;
	private Article_Writer $writer;

	public function __construct( int $job = 0 ) {
		$this->job       = $job;
		$this->publisher = new Publisher();
		$this->writer    = new Article_Writer( fn(): bool => $this->out_of_time(), fn() => $this->checkpoint() );
	}

	/**
	 * @param bool      $dry    Generate and store the result without creating posts.
	 * @param string    $only   A specific video ID (processed directly from the video list). Empty = normal run.
	 * @param bool|null $use_ai true = force AI, false = no AI, null = follow settings.
	 * @param int       $limit  Videos left for this run (continuation). 0 = "max videos per run" setting.
	 * @param string    $since  UTC start of the run this request continues ('' = new run). Failed videos
	 *                          retried earlier in the same run are not picked up again.
	 * @param string    $mode   See $mode. Only for one video.
	 * @return array<string,int> stats per status.
	 */
	public function run( bool $dry = false, string $only = '', ?bool $use_ai = null, int $limit = 0, string $since = '', string $mode = '' ): array {
		$this->mode = $mode;

		$fresh = '' === $only && '' === $since;
		if ( $fresh ) {
			update_option( 'shortsmith_last_attempt', time(), false ); // Proof the cron fired, whether or not it succeeds.
		}

		[ $stats, $ok ] = $this->locked(
			'run',
			$dry,
			$only,
			function ( array &$stats ) use ( $dry, $only, $use_ai, $limit, $since, $fresh ): bool {
				$how = [ 'saved' => ' (dry-run result)', 'anyway' => ' (duplicate allowed)' ][ $this->mode ] ?? ( $this->with_ai( [], $use_ai ) ? ' (with AI)' : ' (without AI)' );
				Logger::info( 'run_start', ( $dry ? 'Dry-run' : 'Run' ) . ( $only ? " for video {$only}" : '' ) . ( '' !== $since ? ' (continued)' : '' ) . $how . ' started.' );

				$ok = ! $this->list_failed;
				if ( $fresh ) {
					Progress::merge( [ 'message' => 'Fetching the YouTube upload list and detecting new videos...' ] );
					$found     = []; // Only fetch() reports these counts.
					$all_found = true;
					( new Discovery() )->recheck( $found, Db::now() );
					// A large import must not use up the request. The videos left are found again by the next run.
					$ok = ( new Discovery() )->find_new( $found, $this->job ? time() + Scheduler::WORK_SECONDS : PHP_INT_MAX, $all_found );
					if ( ! $all_found ) {
						Logger::info( 'discover_paused', 'There are more new videos than one run can check. The next run or "Fetch YouTube data" finds the rest.' );
					}
				}
				$start = '' !== $since ? $since : Db::now(); // After the recheck, which also touches updated_at.

				$queue = $this->queue( $only, $limit, $since );
				Progress::merge( [ 'total' => count( $queue ), 'message' => $queue ? 'Processing the queue...' : 'No videos to process.' ] );

				// Reading the queue is no progress: keep the number of starts, or a job that always dies would restart forever.
				$this->checkpoint( [ 'since' => '' === $only ? $start : '', 'video_limit' => count( $queue ), 'failed' => $ok ? 0 : 1, 'attempts' => max( 1, $this->starts ) ] );
				foreach ( $queue as $i => $row ) {
					if ( ! $this->saved_result( $row ) && $this->with_ai( $row, $use_ai ) && Usage::exceeded() ) {
						$this->budget_notice( count( $queue ) - $i );
						break;
					}
					if ( $i > 0 && '' === $only && $this->out_of_time() ) {
						$this->paused = true;
						break;
					}
					Lock::touch();
					$row = $this->still_wanted( (string) $row['video_id'], '' !== $only );
					if ( ! $row ) {
						Progress::merge( [ 'processed' => $i + 1 ] );
						continue;
					}
					Progress::merge( [ 'processed' => $i, 'message' => 'Processing: ' . ( $row['title'] ?: $row['video_id'] ) ] );
					$status = $this->process( $row, $dry, $use_ai );
					if ( $this->paused ) {
						break;
					}
					$this->video_done( (string) $row['video_id'], count( $queue ) - $i - 1 );
					$stats[ $status ] = ( $stats[ $status ] ?? 0 ) + 1;
					Progress::merge( [ 'processed' => $i + 1, 'stats' => $stats ] );
				}

				if ( '' === $only ) {
					if ( ! $this->paused ) {
						$this->watch();
					}
					$this->summary( $stats, $dry, $this->paused );
				}

				Logger::info( 'run_end', 'Run finished.', '', $stats );
				return $ok;
			}
		);

		if ( $ok && '' === $only && ! $this->paused ) {
			update_option( 'shortsmith_last_run', time(), false );
			$this->heartbeat();
		}
		return $stats;
	}

	/**
	 * Only refresh the video list (all channels, plus the Shorts recheck): no transcript, no AI, no posts.
	 * Works for FETCH_BUDGET seconds; the caller repeats with the returned "since" until "done".
	 *
	 * @param string $since Start of the first call (UTC), so a video without a clear answer is rechecked only once.
	 * @return array{ok:bool,done:bool,since:string,stats:array<string,int>}
	 */
	public function fetch( string $since = '' ): array {
		$since = '' !== $since ? $since : Db::now();
		$done  = true;

		[ $stats, $ok ] = $this->locked(
			'fetch',
			false,
			'',
			function ( array &$stats ) use ( $since, &$done ): bool {
				$deadline = time() + self::FETCH_BUDGET;
				Progress::merge( [ 'message' => 'Rechecking the type of older videos...' ] );
				$done = ( new Discovery() )->recheck( $stats, $since, $deadline );
				if ( ! $done ) {
					$this->pause_fetch( $since );
					return true;
				}
				Progress::merge( [ 'message' => 'Fetching the video list from every channel...' ] );
				$ok = ( new Discovery() )->find_new( $stats, $deadline, $done );
				if ( $ok && ! $done ) {
					$this->pause_fetch( $since );
				}
				return $ok;
			}
		);
		return [ 'ok' => $ok, 'done' => $done || ! $ok, 'since' => $since, 'stats' => $stats ];
	}

	private function pause_fetch( string $since ): void {
		$this->paused = true;
		$this->checkpoint( [ 'since' => $since ] );
	}

	/** Only a queued job can continue later. A direct call (WP-CLI) works through everything at once. */
	private function out_of_time(): bool {
		return $this->job && Scheduler::out_of_time();
	}

	/** Stores the progress of the job, so a new request continues here, whether this one pauses or dies. */
	private function checkpoint( array $data = [] ): void {
		if ( $this->job ) {
			Jobs::save( $this->job, $data + [ 'attempts' => 1, 'drafts' => $this->writer->drafts ? (string) wp_json_encode( $this->writer->drafts ) : null ] );
		}
	}

	/** One video of the job is finished: its drafts are no longer needed. */
	private function video_done( string $vid, int $left ): void {
		unset( $this->writer->drafts[ $vid ] );
		$this->checkpoint( [ 'video_limit' => max( 1, $left ) ] ); // 0 would mean "no limit given".
	}

	/**
	 * Loads the job after the lock was acquired.
	 *
	 * @return bool false when there is nothing to do: the job is gone, or its process died too often.
	 */
	private function begin_job(): bool {
		if ( ! $this->job ) {
			return true;
		}
		$job = Jobs::begin( $this->job );
		if ( ! $job ) {
			$this->started = false;
			return false;
		}
		$this->starts      = (int) $job['attempts'];
		$this->list_failed = (bool) $job['failed'];
		$this->writer->drafts = (array) json_decode( (string) $job['drafts'], true );
		if ( $this->starts <= self::MAX_STARTS ) {
			return true;
		}
		Logger::error( 'job_given_up', 'The job "' . Jobs::label( $job ) . '" was removed from the queue: its PHP process died ' . self::MAX_STARTS . ' times at the same point. Check the PHP error_log of the server for the cause, then start the job again.', (string) $job['video_id'] );
		return false;
	}

	/**
	 * Run $work under the run lock, with the same progress and crash handling for every job kind.
	 *
	 * @param string                        $kind run | fetch | complete | refresh (used in the log event name).
	 * @param callable(array &$stats): bool $work Returns false when unsuccessful.
	 * @return array{0:array<string,int>,1:bool} [stats, success]
	 */
	private function locked( string $kind, bool $dry, string $only, callable $work ): array {
		$stats         = [];
		$this->started = Lock::acquire();
		if ( ! $this->started ) {
			Logger::info( 'run_locked', 'Skipped because another run is still in progress.', $only, [ 'kind' => $kind ] );
			return [ $stats, false ];
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$ok = false;
		try {
			$this->recover_stuck();
			if ( ! $this->begin_job() ) {
				return [ $stats, false ];
			}
			Progress::start( $dry, $only );
			$ok = $work( $stats );
		} catch ( \Throwable $e ) {
			$this->paused = false;
			$label = [ 'fetch' => 'Fetching YouTube data', 'complete' => 'Completing languages', 'refresh' => 'Updating articles' ][ $kind ] ?? 'Run';
			Logger::error( "{$kind}_crashed", "{$label} stopped because of an unexpected error: " . $e->getMessage(), $only, Logger::exception_context( $e, [ 'stats' => $stats ] ) );
		} finally {
			// All before the release: "running" without a lock means the process died, and another worker must not see a finished job.
			if ( $this->started ) {
				if ( $this->paused ) {
					Jobs::save( $this->job, [ 'attempts' => 0 ] );
				} elseif ( $this->job ) {
					Jobs::remove( $this->job );
				}
				Progress::finish( $stats, $ok, $this->paused );
			}
			Lock::release();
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
		$rows = (array) $wpdb->get_results( "SELECT video_id, attempts FROM {$t} WHERE status = 'processing'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $rows ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = IF( attempts < %d, 'pending', 'failed' ), error = %s, updated_at = %s WHERE status = 'processing'", self::MAX_ATTEMPTS, 'The previous process stopped halfway (timeout or PHP fatal error). It is retried automatically, up to 3 times.', Db::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$given_up = array_filter( $rows, static fn( $r ) => (int) $r['attempts'] >= self::MAX_ATTEMPTS );
		Logger::error( 'stuck_recovered', count( $rows ) . ' videos were stuck in the processing status because the previous run died. They are retried automatically, up to 3 times. Check the PHP error_log of the server for the cause.', '', [ 'video_ids' => array_column( $rows, 'video_id' ), 'action_needed' => (bool) $given_up ] );
	}

	private function queue( string $only, int $limit = 0, string $since = '' ): array {
		global $wpdb;
		$t = Db::table( 'videos' );

		if ( '' !== $only ) {
			return array_filter( [ Db::video( $only ) ] );
		}

		$limit = $limit > 0 ? $limit : max( 1, (int) Settings::get( 'max_videos_per_run' ) );
		$retry = '' !== $since ? $wpdb->prepare( ' AND updated_at < %s', $since ) : '';
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'pending' OR ( status = 'failed' AND attempts < " . self::MAX_ATTEMPTS . "{$retry} ) ORDER BY published_at ASC, id ASC LIMIT %d", $limit ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
	}

	/**
	 * Fresh row, or null when the video must not be processed any more: the admin can mark it as not Shorts, or
	 * another job can write its article, while it waits. In a general run, a video with its own waiting job is left to that job.
	 */
	private function still_wanted( string $vid, bool $requested ): ?array {
		$row    = Db::video( $vid );
		$wanted = $row && Ajax::can_process( (string) $row['status'], Languages::posts_map( $row ) );
		if ( $wanted && $requested ) {
			return [ 'attempts' => 0 ] + $row; // The admin asked for it, so earlier failures no longer count.
		}
		if ( $wanted && in_array( $row['status'], [ 'pending', 'failed' ], true ) && ! Jobs::has_video( $vid ) ) {
			return $row;
		}
		Logger::info( 'video_not_processed', 'Not processed: the video status changed, or the video has its own job in the queue.', $vid );
		return null;
	}

	/** A video that continues with its stored result keeps the choice made for it. */
	private function with_ai( array $row, ?bool $use_ai ): bool {
		if ( null === $use_ai && '' !== $this->mode && ! empty( $row['ai_mode'] ) ) {
			return 'ai' === $row['ai_mode'];
		}
		return $use_ai ?? ! empty( Settings::get( 'ai_enabled' ) );
	}

	/** @return array{0:array<string,array>,1:string,2:array}|null Same shape as ai_articles(), null = the article must be written. */
	private function saved_result( array $row ): ?array {
		$articles = '' !== $this->mode ? array_filter( (array) json_decode( (string) $row['payload'], true ), 'is_array' ) : [];
		return $articles ? [ $articles, (string) $row['model'], [] ] : null;
	}

	/** @return string New video status, or "paused". */
	private function process( array $row, bool $dry, ?bool $use_ai ): string {
		$ai = $this->with_ai( $row, $use_ai );

		$this->writer->retries = ! $dry && '' === $this->mode; // A retry would not know the mode.

		$adopted = Post_Sync::adopt( $row );
		if ( null !== $adopted ) {
			return $adopted;
		}

		$id = (int) $row['id'];
		$this->update( $id, [ 'status' => 'processing', 'attempts' => (int) $row['attempts'] + 1, 'error' => null, 'ai_mode' => $ai ? 'ai' : 'plain' ] );
		try {
			return $this->create_article( $row, $dry, $ai );
		} catch ( Paused $e ) {
			$this->paused = true;
			// Back to waiting. "failed" would not be picked up again by the same run.
			$this->update( $id, [ 'status' => 'failed' === $row['status'] ? 'pending' : $row['status'], 'attempts' => (int) $row['attempts'] ] );
			return 'paused';
		} catch ( \Throwable $e ) {
			$this->process_failed( $row, $dry, $ai, $e );
			return 'failed';
		}
	}

	/** Transcript => article => quality gate => publish. @return string New video status. */
	private function create_article( array $row, bool $dry, bool $ai ): string {
		$vid   = (string) $row['video_id'];
		$id    = (int) $row['id'];
		$label = (string) ( $row['title'] ?: $vid );

		// The transcript is always required and stored first: AI builds on it, it never reads the video.
		$this->step = 'transcript';
		Progress::merge( [ 'message' => "[1/3] Fetching the transcript: {$label}" ] );
		$transcript = $this->required_transcript( $row );
		if ( ! $transcript ) {
			return 'needs_transcript';
		}

		$saved = $this->saved_result( $row );
		if ( ! $saved && 'anyway' !== $this->mode ) { // Before the AI spends tokens on it.
			$this->step = 'duplicate_check';
			$dupe       = ( new Duplicate_Detector() )->same_transcript( $vid, $transcript['text'] );
			if ( $dupe > 0 ) {
				return $this->duplicate( $row, $dupe, 'The video says almost the same as the video of' );
			}
		}

		$this->step = $ai ? 'generate_ai' : 'build_plain';
		Progress::merge( [ 'message' => ( $ai ? '[2/3] AI is writing the article from the transcript: ' : '[2/3] Building the article from the transcript (without AI): ' ) . $label ] );
		$min = Settings::min_words();
		[ $articles, $model, $failed ] = $saved ?? ( $ai ? $this->ai_articles( $row, $transcript, $min ) : $this->plain_article( $row, $transcript ) );

		// Failing the gate = draft, not an error.
		$this->step = 'quality_gate';
		Progress::merge( [ 'message' => "[3/3] Quality gate and publishing: {$label}" ] );
		$soft = Article_Writer::problems( $articles, $min, $row, $ai );

		$this->step = 'duplicate_check';
		$first      = reset( $articles );
		$dupe       = 'anyway' === $this->mode ? 0 : ( new Duplicate_Detector() )->similar_post( $first['title'], $first['slug'] );
		if ( $dupe > 0 ) {
			return $this->duplicate( $row, $dupe, 'The generated article is similar to' );
		}

		$missing = array_filter( [ self::failed_languages_note( $failed, $dry ) ] );
		if ( $dry ) {
			$this->update( $id, [ 'status' => 'dryrun', 'error' => self::notes( $soft, $missing ) ] );
			return 'dryrun';
		}

		$this->step = 'publish';
		$res        = $this->publisher->publish( $row, $articles, (bool) $soft );
		if ( '' !== $model ) {
			array_map( static fn( $pid ) => Publisher::stamp_model( (int) $pid, $model ), $res['posts'] );
		}
		$this->update( $id, [ 'status' => $res['status'], 'publish_at' => $res['publish_at'], 'error' => self::notes( $soft, $res['warnings'], $missing ) ] + Languages::db_columns( $res['posts'] ) );

		if ( $soft ) {
			Logger::warning( 'quality_gate', 'The article failed the quality gate and was saved as a draft: ' . implode( '; ', $soft ), $vid, [ 'posts' => $res['posts'] ] );
		} else {
			Logger::info( 'article_' . $res['status'], "Article {$res['status']}" . ( $ai ? '' : ' (without AI)' ) . ': ' . self::post_list( $res['posts'] ) . '.', $vid );
		}
		foreach ( $missing as $note ) {
			Logger::warning( 'languages_failed', $note, $vid, [ 'posts' => $res['posts'] ] );
		}
		return $res['status'];
	}

	private function duplicate( array $row, int $post_id, string $why ): string {
		$this->update( (int) $row['id'], [ 'status' => 'duplicate', 'error' => "{$why} post #{$post_id}." ] );
		Logger::warning( 'duplicate_content', "{$why} post #{$post_id}, so no article was created. Use \"Create anyway\" if it is a different topic.", (string) $row['video_id'] );
		return 'duplicate';
	}

	/**
	 * The stored or fetched transcript. Without one the video waits for the admin as "needs_transcript".
	 *
	 * @return array{text:string,lang:string}|null
	 * @throws \Throwable After a temporary failure: "failed" is retried automatically, "needs_transcript" is not.
	 */
	private function required_transcript( array $row ): ?array {
		$vid = (string) $row['video_id'];
		$why = '';
		try {
			$transcript = Transcripts::ensure( $row );
			if ( '' !== $transcript['text'] ) {
				return $transcript;
			}
		} catch ( \Throwable $e ) {
			if ( Failure::temporary( $e ) ) {
				throw $e;
			}
			$why = $e->getMessage();
			Logger::warning( 'transcript_failed', 'Could not fetch the transcript: ' . $why, $vid, Logger::exception_context( $e, [ 'mode' => Settings::get( 'supadata_mode' ) ] ) );
		}
		$this->update( (int) $row['id'], [ 'status' => 'needs_transcript', 'attempts' => (int) $row['attempts'] ] );
		$reason = $why ?: 'the Supadata API key is not set';
		Logger::warning( 'needs_transcript', "A transcript is required before an article can be created, but there is none yet ({$reason}). Fix the Supadata settings or paste a transcript on the Videos page, then process the video again.", $vid, [ 'title' => $row['title'], 'action_needed' => '' === $why && Settings::get( 'enabled' ) ] );
		return null;
	}

	/** @return array{0:array<string,array>,1:string,2:array<string,string>} [articles, model, failed lang => error] */
	private function ai_articles( array $row, array $transcript, int $min ): array {
		$targets = Languages::targets();
		$langs   = self::primary_first( self::primary( $transcript['lang'], $targets ), $targets );
		[ $articles, $usage, $model, $rewrote, $failed ] = $this->writer->write( Provider_Factory::make(), Article_Writer::with_details( $row ), $transcript['text'], $min, $langs );
		if ( $rewrote ) {
			Logger::info( 'rewrite_pass', 'The first draft did not meet the length, structure, or SEO rules and was rewritten automatically.', (string) $row['video_id'] );
		}
		$this->update(
			(int) $row['id'],
			[
				'payload'        => wp_json_encode( $articles, JSON_UNESCAPED_UNICODE ),
				'model'          => substr( $model, 0, 100 ),
				'prompt_version' => Prompt::VERSION,
				'tokens_in'      => $usage['in'],
				'tokens_out'     => $usage['out'],
			]
		);
		return [ $articles, $model, $failed ];
	}

	/** Without AI there is no translation: one article in the transcript language (if it is a target language). Same shape as ai_articles(). */
	private function plain_article( array $row, array $transcript ): array {
		$articles = [ self::primary( $transcript['lang'], Languages::targets() ) => Plain_Article::build( (string) $row['title'], $transcript['text'] ) ];
		$this->update( (int) $row['id'], [ 'payload' => wp_json_encode( $articles, JSON_UNESCAPED_UNICODE ), 'model' => '', 'prompt_version' => '' ] );
		return [ $articles, '', [] ];
	}

	/** @param array $row The row as it was before process() changed it. */
	private function process_failed( array $row, bool $dry, bool $ai, \Throwable $e ): void {
		$vid = (string) $row['video_id'];
		// HTTP 429 (rate limit / quota) is temporary and not the video's fault: do not use up its 3 attempts.
		$limited  = 429 === (int) $e->getCode();
		$attempts = (int) $row['attempts'] + ( $limited ? 0 : 1 );
		$retry    = $this->writer->plan_retry( $vid, $e );
		// "failed" puts the video in the queue. A dry-run must not do that to a video that was not in it, and a general run does not know the mode.
		$status = ( $dry || '' !== $this->mode ) && ! in_array( $row['status'], [ 'pending', 'processing', 'failed' ], true ) ? $row['status'] : 'failed';
		$this->update( (int) $row['id'], [ 'status' => $status, 'attempts' => $attempts, 'error' => mb_substr( "[{$this->step}] " . $e->getMessage(), 0, 500 ) ] );
		Logger::error(
			'process_failed',
			"Could not process the video, failed at step {$this->step}: " . $e->getMessage() . $retry,
			$vid,
			Logger::exception_context( $e, [ 'step' => $this->step, 'attempt' => $attempts, 'action_needed' => '' === $retry && ( $limited ? ! $dry : $attempts >= self::MAX_ATTEMPTS ), 'mode' => $ai ? 'ai' : 'plain', 'dry_run' => $dry ] )
		);
	}

	/** Text for the "error" column of a video, or null when there is nothing to say. */
	private static function notes( array ...$lists ): ?string {
		$notes = array_merge( ...$lists );
		return $notes ? mb_substr( implode( '; ', $notes ), 0, 900 ) : null;
	}

	/** @param array<string,int> $posts "ID #12, EN #13" */
	private static function post_list( array $posts ): string {
		return implode( ', ', array_map( static fn( $lang, $pid ) => strtoupper( $lang ) . " #{$pid}", array_keys( $posts ), $posts ) );
	}

	/**
	 * Admin note about languages that could not be written. A dry-run stores no article, so the
	 * "Create missing languages" button does not exist there.
	 *
	 * @param array<string,string> $failed lang => error.
	 */
	public static function failed_languages_note( array $failed, bool $dry ): string {
		if ( ! $failed ) {
			return '';
		}
		$list = implode( ', ', array_map( fn( $l, $m ) => strtoupper( $l ) . " ({$m})", array_keys( $failed ), $failed ) );
		$next = $dry
			? 'Try again with "Dry-run", or go straight to "Create article (AI)": every language is written again.'
			: 'Use the "Create missing languages" button.';
		return "Languages that could not be created: {$list}. {$next}";
	}

	/** Language written from the transcript: the transcript's language if it is a target, else the first target. */
	public static function primary( string $transcript_lang, array $targets ): string {
		$iso = substr( strtolower( $transcript_lang ), 0, 2 );
		return in_array( $iso, $targets, true ) ? $iso : (string) reset( $targets );
	}

	/** @return string[] $langs with $primary moved to the front. */
	public static function primary_first( string $primary, array $langs ): array {
		return array_values( array_unique( array_merge( in_array( $primary, $langs, true ) ? [ $primary ] : [], $langs ) ) );
	}

	private function budget_notice( int $left ): void {
		$u = Usage::month();
		Logger::warning( 'budget_exceeded', sprintf( 'The monthly AI token limit was reached (%s of %s tokens). %d videos wait until next month, or raise the limit in Settings > AI and prompt.', number_format_i18n( $u['in'] + $u['out'] ), number_format_i18n( Usage::budget() ), $left ), '', $u );
	}

	/* ---------- Complete missing languages ---------- */

	/**
	 * Create articles for missing languages on videos that already have an article.
	 *
	 * @param string   $only  A specific video ID, or empty for every video with missing languages.
	 * @param string[] $langs Requested languages (empty = every missing target language).
	 * @param int      $limit Videos left (continuation). 0 = "max videos per run" setting.
	 * @return array<string,int> stats: completed, skipped, failed.
	 */
	public function run_complete( string $only = '', array $langs = [], int $limit = 0 ): array {
		[ $stats ] = $this->locked(
			'complete',
			false,
			$only,
			function ( array &$stats ) use ( $only, $langs, $limit ): bool {
				global $wpdb;
				$targets = $langs ?: Languages::targets();
				$t       = Db::table( 'videos' );

				if ( '' !== $only ) {
					$rows = array_filter( [ Db::video( $only ) ] );
				} else {
					// Skip heavy columns (transcript, payload): only needed for videos actually processed, fetched in complete_one().
					$rows = (array) $wpdb->get_results( "SELECT id, video_id, title, posts_json, post_id_id, post_id_en FROM {$t} WHERE status IN ('published','scheduled','drafted') AND ( posts_json IS NOT NULL OR post_id_id > 0 OR post_id_en > 0 ) ORDER BY updated_at ASC, id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
					$rows = array_values( array_filter( $rows, fn( $r ) => Languages::posts_map( $r ) && Languages::missing( $targets, Languages::posts_map( $r ) ) ) );
					$rows = self::usable( $rows, false );
					$rows = array_slice( $rows, 0, $limit ?: max( 1, (int) Settings::get( 'max_videos_per_run' ) ) );
				}

				Logger::info( 'complete_start', 'Completing languages (' . implode( ', ', $targets ) . ') for ' . ( '' === $only ? count( $rows ) . ' videos' : "video {$only}" ) . '.' );
				Progress::merge( [ 'total' => count( $rows ), 'message' => $rows ? 'Completing missing languages...' : 'Every video already has all target languages.' ] );

				$this->each_article( $rows, 'Completing languages', fn( $row ) => $this->complete_one( $row, $targets ), $stats );
				Logger::info( 'complete_end', 'Completing languages finished.', '', $stats );
				return true;
			}
		);
		return $stats;
	}

	/**
	 * Runs $work for every video until the AI budget or the time of this request is used up.
	 *
	 * @param callable(array $row): string $work Returns the result to count in $stats.
	 */
	private function each_article( array $rows, string $label, callable $work, array &$stats ): void {
		$total = count( $rows );
		foreach ( array_values( $rows ) as $i => $row ) {
			if ( Usage::exceeded() ) {
				$this->budget_notice( $total - $i );
				return;
			}
			if ( $i > 0 && $this->out_of_time() ) {
				$this->paused = true;
				return;
			}
			Lock::touch();
			Progress::merge( [ 'processed' => $i, 'message' => "{$label}: " . ( $row['title'] ?: $row['video_id'] ) ] );
			$status = $work( $row );
			if ( $this->paused ) {
				return;
			}
			$this->video_done( (string) $row['video_id'], $total - $i - 1 );
			$stats[ $status ] = ( $stats[ $status ] ?? 0 ) + 1;
			Progress::merge( [ 'processed' => $i + 1, 'stats' => $stats ] );
		}
	}

	/** @return string completed | skipped | failed */
	private function complete_one( array $row, array $targets ): string {
		$vid = (string) $row['video_id'];
		$id  = (int) $row['id'];
		if ( $this->starts > 1 && null !== Post_Sync::adopt( $row ) ) { // The dead process may have created posts it could not store.
			$row = Db::video( $vid ) ?? $row;
		}
		$posts = Languages::posts_map( $row );

		$missing = Languages::missing( $targets, $posts );
		$live    = Publisher::live( $posts );
		if ( ! $missing || ! $live ) {
			return 'skipped';
		}

		$this->writer->retries = true;

		$this->step = 'provider';
		try {
			$row      = Article_Writer::with_details( Db::video( $vid ) ?? $row ); // Full row (transcript, payload, tokens) only for videos being processed.
			$provider = Provider_Factory::make();

			// The transcript stays the reference (fetched if missing and Supadata is enabled).
			$transcript = '';
			try {
				$transcript = Transcripts::ensure( $row )['text'];
			} catch ( \Throwable $e ) {
				Logger::warning( 'transcript_failed', 'Could not fetch the transcript (skipped, the source article is used): ' . $e->getMessage(), $vid, Logger::exception_context( $e ) );
			}

			$this->step = 'source_article';
			$source = $this->source_article( $live );
			if ( ! $source ) {
				throw new \RuntimeException( 'The source article was not found.' );
			}

			$this->step = 'generate_ai';
			$min  = Settings::min_words();
			[ $articles, $usage, $model, , $failed ] = $this->writer->write( $provider, $row, $transcript, $min, $missing, $source );

			$this->step = 'quality_gate';
			$soft = Article_Writer::problems( $articles, $min, $row );

			$this->step = 'publish';
			$res  = $this->publisher->publish_missing( $row, $articles, $posts, (bool) $soft, (int) $posts[ $source['lang'] ] );
			foreach ( $res['new'] as $pid ) {
				Publisher::stamp_model( (int) $pid, $model );
			}

			$missed = $failed ? [ 'Languages that could not be created: ' . strtoupper( implode( ', ', array_keys( $failed ) ) ) ] : [];
			$this->update(
				$id,
				[
					'tokens_in'  => (int) $row['tokens_in'] + $usage['in'],
					'tokens_out' => (int) $row['tokens_out'] + $usage['out'],
					'model'      => substr( $model, 0, 100 ),
					'error'      => self::notes( $soft, $res['warnings'], $missed ),
				] + Languages::db_columns( $res['posts'] )
			);

			$summary = self::post_list( $res['new'] );
			if ( $soft ) {
				Logger::warning( 'quality_gate', 'The additional languages failed the quality gate and were saved as drafts: ' . implode( '; ', $soft ), $vid, [ 'posts' => $res['new'] ] );
			} else {
				Logger::info( 'languages_completed', "Languages completed ({$res['status']}): {$summary}.", $vid );
			}
			return 'completed';
		} catch ( Paused $e ) {
			$this->paused = true;
			return 'paused';
		} catch ( \Throwable $e ) {
			// Video status is left unchanged: already published articles stay safe.
			$this->update( $id, [ 'error' => mb_substr( "Completing languages failed [{$this->step}]: " . $e->getMessage(), 0, 500 ) ] );
			Logger::error( 'complete_failed', 'Could not complete languages (' . implode( ', ', $missing ) . "), failed at step {$this->step}: " . $e->getMessage(), $vid, Logger::exception_context( $e, [ 'step' => $this->step, 'languages' => $missing ] ) );
			return 'failed';
		}
	}

	/* ---------- Refresh articles written with an older prompt ---------- */

	/**
	 * Rewrite published AI articles whose prompt version is older than Prompt::VERSION, in place.
	 *
	 * @param string $only  A specific video ID, or empty for the oldest outdated videos (max videos per run).
	 * @param int    $limit Videos left (continuation). 0 = "max videos per run" setting.
	 * @return array<string,int> stats: refreshed, refreshed_partly, skipped, failed.
	 */
	public function run_refresh( string $only = '', int $limit = 0 ): array {
		[ $stats ] = $this->locked(
			'refresh',
			false,
			$only,
			function ( array &$stats ) use ( $only, $limit ): bool {
				$rows = '' !== $only ? array_filter( [ Db::video( $only ) ] ) : self::outdated( $limit ?: max( 1, (int) Settings::get( 'max_videos_per_run' ) ) );

				Logger::info( 'refresh_start', 'Updating ' . ( '' === $only ? count( $rows ) . ' articles' : "the articles of video {$only}" ) . ' to prompt ' . Prompt::VERSION . '.' );
				Progress::merge( [ 'total' => count( $rows ), 'message' => $rows ? 'Updating old articles...' : 'Every AI article already uses the latest prompt.' ] );

				$this->each_article( $rows, 'Updating', fn( $row ) => $this->refresh_one( $row, '' !== $only ), $stats );
				Logger::info( 'refresh_end', 'Updating articles finished.', '', $stats );
				return true;
			}
		);
		return $stats;
	}

	/**
	 * Videos with at least one article that is not in the trash (and, with $skip_edited, not changed by hand).
	 *
	 * @param array[] $rows Rows with the columns of Languages::posts_map().
	 */
	private static function usable( array $rows, bool $skip_edited ): array {
		global $wpdb;
		if ( ! $rows ) {
			return [];
		}
		$edited  = $skip_edited ? 'OR e.meta_id IS NOT NULL' : '';
		$blocked = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_shortsmith_video_id' LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s WHERE p.post_status = 'trash' {$edited}", Manual_Edits::META ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_values( array_filter( $rows, static fn( $r ) => array_diff( Languages::posts_map( $r ), $blocked ) ) );
	}

	/** Articles an update may rewrite. Text changed by hand is only replaced when the admin asked for this video. */
	private static function rewritable( array $posts, bool $requested ): array {
		$live = Publisher::live( $posts );
		return $requested ? $live : array_diff_key( $live, Manual_Edits::of( $live ) );
	}

	/** AI-made videos with articles written by an older prompt version. Last tried goes last, so failing ones never block the rest. */
	public static function outdated( int $limit ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, video_id, title, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . " WHERE status IN ('published','scheduled','drafted') AND model <> '' AND prompt_version <> %s ORDER BY updated_at ASC, id ASC", Prompt::VERSION ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_slice( self::usable( $rows, true ), 0, $limit );
	}

	public static function outdated_count(): int {
		return count( self::outdated( PHP_INT_MAX ) );
	}

	/** @return string refreshed | refreshed_partly | skipped | failed */
	private function refresh_one( array $row, bool $requested ): string {
		$vid   = (string) $row['video_id'];
		$id    = (int) $row['id'];
		$posts = self::rewritable( Languages::posts_map( $row ), $requested );
		if ( ! $posts ) {
			return 'skipped';
		}
		$this->writer->retries = false;

		$this->step = 'transcript';
		try {
			$row        = Article_Writer::with_details( Db::video( $vid ) ?? $row );
			$transcript = Transcripts::ensure( $row );
			if ( '' === $transcript['text'] ) {
				throw new Config_Error( 'No transcript available (the Supadata API key is empty).' );
			}

			$this->step = 'generate_ai';
			$provider = Provider_Factory::make();
			$min      = Settings::min_words();
			$langs    = self::primary_first( self::primary( $transcript['lang'], array_keys( $posts ) ), array_keys( $posts ) );
			[ $articles, $usage, $model, , $failed ] = $this->writer->write( $provider, $row, $transcript['text'], $min, $langs );

			// A live article is only replaced by a version that passes the gate.
			$this->step = 'quality_gate';
			$good = [];
			$soft = [];
			foreach ( $articles as $lang => $art ) {
				$issues = Article_Writer::problems( [ $lang => $art ], $min, $row );
				if ( $issues ) {
					$soft = array_merge( $soft, $issues );
				} else {
					$good[ $lang ] = $art;
				}
			}
			if ( ! $good ) {
				throw new \RuntimeException( 'Every new version failed the quality gate, the old articles were kept: ' . implode( '; ', $soft ) );
			}

			$this->step = 'publish';
			$posts = self::rewritable( $posts, $requested ); // Again: an article can be edited while the AI writes.
			if ( ! $posts ) {
				return 'skipped';
			}
			$updated = $this->publisher->update_posts( $row, array_intersect_key( $good, $posts ), $posts );
			foreach ( $updated as $pid ) {
				Publisher::stamp_model( (int) $pid, $model );
			}

			// The version is only bumped when every language that may be rewritten was refreshed, so the rest is retried next time.
			$complete = count( $updated ) === count( $posts );
			$notes    = array_merge( $soft, $failed ? [ 'Failed: ' . strtoupper( implode( ', ', array_keys( $failed ) ) ) ] : [] );
			$this->update(
				$id,
				[
					'payload'    => wp_json_encode( $articles, JSON_UNESCAPED_UNICODE ),
					'model'      => substr( $model, 0, 100 ),
					'tokens_in'  => (int) $row['tokens_in'] + $usage['in'],
					'tokens_out' => (int) $row['tokens_out'] + $usage['out'],
					'error'      => $notes ? mb_substr( 'Articles partly updated: ' . implode( '; ', $notes ), 0, 900 ) : null,
				] + ( $complete ? [ 'prompt_version' => Prompt::VERSION ] : [] )
			);
			Logger::info( 'article_refreshed', 'Articles updated to prompt ' . Prompt::VERSION . ': ' . self::post_list( $updated ) . '.', $vid );
			return $complete ? 'refreshed' : 'refreshed_partly';
		} catch ( Paused $e ) {
			$this->paused = true;
			return 'paused';
		} catch ( \Throwable $e ) {
			// Status and live posts stay unchanged.
			$this->update( $id, [ 'error' => mb_substr( "Updating the articles failed [{$this->step}]: " . $e->getMessage(), 0, 500 ) ] );
			Logger::error( 'refresh_failed', "Could not update the articles, failed at step {$this->step}: " . $e->getMessage(), $vid, Logger::exception_context( $e, [ 'step' => $this->step ] ) );
			return 'failed';
		}
	}

	/**
	 * Source article for completing languages: the article as it is on the site now, with the changes made by hand,
	 * but without the embed, FAQ, related links, AI note, and block editor comments.
	 */
	private function source_article( array $posts ): ?array {
		foreach ( $posts as $lang => $pid ) {
			$post = get_post( (int) $pid );
			if ( ! $post ) {
				continue;
			}
			$html = (string) $post->post_content;
			$faq  = Publisher::read_faq( $html );
			$html = preg_replace( '/<!--.*?-->/s', '', $html ) ?? $html;
			$html = preg_replace( '/\[shortsmith_video[^\]]*\]/', '', $html ) ?? $html;
			$html = preg_replace( '#<section class="shortsmith-(faq|related)">.*?</section>#s', '', $html ) ?? $html;
			$html = preg_replace( '#<p class="shortsmith-ai-note">.*?</p>#s', '', $html ) ?? $html;
			return Article_Writer::as_source( (string) $lang, [ 'title' => (string) $post->post_title, 'content_html' => trim( $html ), 'faq' => $faq, 'categories' => array_values( Terms::of_post( (int) $pid, 'category' ) ) ] );
		}
		return null;
	}

	private function watch(): void {
		try {
			( new Video_Watch() )->check();
		} catch ( \Throwable $e ) {
			Logger::error( 'watch_failed', 'Checking the published videos failed: ' . $e->getMessage(), '', Logger::exception_context( $e ) );
		}
	}

	private function summary( array $stats, bool $dry, bool $continues = false ): void {
		if ( ! $stats ) {
			return;
		}
		$lines = [];
		foreach ( $stats as $status => $n ) {
			$lines[] = "- {$status}: {$n}";
		}
		$head = $dry ? 'Dry-run summary' : 'Run summary';
		Logger::warning( 'run_summary', $head . ( $continues ? ' (partial, the rest of the queue continues automatically)' : '' ) . ":\n" . implode( "\n", $lines ), '', $stats );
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
}

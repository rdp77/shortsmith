<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Writes the article of one video with AI: one language per call, each revised at most once. */
class Article_Writer {
	/** Whether a temporary failure plans another try. Not for a dry-run (the retry would publish) or an update of old articles. */
	public bool $retries = false;

	/** @var array<string,array<string,array>> video ID => language => draft or error, see write(). */
	public array $drafts = [];

	/**
	 * @param \Closure $out_of_time Whether the rest must wait for a new request.
	 * @param \Closure $checkpoint  Stores $drafts, called after every step.
	 */
	public function __construct( private \Closure $out_of_time, private \Closure $checkpoint ) {}

	/** Plans another try after a temporary failure. @return string Note for the log, '' when nothing was planned. */
	public function plan_retry( string $vid, \Throwable $e ): string {
		return $this->retries && Failure::temporary( $e ) && Scheduler::retry_later( $vid ) ? ' It is tried again in about ' . Scheduler::RETRY_HOURS . ' hours.' : '';
	}

	/**
	 * Video description and tags give the AI context beyond a short transcript. Rows from before
	 * v0.7 have none (NULL): fetch them once (1 quota unit). Failure only loses context, never the video.
	 */
	public static function with_details( array $row ): array {
		$key = (string) Settings::get( 'youtube_api_key' );
		if ( ! array_key_exists( 'description', $row ) || null !== $row['description'] || '' === $key ) {
			return $row;
		}
		$vid = (string) $row['video_id'];
		try {
			$det = Youtube::fetch_details( [ $vid ], $key )[ $vid ] ?? [ 'description' => '', 'tags' => '' ];
			$row = [ 'description' => $det['description'], 'yt_tags' => $det['tags'] ] + $row;
			Db::update( 'videos', [ 'description' => $row['description'], 'yt_tags' => $row['yt_tags'] ], [ 'id' => (int) $row['id'] ] );
		} catch ( \Throwable $e ) {
			Logger::warning( 'details_failed', 'Could not fetch the video description, the article is written from the transcript only: ' . $e->getMessage(), $vid, Logger::exception_context( $e ) );
		}
		return $row;
	}

	/**
	 * Write one article per language, one AI call (plus an optional rewrite) each, so a long output never gets cut
	 * and a problem in one language never forces rewriting the others.
	 * Without $source, the first language is written from the transcript and becomes the source of the rest.
	 * Only that first article is required: a failure in any other language is reported in $failed, so the
	 * video can still be published and the language completed later.
	 *
	 * @param string[]   $langs  First = written from the transcript (when $source is null).
	 * @param array|null $source Existing source article (complete languages mode): every language is optional.
	 * Every draft and every final version is stored with the job. When the request ran long enough the rest is left to
	 * a new request, and when the process dies only the unfinished AI call is repeated.
	 *
	 * @return array{0:array,1:array{in:int,out:int},2:string,3:bool,4:array<string,string>} [articles, tokens, model, rewritten, failed lang => error]
	 * @throws Paused When the rest continues in a new request.
	 * @throws \Throwable When the required first article fails, or every language fails.
	 */
	public function write( Provider $provider, array $row, string $transcript, int $min, array $langs, ?array $source = null ): array {
		$articles = [];
		$usage    = [ 'in' => 0, 'out' => 0 ];
		$model    = '';
		$rewrote  = false;
		$failed   = [];
		$last     = null;
		$vid      = (string) $row['video_id'];
		$title    = $row['title'] ?: $vid;
		$worked   = false; // At least one step per request, otherwise a slow start would pause forever.

		foreach ( $langs as $lang ) {
			$name  = Languages::name( $lang );
			$draft = $this->drafts[ $vid ][ $lang ] ?? null;
			while ( ! $draft || ! $draft['done'] ) {
				if ( $worked && ( $this->out_of_time )() ) {
					Logger::info( 'job_paused', "Time limit per request reached, the {$name} version continues in a new request.", $vid );
					throw new Paused();
				}
				$worked = true;
				Lock::touch();
				Progress::merge( [ 'message' => ( $draft ? "AI is revising the draft in {$name}: " : "AI is writing in {$name}: " ) . $title ] );
				try {
					$draft = $draft
						? $this->revise( $provider, $row, $transcript, $min, $lang, $source, $draft )
						: $this->draft( $provider, $row, $transcript, $min, $lang, $source );
				} catch ( \Throwable $e ) {
					if ( null === $source ) {
						throw $e;
					}
					$last  = $e;
					$retry = $this->plan_retry( $vid, $e );
					$draft = [ 'done' => true, 'error' => mb_substr( $e->getMessage(), 0, 150 ) . $retry ];
					Logger::warning( 'language_failed', "The {$name} version could not be created: " . $e->getMessage(), $vid, Logger::exception_context( $e, [ 'lang' => $lang, 'action_needed' => $this->retries && 429 === (int) $e->getCode() && '' === $retry ] ) );
				}
				$this->drafts[ $vid ][ $lang ] = $draft;
				( $this->checkpoint )();
				if ( $draft['done'] && ! isset( $draft['error'] ) ) {
					Logger::info( 'language_written', "AI finished writing the {$name} version" . ( $draft['rewrote'] ? ' (with 1 revision)' : '' ) . '.', $vid );
				}
			}
			if ( isset( $draft['error'] ) ) {
				$failed[ $lang ] = $draft['error'];
				continue;
			}
			$articles[ $lang ] = $draft['article'];
			$model             = $draft['model'];
			$usage['in']      += $draft['usage']['in'];
			$usage['out']     += $draft['usage']['out'];
			$rewrote           = $rewrote || $draft['rewrote'];
			$source            = $source ?? self::as_source( $lang, $draft['article'] );
		}

		if ( ! $articles && $failed ) {
			throw $last ?? new \RuntimeException( implode( '; ', $failed ) );
		}
		return [ $articles, $usage, $model, $rewrote, $failed ];
	}

	/** Article => source shape used by the prompt in translation mode. */
	public static function as_source( string $lang, array $a ): array {
		return [ 'lang' => $lang, 'title' => $a['title'], 'content_html' => $a['content_html'], 'faq' => $a['faq'], 'categories' => $a['categories'] ?? [] ];
	}

	/**
	 * First version of one language.
	 *
	 * @param array|null $source Source article (translation mode).
	 * @return array{article:array,usage:array{in:int,out:int},model:string,rewrote:bool,done:bool} done false = revise() must run.
	 */
	private function draft( Provider $provider, array $row, string $transcript, int $min, string $lang, ?array $source ): array {
		$opts  = [ 'langs' => [ $lang ], 'source' => $source ];
		$res   = $provider->generate( $row, $transcript, '', $opts );
		$usage = $res['usage'];
		try {
			$parsed = self::parse_output( $res, [ $lang ], $row );
		} catch ( \RuntimeException $e ) { // Models return broken JSON now and then; the same request usually works the second time.
			$res          = $provider->generate( $row, $transcript, '', $opts );
			$usage['in']  += $res['usage']['in'];
			$usage['out'] += $res['usage']['out'];
			$parsed       = self::parse_output( $res, [ $lang ], $row );
		}
		return [
			'article' => $parsed[ $lang ],
			'usage'   => $usage,
			'model'   => $res['model'],
			'rewrote' => false,
			'done'    => ! self::problems( $parsed, $min, $row ),
		];
	}

	/**
	 * One revision of a draft with quality gate problems (too short, structure, missing focus keyword, FAQ count, etc.).
	 * Revising (instead of starting over) keeps what was good and makes reaching the length easier.
	 *
	 * @return array Same shape as draft(), always done.
	 */
	private function revise( Provider $provider, array $row, string $transcript, int $min, string $lang, ?array $source, array $draft ): array {
		$draft['done'] = true;
		$issues        = self::problems( [ $lang => $draft['article'] ], $min, $row );
		$feedback = 'Draf sebelumnya bermasalah: ' . implode( '; ', $issues ) . ".\nPerbaiki draf di bawah, jangan mulai dari nol: isi minimal {$min} kata (kembangkan bagian yang tipis sesuai aturan 1b, tambah bagian <h2> bila perlu), paragraf pembuka tanpa heading dengan focus keyword di kalimat pertama, focus keyword persis di judul (ganti dengan frasa lain bila sudah dipakai artikel lain), 4-6 bagian <h2>, <h3> hanya di dalam <h2>, FAQ 3-5 item, tanpa mengarang fakta spesifik.\n<draft>\n" . wp_json_encode( [ $lang => $draft['article'] ], JSON_UNESCAPED_UNICODE ) . "\n</draft>";
		try {
			$res    = $provider->generate( $row, $transcript, $feedback, [ 'langs' => [ $lang ], 'source' => $source ] );
			$parsed = self::parse_output( $res, [ $lang ], $row );
			$draft['usage']['in']  += $res['usage']['in'];
			$draft['usage']['out'] += $res['usage']['out'];
			if ( count( self::problems( $parsed, $min, $row ) ) <= count( $issues ) ) {
				$draft = [ 'article' => $parsed[ $lang ], 'model' => $res['model'], 'rewrote' => true ] + $draft;
			}
		} catch ( \Throwable $e ) {
			if ( '' !== $this->plan_retry( (string) $row['video_id'], $e ) ) {
				throw $e; // Better a finished article in a few hours than a weak draft now.
			}
			Logger::warning( 'rewrite_failed', 'The rewrite failed, using the first draft: ' . $e->getMessage(), (string) $row['video_id'], Logger::exception_context( $e, [ 'draft_issues' => $issues ] ) );
		}
		return $draft;
	}

	/** Parse an AI answer. An unusable answer is logged in full, otherwise there is no way to tell what broke it. */
	private static function parse_output( array $res, array $langs, array $row ): array {
		try {
			return Output_Parser::parse( $res['text'], $langs );
		} catch ( \RuntimeException $e ) {
			Logger::warning( 'output_invalid', $e->getMessage(), (string) $row['video_id'], [ 'langs' => $langs, 'model' => $res['model'], 'usage' => $res['usage'], 'response' => $res['text'] ] );
			throw $e;
		}
	}

	/** @return string[] all quality gate problems across all languages. $ai false = FAQ, structure, keyword, and original title not required. */
	public static function problems( array $parsed, int $min, array $row, bool $ai = true ): array {
		$all = [];
		foreach ( $parsed as $lang => $art ) {
			$used = $ai ? Keywords::used( (string) $lang, (string) $row['video_id'] ) : [];
			$all  = array_merge( $all, Quality_Gate::check( $art, (string) $lang, $min, $ai, (string) $row['title'], $used ) );
		}
		return $all;
	}
}

<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Admin {
	const NONCE = 'shortsmith_action';

	/** Video status => [label, tone]. */
	const STATUS = [
		'pending'          => [ 'Waiting', 'neutral' ],
		'processing'       => [ 'Processing', 'info' ],
		'needs_transcript' => [ 'Needs transcript', 'warn' ],
		'published'        => [ 'Published', 'success' ],
		'scheduled'        => [ 'Scheduled', 'info' ],
		'drafted'          => [ 'Draft', 'warn' ],
		'dryrun'           => [ 'Dry-run', 'info' ],
		'failed'           => [ 'Failed', 'danger' ],
		'duplicate'        => [ 'Duplicate', 'danger' ],
		'skipped'          => [ 'Skipped', 'neutral' ],
	];

	/** Log level => [label, tone]. */
	const LEVELS = [
		'info'    => [ 'Info', 'neutral' ],
		'warning' => [ 'Warning', 'warn' ],
		'error'   => [ 'Error', 'danger' ],
	];

	/** Uniform badge for every list. Tone: neutral, info, success, warn, danger. */
	public static function badge( string $label, string $tone = 'neutral', string $title = '' ): string {
		return '<span class="ss-badge ss-badge--' . esc_attr( $tone ) . '"' . ( '' !== $title ? ' title="' . esc_attr( $title ) . '"' : '' ) . '>' . esc_html( $label ) . '</span>';
	}

	public static function status_badge( string $status ): string {
		[ $label, $tone ] = self::STATUS[ $status ] ?? [ $status, 'neutral' ];
		return self::badge( $label, $tone );
	}

	public static function level_badge( string $level ): string {
		[ $label, $tone ] = self::LEVELS[ $level ] ?? [ $level, 'neutral' ];
		return self::badge( $label, $tone );
	}

	/** One article language: status badge, edit and view links, categories, and tags, or a "missing" marker. */
	public static function lang_badge( string $code, int $post_id ): string {
		$label = strtoupper( $code );
		$lang  = Languages::name( $code );
		$edit  = $post_id > 0 ? get_edit_post_link( $post_id ) : '';
		if ( ! $edit ) {
			return '<span class="ss-lang ss-lang--missing" title="' . esc_attr( $lang . ' not created yet' ) . '">' . esc_html( $label ) . '<small>missing</small></span>';
		}

		$st   = (string) get_post_status( $post_id );
		$tone = [ 'publish' => 'success', 'future' => 'info', 'draft' => 'warn', 'pending' => 'warn', 'private' => 'neutral' ][ $st ] ?? 'neutral';
		$name = [ 'publish' => 'published', 'future' => 'scheduled', 'draft' => 'draft' ][ $st ] ?? $st;
		$html = '<span class="ss-lang ss-lang--' . esc_attr( $tone ) . '" title="' . esc_attr( "{$lang} - {$name}" ) . '">' . esc_html( $label ) . '<small>#' . (int) $post_id . '</small></span>';
		$html .= self::article_link( $edit, 'Edit', $lang );
		if ( 'trash' !== $st ) { // A trashed post has no page to open.
			$live  = in_array( $st, [ 'publish', 'private' ], true );
			$html .= self::article_link( (string) ( $live ? get_permalink( $post_id ) : get_preview_post_link( $post_id ) ), $live ? 'View' : 'Preview', $lang );
		}
		$search = Search_Console::enabled() ? Search_Console::stored()['posts'][ $post_id ] ?? null : null;
		if ( $search ) {
			$html .= '<div class="ss-sub ss-article__terms"><strong>Google, 28 days:</strong> ' . esc_html( Search_Console::text( $search ) ) . '</div>';
		}
		return '<div class="ss-article">' . $html . self::term_line( 'Categories', $post_id, 'category' ) . self::term_line( 'Tags', $post_id, 'post_tag' ) . '</div>';
	}

	private static function term_line( string $label, int $post_id, string $taxonomy ): string {
		return '<div class="ss-sub ss-article__terms"><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( implode( ', ', Terms::of_post( $post_id, $taxonomy ) ) ?: '-' ) . '</div>';
	}

	/** Opens in a new tab, so the video list stays where it is. */
	private static function article_link( string $url, string $label, string $lang ): string {
		return '<a class="button button-small" href="' . esc_url( $url ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( "{$label} the {$lang} article (new tab)" ) . '">' . esc_html( $label ) . '</a>';
	}

	const AUTHOR_NAME = 'rdp77';
	const AUTHOR_URL  = 'https://ravidwiputra.com';

	public static function boot(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'assets' ] );
		add_filter( 'admin_footer_text', [ self::class, 'footer_text' ] );
		add_filter( 'plugin_row_meta', [ self::class, 'row_meta' ], 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( SHORTSMITH_FILE ), [ self::class, 'action_links' ] );

		foreach ( [ 'save_settings', 'to_draft', 'release', 'save_transcript', 'mark_type', 'dismiss_change' ] as $action ) {
			add_action( 'admin_post_shortsmith_' . $action, [ self::class, 'handle_' . $action ] );
		}
	}

	private static function is_our_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && false !== strpos( (string) $screen->id, 'shortsmith' );
	}

	public static function assets( string $hook ): void {
		if ( false === strpos( $hook, 'shortsmith' ) ) {
			return;
		}
		wp_enqueue_style( 'shortsmith-admin', SHORTSMITH_URL . 'assets/admin.css', [], SHORTSMITH_VERSION );
		wp_enqueue_script( 'shortsmith-admin', SHORTSMITH_URL . 'assets/admin.js', [], SHORTSMITH_VERSION, true );
		wp_localize_script( 'shortsmith-admin', 'SS', [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( Ajax::NONCE ) ] );
	}

	public static function menu(): void {
		add_menu_page( 'Shortsmith', 'Shortsmith', 'manage_options', 'shortsmith', [ self::class, 'page_videos' ], 'dashicons-video-alt3', 58 );
		add_submenu_page( 'shortsmith', 'Videos', 'Videos', 'manage_options', 'shortsmith', [ self::class, 'page_videos' ] );
		add_submenu_page( 'shortsmith', 'Settings', 'Settings', 'manage_options', 'shortsmith-settings', [ self::class, 'page_settings' ] );
		add_submenu_page( 'shortsmith', 'Log', 'Log', 'manage_options', 'shortsmith-logs', [ self::class, 'page_logs' ] );
		add_submenu_page( 'shortsmith', 'Changelog', 'Changelog', 'manage_options', 'shortsmith-changelog', [ self::class, 'page_changelog' ] );
	}

	public static function footer_text( $text ) {
		if ( ! self::is_our_screen() ) {
			return $text;
		}
		return 'Shortsmith v' . esc_html( SHORTSMITH_VERSION ) . ' by <a href="' . esc_url( self::AUTHOR_URL ) . '" target="_blank" rel="noopener">' . esc_html( self::AUTHOR_NAME ) . '</a> (' . esc_html( preg_replace( '#^https?://#', '', self::AUTHOR_URL ) ) . ') &middot; <a href="' . esc_url( admin_url( 'admin.php?page=shortsmith-changelog' ) ) . '">Changelog</a>';
	}

	public static function row_meta( $links, $file ) {
		if ( plugin_basename( SHORTSMITH_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=shortsmith-changelog' ) ) . '">Changelog</a>';
		}
		return $links;
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=shortsmith-settings' ) ) . '">Settings</a>' );
		return $links;
	}

	/* ---------- Notices ---------- */

	public static function notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$msgs = [];

		$mig = get_option( Migrator::OPTION_ERROR );
		if ( $mig ) {
			$msgs[] = [ 'error', 'Database migration failed: ' . $mig ];
		}
		$keys = Settings::missing_secrets();
		if ( $keys ) {
			$msgs[] = [ 'error', 'These keys are empty or cannot be read: ' . implode( ', ', $keys ) . '. Enter them again in Shortsmith > Settings.' ];
		}
		$mail = get_transient( 'shortsmith_mail_failed' );
		if ( $mail ) {
			$msgs[] = [ 'error', 'Notification email could not be sent: ' . $mail . '. Check the SMTP settings.' ];
		}
		if ( Settings::get( 'enabled' ) ) {
			$born    = (int) get_option( 'shortsmith_activated_at', time() );
			$attempt = (int) get_option( 'shortsmith_last_attempt', 0 ) ?: $born;
			$success = (int) get_option( 'shortsmith_last_run', 0 ) ?: $born;
			$limit   = 8 * DAY_IN_SECONDS;
			if ( time() - $attempt > $limit ) {
				$msgs[] = [ 'warning', 'The Shortsmith cron has not run for more than 8 days. Make sure WP-Cron or the server cron is active.' ];
			} elseif ( time() - $success > $limit ) {
				$msgs[] = [ 'warning', 'The Shortsmith cron is running, but there has been no successful run for more than 8 days. Check the Shortsmith log for the latest error.' ];
			}
		}

		if ( ( self::is_our_screen() || 'plugins' === ( get_current_screen()->id ?? '' ) ) && Copies::others() ) {
			$msgs[] = [ 'warning', 'There are other copies of this plugin in the folder ' . implode( ', ', Copies::others() ) . '. The running version is ' . SHORTSMITH_VERSION . '. Delete the other copies in the Plugins menu; your settings and video list are kept.' ];
		}

		foreach ( $msgs as [ $type, $text ] ) {
			printf( '<div class="notice notice-%s"><p><strong>Shortsmith:</strong> %s</p></div>', esc_attr( $type ), esc_html( $text ) );
		}

		if ( isset( $_GET['shortsmith_msg'] ) && self::is_our_screen() ) { // phpcs:ignore WordPress.Security.NonceVerification
			printf( '<div class="notice notice-success is-dismissible ss-notice"><p>%s</p></div>', esc_html( sanitize_text_field( wp_unslash( $_GET['shortsmith_msg'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	/* ---------- Handlers ---------- */

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( self::NONCE );
	}

	private static function back( string $page, string $msg, string $hash = '' ): void {
		// Actions in the video list return to the same tab and page number.
		$from = 'shortsmith' === $page ? wp_get_referer() : false;
		$url  = add_query_arg( [ 'page' => $page, 'shortsmith_msg' => $msg ], $from ?: admin_url( 'admin.php' ) );
		wp_safe_redirect( $url . $hash );
		exit;
	}

	public static function handle_save_settings(): void {
		self::guard();
		$raw = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		Settings::save( Settings::sanitize( $raw ) );
		Scheduler::reschedule();
		$tab = isset( $_POST['ss_tab'] ) ? sanitize_key( wp_unslash( $_POST['ss_tab'] ) ) : '';
		self::back( 'shortsmith-settings', 'Settings saved.', $tab ? '#' . $tab : '' );
	}

	public static function handle_to_draft(): void {
		self::guard();
		global $wpdb;
		$vid = Ajax::video_id();
		$row = Db::video( $vid );
		if ( $row ) {
			self::unpublish( Languages::posts_map( $row ) );
			$wpdb->update( Db::table( 'videos' ), [ 'status' => 'drafted', 'updated_at' => Db::now() ], [ 'video_id' => $vid ] );
			Logger::info( 'pulled_to_draft', 'All articles of this video were moved to draft manually.', $vid );
		}
		self::back( 'shortsmith', 'Articles moved to draft.' );
	}

	/** Publish or schedule the draft articles of one video, for example after a wrong quality gate result. */
	public static function handle_release(): void {
		self::guard();
		$vid      = Ajax::video_id();
		$schedule = ! empty( $_POST['schedule'] );
		$row      = Db::video( $vid );
		$drafts   = $row && in_array( $row['status'], Post_Sync::SYNCED, true ) ? Publisher::drafts( Languages::posts_map( $row ) ) : [];
		if ( ! $drafts ) {
			self::back( 'shortsmith', 'Nothing was changed: this video has no draft articles.' );
		}
		try {
			$when = ( new Publisher() )->release( $drafts, $schedule );
			Db::update( 'videos', [ 'error' => null ], [ 'id' => (int) $row['id'] ] );
		} catch ( \Throwable $e ) {
			Logger::error( 'release_failed', $e->getMessage(), $vid, Logger::exception_context( $e, [ 'post_ids' => $drafts ] ) );
			self::back( 'shortsmith', 'Not every article was published or scheduled: ' . $e->getMessage() );
		}
		$langs = strtoupper( implode( ', ', array_keys( $drafts ) ) );
		$msg   = $schedule ? "Articles scheduled for {$when->format( 'Y-m-d H:i' )} ({$langs})." : "Articles published ({$langs}).";
		Logger::info( 'released', $msg . ' Done manually.', $vid, [ 'post_ids' => $drafts, 'cleared_notes' => $row['error'] ] );
		self::back( 'shortsmith', $msg );
	}

	/** Move live and scheduled articles back to draft. Trashed posts are left alone. */
	private static function unpublish( array $posts ): void {
		foreach ( $posts as $pid ) {
			if ( in_array( get_post_status( (int) $pid ), [ 'publish', 'future', 'private' ], true ) ) {
				wp_update_post( [ 'ID' => (int) $pid, 'post_status' => 'draft' ] );
			}
		}
	}

	/**
	 * Manual override of the Shorts detection. is_short is no longer NULL, so the automatic recheck leaves it alone.
	 * Existing articles are never deleted: they go to draft, and marking the video as Shorts again brings the row back as a draft.
	 */
	public static function handle_mark_type(): void {
		self::guard();
		global $wpdb;
		$vid      = Ajax::video_id();
		$is_short = ! empty( $_POST['is_short'] );
		$row      = Db::video( $vid, 'status, posts_json, post_id_id, post_id_en' );
		if ( ! $row || $is_short !== ( 'skipped' === $row['status'] ) ) {
			self::back( 'shortsmith', 'The video type was not changed: the video was not found or is already marked.' );
		}
		if ( 'processing' === $row['status'] && Lock::held() ) {
			self::back( 'shortsmith', 'The article of this video is being written. Mark it again when that is done.' );
		}
		$posts = Languages::posts_map( $row );
		$data = $is_short
			? [ 'is_short' => 1, 'status' => $posts ? 'drafted' : 'pending', 'attempts' => 0, 'error' => null ]
			: [ 'is_short' => 0, 'status' => 'skipped', 'publish_at' => null, 'error' => 'Marked manually: not a Short.' ];
		// Matching the old status: a running job may have started on this video just now.
		if ( ! $wpdb->update( Db::table( 'videos' ), $data + [ 'updated_at' => Db::now() ], [ 'video_id' => $vid, 'status' => $row['status'] ] ) ) {
			self::back( 'shortsmith', 'The video status just changed. Try again.' );
		}
		if ( ! $is_short ) {
			Jobs::remove_video( $vid );
			self::unpublish( $posts );
		}
		if ( $is_short ) {
			$msg = 'The video was marked as a Short' . ( $posts ? '. Its articles stay in draft.' : ' and is waiting to be processed.' );
		} else {
			$msg = 'The video was marked as not a Short and moved to the Skipped tab.' . ( $posts ? ' Its articles were moved to draft.' : '' );
		}
		Logger::info( 'type_marked', $msg, $vid, [ 'post_ids' => $posts ] );
		self::back( 'shortsmith', $msg );
	}

	public static function handle_save_transcript(): void {
		self::guard();
		global $wpdb;
		$vid = Ajax::video_id();
		$txt = sanitize_textarea_field( wp_unslash( $_POST['transcript'] ?? '' ) );
		$saved = $wpdb->update(
			Db::table( 'videos' ),
			[ 'transcript' => $txt, 'transcript_source' => 'manual', 'transcript_at' => Db::now(), 'updated_at' => Db::now() ],
			[ 'video_id' => $vid ]
		);
		self::back( 'shortsmith', $saved ? 'Transcript saved. Click "Create article" to process it.' : 'The transcript was not saved: the video was not found or the database refused it.' );
	}

	/** The admin looked at the new video title. The next change is flagged again. */
	public static function handle_dismiss_change(): void {
		self::guard();
		global $wpdb;
		$done = $wpdb->update( Db::table( 'videos' ), [ 'remote_state' => 'ok', 'updated_at' => Db::now() ], [ 'video_id' => Ajax::video_id(), 'remote_state' => 'changed' ] );
		self::back( 'shortsmith', $done ? 'The title change was dismissed.' : 'Nothing was changed: this video has no title change.' );
	}

	/* ---------- Shared components ---------- */

	private static function hero( string $title, string $subtitle ): void {
		echo '<header class="ss-hero"><div class="ss-hero__text"><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $subtitle ) . '</p></div>';
		echo '<div class="ss-hero__meta"><span class="ss-chip">v' . esc_html( SHORTSMITH_VERSION ) . '</span>';
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=shortsmith-changelog' ) ) . '">View changelog</a></div></header><hr class="wp-header-end">';
	}

	private static function form_open( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ss-inline">';
		echo '<input type="hidden" name="action" value="shortsmith_' . esc_attr( $action ) . '">';
		wp_nonce_field( self::NONCE );
	}

	/** Job card: status, schedule, process-now button, progress, and live log. */
	private static function job_card(): void {
		$next     = Scheduler::next_run();
		$last     = (int) get_option( 'shortsmith_last_run', 0 );
		$usage    = Usage::month();
		$budget   = Usage::budget();
		$outdated = Pipeline::outdated_count();
		?>
		<div class="ss-card ss-job" id="ss-job">
			<div class="ss-card__head">
				<h2>Job</h2>
				<span class="ss-badge ss-badge--neutral" data-ss="state">Loading status...</span>
			</div>
			<div class="ss-job__meta">
				<div><span>Next run</span><strong data-ss="next"><?php echo esc_html( $next ? wp_date( 'D, d M Y H:i', $next ) : '-' ); ?></strong></div>
				<div><span>Last run</span><strong data-ss="last"><?php echo esc_html( $last ? wp_date( 'D, d M Y H:i', $last ) : '-' ); ?></strong></div>
				<div><span>AI tokens this month</span><strong data-ss="tokens"><?php echo esc_html( number_format_i18n( $usage['in'] + $usage['out'] ) . ( $budget ? ' / ' . number_format_i18n( $budget ) : '' ) . ( Usage::exceeded() ? ' (limit reached)' : '' ) ); ?></strong></div>
			</div>
			<div class="ss-actions">
				<button type="button" class="button button-primary" data-ss-run="0">Process now</button>
				<button type="button" class="button" data-ss-fetch>Fetch YouTube data</button>
				<button type="button" class="button" data-ss-run="1">Dry-run now</button>
				<button type="button" class="button" data-ss-complete-all title="Create articles in the target languages that published videos do not have yet">Complete missing languages</button>
				<button type="button" class="button" data-ss="outdated" data-ss-process data-video="" data-mode="refresh" title="Rewrites old AI articles with the latest prompt. Slug, status, categories, and tags stay the same. Articles edited by hand are skipped."<?php echo $outdated ? '' : ' hidden'; ?>>Update old articles to prompt <?php echo esc_html( Prompt::VERSION ); ?> (<?php echo (int) $outdated; ?>)</button>
				<button type="button" class="button" data-ss-sync hidden>Run directly on this page</button>
			</div>
			<p class="ss-help"><strong>Process now</strong>: find new videos, fetch transcripts, write articles<?php echo Settings::get( 'ai_enabled' ) ? ' with AI' : ' without AI'; ?>, then <?php echo 'draft' === Settings::get( 'publish_mode' ) ? 'save them as drafts' : 'publish them'; ?>. At most <?php echo (int) Settings::get( 'max_videos_per_run' ); ?> videos per click.</p>
			<p class="ss-help"><strong>Fetch YouTube data</strong>: only refreshes the video list from every channel (latest <?php echo (int) Settings::get( 'uploads_limit' ); ?> uploads per channel) and rechecks which ones are Shorts. Creates no articles and uses no Supadata credits or AI tokens.</p>
			<p class="ss-help"><strong>Dry-run now</strong>: same as Process now, but no articles are created in WordPress. Credits and tokens are still used.</p>
			<div class="ss-progress" role="progressbar" aria-label="Run progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" hidden><div class="ss-progress__bar"></div></div>
			<p class="ss-job__msg" data-ss="msg" role="status" aria-live="polite"></p>
			<div class="ss-queue" data-ss="queue" hidden><h3>Queue (<span data-ss="queue-count">0</span>)</h3><ol data-ss="jobs"></ol></div>
			<ul class="ss-loglist" data-ss="logs" aria-label="Latest run log"></ul>
		</div>
		<?php
	}

	/* ---------- Page: Videos ---------- */

	/** Filter group => list of statuses. */
	const GROUPS = [
		'waiting'   => [ 'pending', 'processing', 'needs_transcript' ],
		'published' => [ 'published' ],
		'scheduled' => [ 'scheduled' ],
		'draft'     => [ 'drafted', 'dryrun' ],
		'problem'   => [ 'failed', 'duplicate' ],
		'other'     => [ 'skipped' ],
	];

	const GROUP_LABELS = [
		'all'       => 'All',
		'waiting'   => 'Waiting',
		'published' => 'Published',
		'scheduled' => 'Scheduled',
		'draft'     => 'Draft',
		'problem'   => 'Problems',
		'other'     => 'Skipped',
	];

	/** Simple pager: previous, a window of page numbers, next. */
	private static function pager( int $total, int $per, int $paged, array $args ): void {
		$pages = (int) ceil( $total / $per );
		echo '<div class="ss-pager"><span class="ss-help">' . (int) $total . ' items &middot; page ' . (int) $paged . ' of ' . max( 1, $pages ) . '</span>';
		if ( $pages > 1 ) {
			$link = static fn( $n ) => esc_url( add_query_arg( array_merge( $args, [ 'paged' => $n ] ), admin_url( 'admin.php' ) ) );
			echo '<nav>';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . $link( $paged - 1 ) . '">&laquo;</a>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			for ( $n = max( 1, $paged - 3 ); $n <= min( $pages, $paged + 3 ); $n++ ) {
				echo '<a class="button' . ( $n === $paged ? ' button-primary' : '' ) . '" href="' . $link( $n ) . '">' . (int) $n . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			if ( $paged < $pages ) {
				echo '<a class="button" href="' . $link( $paged + 1 ) . '">&raquo;</a>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</nav>';
		}
		echo '</div>';
	}

	/** Changes whenever a video row changes. The browser polls it and only reloads the list when it differs. */
	public static function videos_rev(): string {
		global $wpdb;
		return md5( (string) wp_json_encode( $wpdb->get_results( 'SELECT status, COUNT(*) AS c, MAX(updated_at) AS u FROM ' . Db::table( 'videos' ) . ' GROUP BY status ORDER BY status', ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function page_videos(): void {
		global $wpdb;
		$t     = Db::table( 'videos' );
		$per   = 20;
		$group = isset( $_GET['group'] ) ? sanitize_key( wp_unslash( $_GET['group'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification
		$group = isset( self::GROUPS[ $group ] ) ? $group : 'all';
		$paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification

		$rev = self::videos_rev(); // Read before the rows, so a change in between triggers one more refresh instead of being missed.

		// Counts per group.
		$by_status = [];
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$t} GROUP BY status", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$by_status[ $r['status'] ] = (int) $r['c'];
		}
		$counts = [];
		foreach ( self::GROUPS as $g => $statuses ) {
			$counts[ $g ] = array_sum( array_intersect_key( $by_status, array_flip( $statuses ) ) );
		}
		$counts['all'] = array_sum( $by_status ) - $counts['other'];

		$where = " WHERE status <> 'skipped'"; // Videos that are not Shorts only show in their own tab.
		$vals  = [];
		if ( 'all' !== $group ) {
			$statuses = self::GROUPS[ $group ];
			$where    = ' WHERE status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$vals     = $statuses;
		}
		$total = $counts[ $group ];
		$paged = min( $paged, max( 1, (int) ceil( $total / $per ) ) ); // The last page can disappear after a video moves to another tab.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t}{$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $vals, [ $per, ( $paged - 1 ) * $per ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Load every article post and its terms on this page at once, not with queries per language badge (N+1).
		$post_ids = [];
		foreach ( $rows as $r ) {
			$post_ids = array_merge( $post_ids, array_values( Languages::posts_map( $r ) ) );
		}
		if ( $post_ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_unique( $post_ids ), true, true ); // The meta tells which articles were edited.
		}
		$targets = Languages::targets();

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Shortsmith', 'Turns YouTube Shorts into SEO articles in your languages.' );
		self::job_card();

		echo '<div class="ss-card"><div class="ss-card__head"><h2>Videos</h2><span class="ss-help">Flow: transcript &rarr; ' . ( Settings::get( 'ai_enabled' ) ? 'AI writes the article' : 'article straight from the transcript' ) . ' &rarr; quality gate &rarr; publish &middot; Transcripts: ' . ( Settings::get( 'supadata_api_key' ) ? 'Supadata' : 'not configured' ) . '</span><span class="ss-help ss-live" data-ss="live"></span></div>';

		// admin.js replaces the changed parts of this element with a freshly rendered copy of the same page.
		echo '<div id="ss-videos" tabindex="-1" data-rev="' . esc_attr( $rev ) . '">';

		echo '<nav class="ss-filters" aria-label="Filter by video status">';
		foreach ( self::GROUP_LABELS as $g => $lbl ) {
			if ( 'all' !== $g && empty( $counts[ $g ] ) ) {
				continue;
			}
			echo '<a class="ss-filter ss-filter--' . esc_attr( $g ) . ( $g === $group ? ' is-active" aria-current="page' : '' ) . '" href="' . esc_url( add_query_arg( [ 'page' => 'shortsmith', 'group' => $g ], admin_url( 'admin.php' ) ) ) . '">' . esc_html( $lbl ) . ' <span>' . (int) $counts[ $g ] . '</span></a>';
		}
		echo '</nav>';

		echo '<div class="ss-tablewrap"><table class="ss-table ss-table--videos"><colgroup><col class="c-video"><col class="c-status"><col class="c-trans"><col class="c-posts"><col class="c-ai"><col class="c-act"></colgroup>';
		echo '<thead><tr><th>Video</th><th>Status</th><th>Transcript</th><th>Articles</th><th>AI and tokens</th><th>Actions</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr data-key="empty"><td colspan="6" class="ss-empty"><strong>There are no videos in this group yet.</strong><br>Set the channel and API key in Settings, then click "Fetch YouTube data" above.</td></tr>';
		}
		foreach ( $rows as $r ) {
			self::video_row( $r, $targets );
		}
		echo '</tbody></table></div>';
		self::pager( $total, $per, $paged, [ 'page' => 'shortsmith', 'group' => $group ] );
		echo '</div></div>';
		self::search_card();
		echo '</div>';
	}

	/** Articles that an update helps the most, from Search Console. */
	private static function search_card(): void {
		if ( ! Search_Console::enabled() ) {
			return;
		}
		$data  = Search_Console::stored();
		$posts = array_filter( Search_Console::close_to_top( $data['posts'] ), static fn( $id ) => 'publish' === get_post_status( $id ), ARRAY_FILTER_USE_KEY );
		echo '<div class="ss-card"><div class="ss-card__head"><h2>Close to the top in Google</h2><span class="ss-help">' . esc_html( $data['at'] ? 'Updated ' . wp_date( 'd M Y H:i', $data['at'] ) : 'Not updated yet' ) . '</span></div>';
		echo '<p class="ss-help">Articles at position 8 to 20 in the last 28 days, most impressions first. Improving these brings the most extra visitors.</p>';
		if ( '' !== $data['error'] ) {
			echo '<div class="ss-note">' . esc_html( 'The last update failed: ' . $data['error'] ) . '</div>';
		}
		if ( ! $posts ) {
			echo '<p class="ss-muted">' . ( $data['at'] ? 'No article is at position 8 to 20 with at least 10 impressions.' : 'The numbers are updated once a day. To get them now, use "Test Search Console" in Settings.' ) . '</p></div>';
			return;
		}
		echo '<ul class="ss-search-list">';
		foreach ( $posts as $id => $numbers ) {
			echo '<li><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a><div class="ss-sub">' . esc_html( Search_Console::text( $numbers ) ) . '</div></li>';
		}
		echo '</ul></div>';
	}

	private static function video_row( array $r, array $targets ): void {
		$posts = Languages::posts_map( $r );
		echo '<tr class="ss-tr" data-key="' . esc_attr( $r['video_id'] ) . '">';
		self::cell_video( $r );
		self::cell_status( $r );
		self::cell_transcript( $r );
		self::cell_articles( $posts, $targets );
		self::cell_ai( $r );
		self::cell_actions( $r, $posts, $targets );
		echo '</tr>';
		self::detail_row( $r, Ajax::can_process( (string) $r['status'], $posts ) );
	}

	private static function transcript( array $r ): string {
		return trim( (string) ( $r['transcript'] ?? '' ) );
	}

	private static function cell_video( array $r ): void {
		$vid = (string) $r['video_id'];
		echo '<td data-label="Video"><div class="ss-vcell"><a class="ss-vthumb" tabindex="-1" aria-hidden="true" href="' . esc_url( Youtube::shorts_url( $vid ) ) . '" target="_blank" rel="noopener"><img src="' . esc_url( "https://i.ytimg.com/vi/{$vid}/mqdefault.jpg" ) . '" alt="" loading="lazy" decoding="async" width="56" height="56"></a>';
		echo '<div class="ss-vinfo"><a class="ss-vtitle" href="' . esc_url( Youtube::shorts_url( $vid ) ) . '" target="_blank" rel="noopener">' . esc_html( $r['title'] ?: $vid ) . '</a>';
		echo '<div class="ss-vmeta"><code>' . esc_html( $vid ) . '</code>';
		if ( (int) $r['duration_seconds'] > 0 ) {
			echo '<span>' . (int) $r['duration_seconds'] . ' sec</span>';
		}
		if ( ! empty( $r['published_at'] ) ) {
			echo '<span>' . esc_html( wp_date( 'd M Y', strtotime( $r['published_at'] . ' UTC' ) ) ) . '</span>';
		}
		echo '</div></div></div></td>';
	}

	private static function cell_status( array $r ): void {
		echo '<td data-label="Status"><div class="ss-badges">' . self::status_badge( (string) $r['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput
		if ( '' !== (string) $r['ai_mode'] ) {
			echo 'ai' === $r['ai_mode'] ? self::badge( 'AI', 'info' ) : self::badge( 'No AI' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( 'ok' !== $r['remote_state'] ) {
			echo self::badge( 'Video ' . $r['remote_state'], 'danger' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div>';
		if ( ! empty( $r['publish_at'] ) ) {
			echo '<div class="ss-sub">' . esc_html( $r['publish_at'] ) . '</div>';
		}
		if ( ! empty( $r['error'] ) ) {
			echo '<div class="ss-note">' . esc_html( (string) $r['error'] ) . '</div>';
		}
		echo '</td>';
	}

	private static function cell_transcript( array $r ): void {
		$words = Quality_Gate::word_count( self::transcript( $r ) );
		echo '<td data-label="Transcript">';
		if ( $words ) {
			echo self::badge( $words . ' words' . ( $r['transcript_lang'] ? ' · ' . $r['transcript_lang'] : '' ), 'success' ) . '<div class="ss-sub">' . esc_html( (string) ( $r['transcript_source'] ?: '-' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo self::badge( 'None yet', 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</td>';
	}

	private static function cell_articles( array $posts, array $targets ): void {
		echo '<td data-label="Articles"><div class="ss-langs">';
		foreach ( $posts ? array_unique( array_merge( $targets, array_keys( $posts ) ) ) : [] as $code ) {
			echo self::lang_badge( (string) $code, (int) ( $posts[ $code ] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo $posts ? '' : '<span class="ss-muted">-</span>';
		echo '</div></td>';
	}

	private static function cell_ai( array $r ): void {
		echo '<td data-label="AI and tokens">';
		if ( '' !== (string) $r['model'] ) {
			echo '<div>' . esc_html( $r['model'] ) . '</div><div class="ss-sub">' . (int) $r['tokens_in'] . ' / ' . (int) $r['tokens_out'] . ' tokens</div>';
		} else {
			echo '<span class="ss-muted">-</span>';
		}
		echo '</td>';
	}

	private static function cell_actions( array $r, array $posts, array $targets ): void {
		$vid         = (string) $r['video_id'];
		$status      = (string) $r['status'];
		$has_article = $posts && in_array( $status, Post_Sync::SYNCED, true );

		echo '<td data-label="Actions"><div class="ss-actions-col">';
		if ( Ajax::can_process( $status, $posts ) ) {
			$ready = 'dryrun' === $status && ! empty( $r['payload'] );
			if ( $ready ) {
				self::job_button( $vid, 'Create article from this result', [ 'mode' => 'saved' ], true, 'Uses the text of the dry-run, without new AI tokens.' );
			}
			if ( 'duplicate' === $status ) {
				self::job_button( $vid, 'Create anyway', [ 'mode' => 'anyway' ], false, 'Creates the article although it is similar to another one. Uses the text that is already written, if there is any.' );
			}
			self::job_button( $vid, 'Create article (AI)', [ 'mode' => 'ai' ], ! $ready );
			self::job_button( $vid, 'Create article without AI', [ 'mode' => 'plain' ] );
			self::job_button( $vid, 'Dry-run', [ 'mode' => 'ai', 'dry' => '1' ] );
		}
		if ( $has_article ) {
			self::release_forms( $vid, Publisher::drafts( $posts ) );
		}
		if ( 'changed' === $r['remote_state'] ) {
			self::form_open( 'dismiss_change' );
			echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><button class="button button-small" title="Removes the Video changed badge. The articles stay as they are.">Dismiss title change</button></form>';
		}
		self::mark_type_form( $vid, 'skipped' === $status, (bool) $posts );
		if ( in_array( $status, [ 'published', 'scheduled' ], true ) ) {
			self::form_open( 'to_draft' );
			echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><button class="button button-small">Move to draft</button></form>';
		}
		$missing = Languages::missing( $targets, $posts );
		if ( $has_article && $missing ) {
			self::job_button( $vid, 'Create missing languages (' . strtoupper( implode( ', ', $missing ) ) . ')', [ 'mode' => 'complete', 'langs' => implode( ',', $missing ) ], true );
		}
		if ( $has_article && '' !== (string) $r['model'] && Prompt::VERSION !== (string) $r['prompt_version'] ) {
			$edited = strtoupper( implode( ', ', array_keys( Manual_Edits::of( $posts ) ) ) );
			$ask    = '' !== $edited ? [ 'confirm' => "These articles may have been edited by hand: {$edited}. The update replaces their text. Continue?" ] : [];
			self::job_button( $vid, 'Update to prompt ' . Prompt::VERSION, [ 'mode' => 'refresh' ] + $ask, false, 'Rewrites the article with the latest prompt. Slug and status stay the same.' );
		}
		if ( $posts && Polylang_Bridge::active() ) {
			echo '<button type="button" class="button button-small" data-ss-repair data-video="' . esc_attr( $vid ) . '">Fix language (Polylang)</button>';
		}
		$stored  = '' !== self::transcript( $r );
		$confirm = $stored && 'manual' === $r['transcript_source'] ? ' data-confirm="This replaces the transcript you saved by hand. Continue?"' : '';
		echo '<button type="button" class="button button-small" data-ss-transcript data-video="' . esc_attr( $vid ) . '"' . $confirm . '>' . ( $stored ? 'Refetch transcript' : 'Fetch transcript' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div></td>';
	}

	/**
	 * Button that adds a job for one video to the queue (see start() in admin.js).
	 *
	 * @param array<string,string> $data data-* attributes: mode, dry, langs, confirm.
	 */
	private static function job_button( string $vid, string $label, array $data, bool $primary = false, string $title = '' ): void {
		echo '<button type="button" class="button button-small' . ( $primary ? ' button-primary' : '' ) . '" data-ss-process data-video="' . esc_attr( $vid ) . '"';
		foreach ( $data as $name => $value ) {
			echo ' data-' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		echo ( '' !== $title ? ' title="' . esc_attr( $title ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
	}

	/** @param array<string,int> $drafts lang => post ID. */
	private static function release_forms( string $vid, array $drafts ): void {
		if ( ! $drafts ) {
			return;
		}
		$langs = strtoupper( implode( ', ', array_keys( $drafts ) ) );
		self::form_open( 'release' );
		echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><button class="button button-small button-primary" data-confirm="' . esc_attr( "Publish the draft articles ({$langs}) on the site now?" ) . '">Publish now (' . esc_html( $langs ) . ')</button></form>';
		self::form_open( 'release' );
		echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><input type="hidden" name="schedule" value="1"><button class="button button-small" title="Uses the next free slot from Settings > Schedule and publishing.">Schedule (' . esc_html( $langs ) . ')</button></form>';
	}

	private static function mark_type_form( string $vid, bool $skipped, bool $has_posts ): void {
		$confirm = $has_posts && ! $skipped ? ' data-confirm="The articles of this video will be moved to draft and will no longer show on the site. Continue?"' : '';
		self::form_open( 'mark_type' );
		echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><input type="hidden" name="is_short" value="' . ( $skipped ? '1' : '0' ) . '"><button class="button button-small"' . $confirm . '>' . ( $skipped ? 'Mark as a Short' : 'Mark as not a Short' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Dry-run result and transcript, below the row of the video. */
	private static function detail_row( array $r, bool $editable ): void {
		$vid        = (string) $r['video_id'];
		$transcript = self::transcript( $r );
		if ( '' === $transcript && ! $editable ) {
			return;
		}
		echo '<tr class="ss-tr-sub" data-key="' . esc_attr( $vid ) . ':sub"><td colspan="6">';
		if ( 'dryrun' === $r['status'] ) {
			self::payload_preview( $r );
		}
		echo '<details><summary>Transcript' . ( $transcript ? ' (' . (int) Quality_Gate::word_count( $transcript ) . ' words)' : '' ) . '</summary>';
		if ( $editable ) {
			self::form_open( 'save_transcript' );
			echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><textarea name="transcript" rows="6" aria-label="Transcript of ' . esc_attr( $vid ) . '" placeholder="Paste or edit the transcript here">' . esc_textarea( $transcript ) . '</textarea><button class="button button-small">Save transcript</button></form>';
		} else {
			echo '<pre class="ss-pre">' . esc_html( mb_substr( $transcript, 0, 4000 ) ) . '</pre>';
		}
		echo '</details></td></tr>';
	}

	/** Dry-run result: one collapsible panel per language. Everything starts closed to keep the list short. */
	private static function payload_preview( array $row ): void {
		$articles = array_filter( (array) json_decode( (string) $row['payload'], true ), 'is_array' );
		if ( ! $articles ) {
			return;
		}
		echo '<details><summary>Dry-run result (' . count( $articles ) . ' languages)</summary>';
		foreach ( $articles as $lang => $article ) {
			self::article_preview( (string) $lang, $article, $row );
		}
		echo '</details>';
	}

	private static function article_preview( string $lang, array $a, array $row ): void {
		$html   = (string) ( $a['content_html'] ?? '' );
		$title  = (string) ( $a['title'] ?? '' );
		$meta   = (string) ( $a['meta_description'] ?? '' );
		$words  = Quality_Gate::word_count( Quality_Gate::plain( $html ), $lang );
		$issues = Quality_Gate::check( $a, $lang, Settings::min_words(), 'plain' !== $row['ai_mode'], (string) $row['title'] );
		$facts  = [
			'Title'            => $title . ' (' . mb_strlen( $title ) . ' characters)',
			'Focus keyword'    => (string) ( $a['focus_keyword'] ?? '' ),
			'Slug'             => (string) ( $a['slug'] ?? '' ),
			'Meta description' => '' !== $meta ? $meta . ' (' . mb_strlen( $meta ) . ' characters)' : '',
			'Categories'       => implode( ', ', (array) ( $a['categories'] ?? [] ) ),
			'Tags'             => implode( ', ', (array) ( $a['tags'] ?? [] ) ),
			'Summary'          => (string) ( $a['summary'] ?? '' ),
		];

		echo '<details class="ss-preview"><summary><span class="ss-preview__lang">' . esc_html( Languages::name( $lang ) ) . '</span> <span class="ss-badges">';
		echo self::badge( $words . ' words' ) . self::badge( $issues ? count( $issues ) . ' issues' : 'Passed quality gate', $issues ? 'warn' : 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</span></summary>';

		if ( $issues ) {
			echo '<ul class="ss-note">';
			foreach ( $issues as $issue ) {
				echo '<li>' . esc_html( str_replace( "[{$lang}] ", '', $issue ) ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<dl class="ss-preview__facts">';
		foreach ( array_filter( $facts ) as $label => $value ) {
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '</dl>';

		echo '<h4>Article content</h4><div class="ss-preview__body" lang="' . esc_attr( $lang ) . '" tabindex="0" role="region" aria-label="' . esc_attr( 'Article content, ' . Languages::name( $lang ) ) . '">' . wp_kses_post( $html ) . '</div>';

		if ( ! empty( $a['faq'] ) ) {
			echo '<h4>FAQ (' . count( (array) $a['faq'] ) . ')</h4><dl class="ss-preview__faq" lang="' . esc_attr( $lang ) . '">';
			foreach ( (array) $a['faq'] as $f ) {
				echo '<div><dt>' . esc_html( $f['q'] ?? '' ) . '</dt><dd>' . esc_html( $f['a'] ?? '' ) . '</dd></div>';
			}
			echo '</dl>';
		}
		echo '</details>';
	}

	/* ---------- Page: Settings ---------- */

	private static function render_field( string $key, array $f, $val ): void {
		$name   = 's[' . $key . ']';
		$id     = 'ss_' . $key;
		$showif = ! empty( $f['show_if'] ) ? ' data-showif="' . esc_attr( $f['show_if'] ) . '"' : '';

		echo '<div class="ss-field ss-type-' . esc_attr( $f['type'] ) . '"' . $showif . '>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="ss-field__label"><label for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . '</label>';
		if ( ! empty( $f['help'] ) ) {
			echo '<p class="ss-help">' . esc_html( $f['help'] ) . '</p>';
		}
		echo '</div><div class="ss-field__control">';

		switch ( $f['type'] ) {
			case 'bool':
				echo '<label class="ss-switch"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( ! empty( $val ), true, false ) . '><span class="ss-switch__track"></span></label>';
				break;
			case 'secret':
				$has   = '' !== (string) $val;
				$empty = Settings::is_unreadable( $key ) ? 'saved but unreadable, enter it again' : 'empty';
				echo '<div class="ss-secret"><input type="password" autocomplete="new-password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" placeholder="' . ( $has ? 'Saved. Click Show to reveal it, or type a new key.' : 'Not set' ) . '">';
				echo '<button type="button" class="button" data-ss-eye data-key="' . esc_attr( $key ) . '" data-stored="' . ( $has ? '1' : '0' ) . '">Show</button>';
				echo $has ? '<span class="ss-chip ss-chip--ok">saved: ' . esc_html( Settings::mask( (string) $val ) ) . '</span>' : '<span class="ss-chip ss-chip--warn">' . esc_html( $empty ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '</div>';
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $f['options'] as $ov => $ol ) {
					echo '<option value="' . esc_attr( (string) $ov ) . '"' . selected( (string) $val, (string) $ov, false ) . '>' . esc_html( $ol ) . '</option>';
				}
				echo '</select>';
				break;
			case 'textarea':
				echo '<textarea rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( (string) $val ) . '</textarea>';
				break;
			case 'model':
				// Plain text input (can be typed manually) + suggestions from GET /models via a button.
				echo '<div class="ss-model"><input type="text" list="' . esc_attr( $id ) . '_list" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $val ) . '" autocomplete="off">';
				echo '<datalist id="' . esc_attr( $id ) . '_list"></datalist>';
				echo '<button type="button" class="button" data-ss-models="' . esc_attr( $id ) . '">Fetch model list</button>';
				echo '<span class="ss-help" role="status" aria-live="polite"></span></div>';
				break;
			case 'number':
				echo '<input type="number" step="1" min="' . esc_attr( (string) $f['min'] ) . '" max="' . esc_attr( (string) $f['max'] ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $val ) . '">';
				break;
			default:
				$type = 'email' === $f['type'] ? 'email' : ( 'url' === $f['type'] ? 'url' : 'text' );
				echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $val ) . '">';
		}
		echo '</div></div>';
	}

	private static function test_box( string $title, string $desc, string $inner ): void {
		echo '<div class="ss-test"><h3>' . esc_html( $title ) . '</h3><p class="ss-help">' . esc_html( $desc ) . '</p>' . $inner . '<div class="ss-result" role="status" aria-live="polite" hidden></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function page_settings(): void {
		$s      = Settings::all();
		$schema = Settings::schema();

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Settings', 'You can test every value in this form before saving it.' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="ss-form">';
		echo '<input type="hidden" name="action" value="shortsmith_save_settings"><input type="hidden" name="ss_tab" id="ss_tab" value="">';
		wp_nonce_field( self::NONCE );

		echo '<nav class="ss-tabs" role="tablist" aria-label="Settings sections">';
		foreach ( Settings::sections() as $sec => $title ) {
			echo '<button type="button" class="ss-tab" role="tab" id="ss-tab-' . esc_attr( $sec ) . '" aria-controls="ss-panel-' . esc_attr( $sec ) . '" aria-selected="false" tabindex="-1" data-tab="' . esc_attr( $sec ) . '">' . esc_html( $title ) . '</button>';
		}
		echo '</nav>';

		foreach ( Settings::sections() as $sec => $title ) {
			echo '<section class="ss-panel" role="tabpanel" id="ss-panel-' . esc_attr( $sec ) . '" aria-labelledby="ss-tab-' . esc_attr( $sec ) . '" data-panel="' . esc_attr( $sec ) . '" hidden>';

			if ( 'publish' === $sec ) {
				self::job_card();
				self::status_card();
			}

			echo '<div class="ss-card"><div class="ss-card__head"><h2>' . esc_html( $title ) . '</h2></div>';
			foreach ( $schema as $key => $f ) {
				if ( $f['section'] === $sec ) {
					self::render_field( $key, $f, $s[ $key ] ?? $f['default'] );
				}
			}
			echo '</div>';

			self::test_boxes( $sec );
			echo '</section>';
		}

		echo '<div class="ss-savebar"><span class="ss-help">Changes take effect after you save.</span><button type="submit" class="button button-primary button-large">Save settings</button></div>';
		echo '</form></div>';
	}

	/** Test buttons below the fields of one settings section. */
	private static function test_boxes( string $sec ): void {
		if ( 'publish' === $sec ) {
			self::test_box(
				'Test Polylang',
				'Checks how the language codes match the Polylang languages and the state of the latest articles. "Fix" sets the language and translation links of every existing article again.',
				'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_polylang">Check Polylang</button> <button type="button" class="button" data-ss-test="repair_polylang">Fix language of existing articles</button></div>'
			);
			self::test_box(
				'Old featured images',
				'Replaces YouTube thumbnails on existing articles with title cards. Uses no AI tokens. Images you chose yourself are not changed, and the old files stay in the media library.',
				'<div class="ss-test__row"><button type="button" class="button" data-ss-test="replace_thumbnails">Replace old thumbnails</button></div>'
			);
		}
		if ( 'youtube' === $sec ) {
			self::test_box(
				'Test YouTube',
				'Reads the latest uploads of each channel through the YouTube Data API with the values in the form.',
				'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_youtube">Test YouTube</button></div>'
			);
		}
		if ( 'transcript' === $sec ) {
			self::test_box(
				'Test Supadata',
				'Fetches the transcript of one video with the key and mode in the form. Uses Supadata credits (native: 1 credit). If the video is in the list and has no transcript yet, the result is saved.',
				'<div class="ss-test__row"><input type="text" name="test_video_id" aria-label="Video ID" placeholder="Video ID (empty = latest video)" data-ss-video> <button type="button" class="button button-primary" data-ss-test="test_supadata">Test Supadata</button></div>'
			);
		}
		if ( 'ai' === $sec ) {
			self::test_box(
				'Test AI',
				'Uses the provider and key currently in the form, no need to save first.',
				'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_ai" data-mode="ping">Test AI connection</button> <span class="ss-help">Fast and cheap: only a short text.</span></div>'
				. '<div class="ss-test__row"><input type="text" name="test_video_id" aria-label="Video ID" placeholder="Video ID (empty = latest video)" data-ss-video> <button type="button" class="button" data-ss-test="test_ai" data-mode="video">Test with a video</button> <span class="ss-help">Fetches the Supadata transcript, then makes a real AI call (uses credits and tokens). Nothing is saved.</span></div>'
			);
		}
		if ( 'search' === $sec ) {
			self::test_box(
				'Test Search Console',
				'Reads the last 28 days with the key and property in the form.',
				'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_search">Test Search Console</button></div>'
			);
		}
		if ( 'notify' === $sec ) {
			self::test_box(
				'Test email',
				'Sends a test email to the notification recipient with the SMTP settings in the form.',
				'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_mail">Send test email</button></div>'
			);
			self::test_box(
				'Test Sentry',
				'Sends a test event with the DSN in the form, no need to save first.',
				'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_sentry">Send test event</button></div>'
			);
		}
	}

	private static function status_card(): void {
		$rows = [
			'Plugin / DB version' => SHORTSMITH_VERSION . ' / ' . ( get_option( Migrator::OPTION_VERSION ) ?: '-' ),
			'Migrations'        => count( Migrator::applied() ) . ' applied, ' . count( Migrator::pending() ) . ' pending',
			'Article languages' => strtoupper( implode( ', ', Languages::targets() ) ),
			'Site timezone'     => wp_timezone_string(),
			'DISABLE_WP_CRON'   => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'on (make sure the server cron calls wp-cron.php)' : 'off (the schedule depends on site visits)',
			'Language plugin'   => Polylang_Bridge::active() ? 'Polylang detected (' . implode( ', ', array_map( fn( $l ) => $l['slug'], Polylang_Bridge::languages() ) ) . ')' : 'No Polylang: using manual hreflang tags',
		];
		echo '<div class="ss-card"><div class="ss-card__head"><h2>System status</h2></div><table class="ss-kv"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th>' . esc_html( $k ) . '</th><td>' . esc_html( (string) $v ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/* ---------- Page: Log and Changelog ---------- */

	public static function page_logs(): void {
		global $wpdb;
		$t     = Db::table( 'logs' );
		$per   = 50;
		$level = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$level = in_array( $level, [ 'info', 'warning', 'error' ], true ) ? $level : '';
		$q     = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification

		$counts = [ 'info' => 0, 'warning' => 0, 'error' => 0 ];
		foreach ( (array) $wpdb->get_results( "SELECT level, COUNT(*) AS c FROM {$t} GROUP BY level", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$counts[ $r['level'] ] = (int) $r['c'];
		}

		$conds = [];
		$vals  = [];
		if ( '' !== $level ) {
			$conds[] = 'level = %s';
			$vals[]  = $level;
		}
		if ( '' !== $q ) {
			$like    = '%' . $wpdb->esc_like( $q ) . '%';
			$conds[] = '( message LIKE %s OR event LIKE %s OR video_id LIKE %s )';
			array_push( $vals, $like, $like, $like );
		}
		$where = $conds ? ' WHERE ' . implode( ' AND ', $conds ) : '';
		// Without a search, the total is already known from the per-level counts.
		$total = '' === $q ? ( '' === $level ? array_sum( $counts ) : $counts[ $level ] ) : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t}{$where}", $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$paged = min( $paged, max( 1, (int) ceil( $total / $per ) ) ); // The cleanup can remove the last pages.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t}{$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $vals, [ $per, ( $paged - 1 ) * $per ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$base = [ 'page' => 'shortsmith-logs', 'q' => $q ];

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Log', 'Pipeline events, errors, and warnings. Old entries are removed automatically based on the retention settings.' );
		echo '<div class="ss-card"><div class="ss-toolbar"><nav class="ss-filters" aria-label="Filter by log level">';
		foreach ( [ '' => 'All', 'error' => 'Error', 'warning' => 'Warning', 'info' => 'Info' ] as $k => $lbl ) {
			$n = '' === $k ? array_sum( $counts ) : $counts[ $k ];
			echo '<a class="ss-filter ss-filter--' . esc_attr( $k ) . ( $level === $k ? ' is-active" aria-current="page' : '' ) . '" href="' . esc_url( add_query_arg( array_merge( $base, [ 'level' => $k ] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $lbl ) . ' <span>' . (int) $n . '</span></a>';
		}
		echo '</nav><form method="get" class="ss-search" role="search"><input type="hidden" name="page" value="shortsmith-logs"><input type="hidden" name="level" value="' . esc_attr( $level ) . '"><input type="search" name="q" aria-label="Search the log" value="' . esc_attr( $q ) . '" placeholder="Search message, event, or video ID"><button class="button">Search</button></form></div>';

		echo '<div class="ss-tablewrap"><table class="ss-table ss-table--logs"><colgroup><col class="c-time"><col class="c-level"><col class="c-event"><col class="c-lvideo"><col class="c-msg"></colgroup>';
		echo '<thead><tr><th>Time</th><th>Level</th><th>Event</th><th>Video</th><th>Message</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5" class="ss-empty"><strong>No matching log entries.</strong><br>Change the level filter or the search term.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$ts = strtotime( $r['created_at'] . ' UTC' );
			echo '<tr class="ss-tr ss-lv-' . esc_attr( $r['level'] ) . '"><td data-label="Time"><div>' . esc_html( wp_date( 'd M Y', $ts ) ) . '</div><div class="ss-sub">' . esc_html( wp_date( 'H:i:s', $ts ) ) . '</div></td>';
			echo '<td data-label="Level">' . self::level_badge( (string) $r['level'] ) . '</td>';
			echo '<td data-label="Event"><code>' . esc_html( $r['event'] ) . '</code></td>';
			echo '<td data-label="Video">' . ( $r['video_id'] ? '<a href="' . esc_url( Youtube::shorts_url( $r['video_id'] ) ) . '" target="_blank" rel="noopener"><code>' . esc_html( $r['video_id'] ) . '</code></a>' : '<span class="ss-muted">-</span>' ) . '</td>';
			echo '<td data-label="Message"><div class="ss-msg">' . esc_html( (string) $r['message'] ) . '</div>';
			if ( ! empty( $r['context'] ) ) {
				$ctx = json_decode( (string) $r['context'], true );
				echo '<details class="ss-ctx"><summary>Details</summary><pre class="ss-pre">' . esc_html( is_array( $ctx ) ? wp_json_encode( $ctx, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : (string) $r['context'] ) . '</pre></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		self::pager( $total, $per, $paged, array_merge( $base, [ 'level' => $level ] ) );
		echo '</div></div>';
	}

	public static function page_changelog(): void {
		$file = SHORTSMITH_DIR . 'CHANGELOG.md';
		$md   = is_readable( $file ) ? (string) file_get_contents( $file ) : 'CHANGELOG.md was not found.';

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Changelog', 'Release history. Installed version: ' . SHORTSMITH_VERSION );
		echo '<div class="ss-card ss-changelog">' . wp_kses_post( Changelog::to_html( $md ) ) . '</div>';
		echo '<p class="ss-help">Made by <a href="' . esc_url( self::AUTHOR_URL ) . '" target="_blank" rel="noopener">' . esc_html( self::AUTHOR_NAME ) . '</a> &middot; ' . esc_html( preg_replace( '#^https?://#', '', self::AUTHOR_URL ) ) . '</p></div>';
	}
}

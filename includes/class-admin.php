<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

class Admin {
	const NONCE = 'shortsmith_action';

	/** Video status => [label, tone]. */
	const STATUS = [
		'pending'          => [ 'Menunggu', 'neutral' ],
		'processing'       => [ 'Diproses', 'info' ],
		'needs_transcript' => [ 'Butuh transkrip', 'warn' ],
		'published'        => [ 'Terbit', 'success' ],
		'scheduled'        => [ 'Terjadwal', 'info' ],
		'drafted'          => [ 'Draft', 'warn' ],
		'dryrun'           => [ 'Dry-run', 'info' ],
		'failed'           => [ 'Gagal', 'danger' ],
		'duplicate'        => [ 'Duplikat', 'danger' ],
		'skipped'          => [ 'Dilewati', 'neutral' ],
	];

	/** Log level => [label, tone]. */
	const LEVELS = [
		'info'    => [ 'Info', 'neutral' ],
		'warning' => [ 'Peringatan', 'warn' ],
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

	/** One article language: status badge plus edit and view links, or a "missing" marker. */
	public static function lang_badge( string $code, int $post_id ): string {
		$label = strtoupper( $code );
		$lang  = Languages::name( $code );
		$edit  = $post_id > 0 ? get_edit_post_link( $post_id ) : '';
		if ( ! $edit ) {
			return '<span class="ss-lang ss-lang--missing" title="' . esc_attr( $lang . ' belum dibuat' ) . '">' . esc_html( $label ) . '<small>belum</small></span>';
		}

		$st   = (string) get_post_status( $post_id );
		$tone = [ 'publish' => 'success', 'future' => 'info', 'draft' => 'warn', 'pending' => 'warn', 'private' => 'neutral' ][ $st ] ?? 'neutral';
		$name = [ 'publish' => 'terbit', 'future' => 'terjadwal', 'draft' => 'draft' ][ $st ] ?? $st;
		$html = '<span class="ss-lang ss-lang--' . esc_attr( $tone ) . '" title="' . esc_attr( "{$lang} - {$name}" ) . '">' . esc_html( $label ) . '<small>#' . (int) $post_id . '</small></span>';
		$html .= self::article_link( $edit, 'Edit', $lang );
		if ( 'trash' !== $st ) { // A trashed post has no page to open.
			$live  = in_array( $st, [ 'publish', 'private' ], true );
			$html .= self::article_link( (string) ( $live ? get_permalink( $post_id ) : get_preview_post_link( $post_id ) ), $live ? 'Lihat' : 'Pratinjau', $lang );
		}
		return '<div class="ss-article">' . $html . '</div>';
	}

	/** Opens in a new tab, so the video list stays where it is. */
	private static function article_link( string $url, string $label, string $lang ): string {
		return '<a class="button button-small" href="' . esc_url( $url ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( "{$label} artikel {$lang} (tab baru)" ) . '">' . esc_html( $label ) . '</a>';
	}

	const AUTHOR_NAME = 'rdp77';
	const AUTHOR_URL  = 'https://ravidwiputra.web.id';

	public static function boot(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'assets' ] );
		add_filter( 'admin_footer_text', [ self::class, 'footer_text' ] );
		add_filter( 'plugin_row_meta', [ self::class, 'row_meta' ], 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( SHORTSMITH_FILE ), [ self::class, 'action_links' ] );

		foreach ( [ 'save_settings', 'to_draft', 'save_transcript', 'mark_type' ] as $action ) {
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
		add_submenu_page( 'shortsmith', 'Video', 'Video', 'manage_options', 'shortsmith', [ self::class, 'page_videos' ] );
		add_submenu_page( 'shortsmith', 'Pengaturan', 'Pengaturan', 'manage_options', 'shortsmith-settings', [ self::class, 'page_settings' ] );
		add_submenu_page( 'shortsmith', 'Log', 'Log', 'manage_options', 'shortsmith-logs', [ self::class, 'page_logs' ] );
		add_submenu_page( 'shortsmith', 'Changelog', 'Changelog', 'manage_options', 'shortsmith-changelog', [ self::class, 'page_changelog' ] );
	}

	public static function footer_text( $text ) {
		if ( ! self::is_our_screen() ) {
			return $text;
		}
		return 'Shortsmith v' . esc_html( SHORTSMITH_VERSION ) . ' dibuat oleh <a href="' . esc_url( self::AUTHOR_URL ) . '" target="_blank" rel="noopener">' . esc_html( self::AUTHOR_NAME ) . '</a> (' . esc_html( preg_replace( '#^https?://#', '', self::AUTHOR_URL ) ) . ') &middot; <a href="' . esc_url( admin_url( 'admin.php?page=shortsmith-changelog' ) ) . '">Changelog</a>';
	}

	public static function row_meta( $links, $file ) {
		if ( plugin_basename( SHORTSMITH_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=shortsmith-changelog' ) ) . '">Changelog</a>';
		}
		return $links;
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=shortsmith-settings' ) ) . '">Pengaturan</a>' );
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
			$msgs[] = [ 'error', 'Migrasi database gagal: ' . $mig ];
		}
		$mail = get_transient( 'shortsmith_mail_failed' );
		if ( $mail ) {
			$msgs[] = [ 'error', 'Email notifikasi gagal terkirim: ' . $mail . '. Periksa pengaturan SMTP.' ];
		}
		if ( Settings::get( 'enabled' ) ) {
			$born    = (int) get_option( 'shortsmith_activated_at', time() );
			$attempt = (int) get_option( 'shortsmith_last_attempt', 0 ) ?: $born;
			$success = (int) get_option( 'shortsmith_last_run', 0 ) ?: $born;
			$limit   = 8 * DAY_IN_SECONDS;
			if ( time() - $attempt > $limit ) {
				$msgs[] = [ 'warning', 'Cron Shortsmith belum berjalan lebih dari 8 hari. Pastikan WP-Cron atau cron server aktif.' ];
			} elseif ( time() - $success > $limit ) {
				$msgs[] = [ 'warning', 'Cron Shortsmith berjalan, tapi belum ada run sukses lebih dari 8 hari. Cek log Shortsmith untuk error terakhir.' ];
			}
		}

		if ( ( self::is_our_screen() || 'plugins' === ( get_current_screen()->id ?? '' ) ) && Copies::others() ) {
			$msgs[] = [ 'warning', 'Ada salinan lain dari plugin ini di folder ' . implode( ', ', Copies::others() ) . '. Yang berjalan versi ' . SHORTSMITH_VERSION . '. Hapus salinan lain di menu Plugin; pengaturan dan daftar video tidak ikut terhapus.' ];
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
			wp_die( 'Tidak diizinkan.', 403 );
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
		self::back( 'shortsmith-settings', 'Pengaturan disimpan.', $tab ? '#' . $tab : '' );
	}

	public static function handle_to_draft(): void {
		self::guard();
		global $wpdb;
		$vid = sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $row ) {
			self::unpublish( Languages::posts_map( $row ) );
			$wpdb->update( Db::table( 'videos' ), [ 'status' => 'drafted', 'updated_at' => Db::now() ], [ 'video_id' => $vid ] );
			Logger::info( 'pulled_to_draft', 'Semua artikel video ditarik ke draft secara manual.', $vid );
		}
		self::back( 'shortsmith', 'Artikel ditarik ke draft.' );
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
		$vid      = sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) );
		$is_short = ! empty( $_POST['is_short'] );
		$row      = $wpdb->get_row( $wpdb->prepare( 'SELECT status, posts_json, post_id_id, post_id_en FROM ' . Db::table( 'videos' ) . ' WHERE video_id = %s', $vid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row || $is_short !== ( 'skipped' === $row['status'] ) ) {
			self::back( 'shortsmith', 'Jenis video tidak diubah: video tidak ditemukan atau sudah ditandai.' );
		}
		if ( 'processing' === $row['status'] && Lock::held() ) {
			self::back( 'shortsmith', 'Artikel video ini sedang ditulis. Tandai lagi setelah selesai.' );
		}
		$posts = Languages::posts_map( $row );
		$data = $is_short
			? [ 'is_short' => 1, 'status' => $posts ? 'drafted' : 'pending', 'attempts' => 0, 'error' => null ]
			: [ 'is_short' => 0, 'status' => 'skipped', 'publish_at' => null, 'error' => 'Ditandai manual: bukan Shorts.' ];
		// Matching the old status: a running job may have started on this video just now.
		if ( ! $wpdb->update( Db::table( 'videos' ), $data + [ 'updated_at' => Db::now() ], [ 'video_id' => $vid, 'status' => $row['status'] ] ) ) {
			self::back( 'shortsmith', 'Status video baru saja berubah. Coba lagi.' );
		}
		if ( ! $is_short ) {
			Jobs::remove_video( $vid );
			self::unpublish( $posts );
		}
		if ( $is_short ) {
			$msg = 'Video ditandai sebagai Shorts' . ( $posts ? '. Artikelnya tetap draft.' : ' dan masuk antrean.' );
		} else {
			$msg = 'Video ditandai bukan Shorts dan dipindah ke tab Dilewati.' . ( $posts ? ' Artikelnya ditarik ke draft.' : '' );
		}
		Logger::info( 'type_marked', $msg, $vid, [ 'post_ids' => $posts ] );
		self::back( 'shortsmith', $msg );
	}

	public static function handle_save_transcript(): void {
		self::guard();
		global $wpdb;
		$vid = sanitize_text_field( wp_unslash( $_POST['video_id'] ?? '' ) );
		$txt = sanitize_textarea_field( wp_unslash( $_POST['transcript'] ?? '' ) );
		$wpdb->update(
			Db::table( 'videos' ),
			[ 'transcript' => $txt, 'transcript_source' => 'manual', 'transcript_at' => Db::now(), 'updated_at' => Db::now() ],
			[ 'video_id' => $vid ]
		);
		self::back( 'shortsmith', 'Transkrip disimpan. Klik "Buat artikel" untuk memprosesnya.' );
	}

	/* ---------- Shared components ---------- */

	private static function hero( string $title, string $subtitle ): void {
		echo '<header class="ss-hero"><div class="ss-hero__text"><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $subtitle ) . '</p></div>';
		echo '<div class="ss-hero__meta"><span class="ss-chip">v' . esc_html( SHORTSMITH_VERSION ) . '</span>';
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=shortsmith-changelog' ) ) . '">Lihat changelog</a></div></header><hr class="wp-header-end">';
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
				<span class="ss-badge ss-badge--neutral" data-ss="state">Memuat status...</span>
			</div>
			<div class="ss-job__meta">
				<div><span>Run berikutnya</span><strong data-ss="next"><?php echo esc_html( $next ? wp_date( 'D, d M Y H:i', $next ) : '-' ); ?></strong></div>
				<div><span>Run terakhir</span><strong data-ss="last"><?php echo esc_html( $last ? wp_date( 'D, d M Y H:i', $last ) : '-' ); ?></strong></div>
				<div><span>Token AI bulan ini</span><strong data-ss="tokens"><?php echo esc_html( number_format_i18n( $usage['in'] + $usage['out'] ) . ( $budget ? ' / ' . number_format_i18n( $budget ) : '' ) . ( Usage::exceeded() ? ' (batas tercapai)' : '' ) ); ?></strong></div>
			</div>
			<div class="ss-actions">
				<button type="button" class="button button-primary" data-ss-run="0">Proses sekarang</button>
				<button type="button" class="button" data-ss-fetch>Ambil data YouTube</button>
				<button type="button" class="button" data-ss-run="1">Dry-run sekarang</button>
				<button type="button" class="button" data-ss-complete-all title="Buat artikel untuk bahasa target yang belum ada pada video yang sudah terbit">Lengkapi bahasa yang belum ada</button>
				<button type="button" class="button" data-ss="outdated" data-ss-process data-video="" data-mode="refresh" title="Menulis ulang isi artikel AI lama dengan prompt terbaru. Slug, status, kategori, dan tag tidak berubah."<?php echo $outdated ? '' : ' hidden'; ?>>Perbarui artikel lama ke prompt <?php echo esc_html( Prompt::VERSION ); ?> (<?php echo (int) $outdated; ?>)</button>
				<button type="button" class="button" data-ss-sync hidden>Jalankan langsung di halaman ini</button>
			</div>
			<p class="ss-help"><strong>Proses sekarang</strong>: cari video baru, ambil transkrip, tulis artikel<?php echo Settings::get( 'ai_enabled' ) ? ' dengan AI' : ' tanpa AI'; ?>, lalu <?php echo 'draft' === Settings::get( 'publish_mode' ) ? 'simpan sebagai draft' : 'terbitkan'; ?>. Maksimal <?php echo (int) Settings::get( 'max_videos_per_run' ); ?> video per klik.</p>
			<p class="ss-help"><strong>Ambil data YouTube</strong>: hanya memperbarui daftar video dari semua channel (50 upload terbaru per channel) dan memeriksa ulang mana yang Shorts. Tidak membuat artikel, tidak memakai kredit Supadata atau token AI.</p>
			<p class="ss-help"><strong>Dry-run sekarang</strong>: sama seperti Proses sekarang, tapi artikel tidak dibuat di WordPress. Kredit dan token tetap terpakai.</p>
			<div class="ss-progress" role="progressbar" aria-label="Progres run" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" hidden><div class="ss-progress__bar"></div></div>
			<p class="ss-job__msg" data-ss="msg" role="status" aria-live="polite"></p>
			<div class="ss-queue" data-ss="queue" hidden><h3>Antrean (<span data-ss="queue-count">0</span>)</h3><ol data-ss="jobs"></ol></div>
			<ul class="ss-loglist" data-ss="logs" aria-label="Log run terbaru"></ul>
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
		'all'       => 'Semua',
		'waiting'   => 'Menunggu',
		'published' => 'Terbit',
		'scheduled' => 'Terjadwal',
		'draft'     => 'Draft',
		'problem'   => 'Bermasalah',
		'other'     => 'Dilewati',
	];

	/** Simple pager: previous, a window of page numbers, next. */
	private static function pager( int $total, int $per, int $paged, array $args ): void {
		$pages = (int) ceil( $total / $per );
		echo '<div class="ss-pager"><span class="ss-help">' . (int) $total . ' data &middot; halaman ' . (int) $paged . ' dari ' . max( 1, $pages ) . '</span>';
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

		// Load every article post on this page in one query, not one query per language badge (N+1).
		$post_ids = [];
		foreach ( $rows as $r ) {
			$post_ids = array_merge( $post_ids, array_values( Languages::posts_map( $r ) ) );
		}
		if ( $post_ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_unique( $post_ids ), false, false );
		}
		$targets = Languages::targets();

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Shortsmith', 'Menempa YouTube Shorts menjadi artikel Indonesia dan Inggris.' );
		self::job_card();

		echo '<div class="ss-card"><div class="ss-card__head"><h2>Video</h2><span class="ss-help">Alur: transkrip &rarr; ' . ( Settings::get( 'ai_enabled' ) ? 'AI menulis artikel' : 'artikel langsung dari transkrip' ) . ' &rarr; quality gate &rarr; terbit &middot; Transkrip: ' . ( Settings::get( 'supadata_api_key' ) ? 'Supadata' : 'belum dikonfigurasi' ) . '</span><span class="ss-help ss-live" data-ss="live"></span></div>';

		// admin.js replaces the changed parts of this element with a freshly rendered copy of the same page.
		echo '<div id="ss-videos" tabindex="-1" data-rev="' . esc_attr( $rev ) . '">';

		echo '<nav class="ss-filters" aria-label="Filter status video">';
		foreach ( self::GROUP_LABELS as $g => $lbl ) {
			if ( 'all' !== $g && empty( $counts[ $g ] ) ) {
				continue;
			}
			echo '<a class="ss-filter ss-filter--' . esc_attr( $g ) . ( $g === $group ? ' is-active" aria-current="page' : '' ) . '" href="' . esc_url( add_query_arg( [ 'page' => 'shortsmith', 'group' => $g ], admin_url( 'admin.php' ) ) ) . '">' . esc_html( $lbl ) . ' <span>' . (int) $counts[ $g ] . '</span></a>';
		}
		echo '</nav>';

		echo '<div class="ss-tablewrap"><table class="ss-table ss-table--videos"><colgroup><col class="c-video"><col class="c-status"><col class="c-trans"><col class="c-posts"><col class="c-ai"><col class="c-act"></colgroup>';
		echo '<thead><tr><th>Video</th><th>Status</th><th>Transkrip</th><th>Artikel</th><th>AI dan token</th><th>Aksi</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr data-key="empty"><td colspan="6" class="ss-empty"><strong>Belum ada video di kelompok ini.</strong><br>Isi channel dan API key di Pengaturan, lalu klik "Ambil data YouTube" di atas.</td></tr>';
		}
		foreach ( $rows as $r ) {
			self::video_row( $r, $targets );
		}
		echo '</tbody></table></div>';
		self::pager( $total, $per, $paged, [ 'page' => 'shortsmith', 'group' => $group ] );
		echo '</div></div></div>';
	}

	private static function video_row( array $r, array $targets ): void {
		$vid         = (string) $r['video_id'];
		$status      = (string) $r['status'];
		$transcript  = trim( (string) ( $r['transcript'] ?? '' ) );
		$t_words     = $transcript ? Quality_Gate::word_count( $transcript ) : 0;
		$posts       = Languages::posts_map( $r );
		$processable = Ajax::can_process( $status, $posts );
		$missing     = $posts ? Languages::missing( $targets, $posts ) : [];

		echo '<tr class="ss-tr" data-key="' . esc_attr( $vid ) . '">';

		// Video.
		echo '<td data-label="Video"><div class="ss-vcell"><a class="ss-vthumb" tabindex="-1" aria-hidden="true" href="' . esc_url( Youtube::shorts_url( $vid ) ) . '" target="_blank" rel="noopener"><img src="' . esc_url( "https://i.ytimg.com/vi/{$vid}/mqdefault.jpg" ) . '" alt="" loading="lazy" decoding="async" width="56" height="56"></a>';
		echo '<div class="ss-vinfo"><a class="ss-vtitle" href="' . esc_url( Youtube::shorts_url( $vid ) ) . '" target="_blank" rel="noopener">' . esc_html( $r['title'] ?: $vid ) . '</a>';
		echo '<div class="ss-vmeta"><code>' . esc_html( $vid ) . '</code>';
		if ( (int) $r['duration_seconds'] > 0 ) {
			echo '<span>' . (int) $r['duration_seconds'] . ' dtk</span>';
		}
		if ( ! empty( $r['published_at'] ) ) {
			echo '<span>' . esc_html( wp_date( 'd M Y', strtotime( $r['published_at'] . ' UTC' ) ) ) . '</span>';
		}
		echo '</div></div></div></td>';

		// Status.
		echo '<td data-label="Status"><div class="ss-badges">' . self::status_badge( $status ); // phpcs:ignore WordPress.Security.EscapeOutput
		if ( '' !== (string) $r['ai_mode'] ) {
			echo self::badge( 'ai' === $r['ai_mode'] ? 'AI' : 'Tanpa AI', 'ai' === $r['ai_mode'] ? 'info' : 'neutral' ); // phpcs:ignore WordPress.Security.EscapeOutput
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

		// Transcript.
		echo '<td data-label="Transkrip">';
		if ( $t_words ) {
			echo self::badge( $t_words . ' kata' . ( $r['transcript_lang'] ? ' · ' . $r['transcript_lang'] : '' ), 'success' ) . '<div class="ss-sub">' . esc_html( (string) ( $r['transcript_source'] ?: '-' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo self::badge( 'Belum ada', 'warn' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</td>';

		// Articles per language.
		echo '<td data-label="Artikel"><div class="ss-langs">';
		if ( $posts || $missing ) {
			foreach ( array_values( array_unique( array_merge( $targets, array_keys( $posts ) ) ) ) as $code ) {
				echo self::lang_badge( (string) $code, (int) ( $posts[ $code ] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		echo $posts ? '' : '<span class="ss-muted">-</span>';
		echo '</div></td>';

		// AI and tokens.
		echo '<td data-label="AI dan token">';
		if ( '' !== (string) $r['model'] ) {
			echo '<div>' . esc_html( $r['model'] ) . '</div><div class="ss-sub">' . (int) $r['tokens_in'] . ' / ' . (int) $r['tokens_out'] . ' token</div>';
		} else {
			echo '<span class="ss-muted">-</span>';
		}
		echo '</td>';

		// Actions.
		echo '<td data-label="Aksi"><div class="ss-actions-col">';
		if ( $processable ) {
			echo '<button type="button" class="button button-primary button-small" data-ss-process data-video="' . esc_attr( $vid ) . '" data-mode="ai">Buat artikel (AI)</button>';
			echo '<button type="button" class="button button-small" data-ss-process data-video="' . esc_attr( $vid ) . '" data-mode="plain">Buat artikel tanpa AI</button>';
			echo '<button type="button" class="button button-small" data-ss-process data-video="' . esc_attr( $vid ) . '" data-mode="ai" data-dry="1">Dry-run</button>';
		}
		$skipped = 'skipped' === $status;
		$confirm = $posts && ! $skipped ? ' data-confirm="Artikel video ini akan ditarik ke draft dan tidak tampil di situs. Lanjutkan?"' : '';
		self::form_open( 'mark_type' );
		echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><input type="hidden" name="is_short" value="' . ( $skipped ? '1' : '0' ) . '"><button class="button button-small"' . $confirm . '>' . ( $skipped ? 'Tandai sebagai Shorts' : 'Tandai bukan Shorts' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( in_array( $status, [ 'published', 'scheduled' ], true ) ) {
			self::form_open( 'to_draft' );
			echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><button class="button button-small">Tarik ke draft</button></form>';
		}
		if ( $missing && in_array( $status, [ 'published', 'scheduled', 'drafted' ], true ) ) {
			echo '<button type="button" class="button button-small button-primary" data-ss-process data-mode="complete" data-video="' . esc_attr( $vid ) . '" data-langs="' . esc_attr( implode( ',', $missing ) ) . '">Buat bahasa yang belum ada (' . esc_html( strtoupper( implode( ', ', $missing ) ) ) . ')</button>';
		}
		if ( $posts && '' !== (string) $r['model'] && Prompt::VERSION !== (string) $r['prompt_version'] && in_array( $status, [ 'published', 'scheduled', 'drafted' ], true ) ) {
			echo '<button type="button" class="button button-small" data-ss-process data-mode="refresh" data-video="' . esc_attr( $vid ) . '" title="Tulis ulang isi artikel dengan prompt terbaru. Slug dan status tidak berubah.">Perbarui ke prompt ' . esc_html( Prompt::VERSION ) . '</button>';
		}
		if ( $posts && Polylang_Bridge::active() ) {
			echo '<button type="button" class="button button-small" data-ss-repair data-video="' . esc_attr( $vid ) . '">Perbaiki bahasa (Polylang)</button>';
		}
		echo '<button type="button" class="button button-small" data-ss-transcript data-video="' . esc_attr( $vid ) . '">' . ( $transcript ? 'Ambil ulang transkrip' : 'Ambil transkrip' ) . '</button>';
		echo '</div></td></tr>';

		// Detail row: dry-run result and transcript.
		if ( $transcript || $processable || ( 'dryrun' === $status && ! empty( $r['payload'] ) ) ) {
			echo '<tr class="ss-tr-sub" data-key="' . esc_attr( $vid ) . ':sub"><td colspan="6">';
			if ( 'dryrun' === $status && ! empty( $r['payload'] ) ) {
				self::payload_preview( $r );
			}
			echo '<details><summary>Transkrip' . ( $transcript ? ' (' . (int) $t_words . ' kata)' : '' ) . '</summary>';
			if ( $processable ) {
				self::form_open( 'save_transcript' );
				echo '<input type="hidden" name="video_id" value="' . esc_attr( $vid ) . '"><textarea name="transcript" rows="6" aria-label="Transkrip ' . esc_attr( $vid ) . '" placeholder="Tempel atau edit transkrip di sini">' . esc_textarea( $transcript ) . '</textarea><button class="button button-small">Simpan transkrip</button></form>';
			} else {
				echo '<pre class="ss-pre">' . esc_html( mb_substr( $transcript, 0, 4000 ) ) . '</pre>';
			}
			echo '</details></td></tr>';
		}
	}

	/** Dry-run result: one collapsible panel per language. Everything starts closed to keep the list short. */
	private static function payload_preview( array $row ): void {
		$articles = array_filter( (array) json_decode( (string) $row['payload'], true ), 'is_array' );
		if ( ! $articles ) {
			return;
		}
		echo '<details><summary>Hasil dry-run (' . count( $articles ) . ' bahasa)</summary>';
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
			'Judul'            => $title . ' (' . mb_strlen( $title ) . ' karakter)',
			'Focus keyword'    => (string) ( $a['focus_keyword'] ?? '' ),
			'Slug'             => (string) ( $a['slug'] ?? '' ),
			'Meta description' => '' !== $meta ? $meta . ' (' . mb_strlen( $meta ) . ' karakter)' : '',
			'Tag'              => implode( ', ', (array) ( $a['tags'] ?? [] ) ),
			'Ringkasan'        => (string) ( $a['summary'] ?? '' ),
		];

		echo '<details class="ss-preview"><summary><span class="ss-preview__lang">' . esc_html( Languages::name( $lang ) ) . '</span> <span class="ss-badges">';
		echo self::badge( $words . ' kata' ) . self::badge( $issues ? count( $issues ) . ' masalah' : 'Lolos quality gate', $issues ? 'warn' : 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput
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

		echo '<h4>Isi artikel</h4><div class="ss-preview__body" lang="' . esc_attr( $lang ) . '" tabindex="0" role="region" aria-label="' . esc_attr( 'Isi artikel ' . Languages::name( $lang ) ) . '">' . wp_kses_post( $html ) . '</div>';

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
				$has = '' !== (string) $val;
				echo '<div class="ss-secret"><input type="password" autocomplete="new-password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" placeholder="' . ( $has ? 'Tersimpan. Klik Lihat untuk menampilkan, atau ketik key baru.' : 'Belum diisi' ) . '">';
				echo '<button type="button" class="button" data-ss-eye data-key="' . esc_attr( $key ) . '" data-stored="' . ( $has ? '1' : '0' ) . '">Lihat</button>';
				echo $has ? '<span class="ss-chip ss-chip--ok">tersimpan: ' . esc_html( Settings::mask( (string) $val ) ) . '</span>' : '<span class="ss-chip ss-chip--warn">kosong</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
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
				echo '<button type="button" class="button" data-ss-models="' . esc_attr( $id ) . '">Ambil daftar model</button>';
				echo '<span class="ss-help" role="status" aria-live="polite"></span></div>';
				break;
			case 'number':
				echo '<input type="number" step="' . ( ! empty( $f['float'] ) ? '0.01' : '1' ) . '" min="' . esc_attr( (string) $f['min'] ) . '" max="' . esc_attr( (string) $f['max'] ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $val ) . '">';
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
		self::hero( 'Pengaturan', 'Semua nilai di form ini bisa diuji dulu sebelum disimpan.' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="ss-form">';
		echo '<input type="hidden" name="action" value="shortsmith_save_settings"><input type="hidden" name="ss_tab" id="ss_tab" value="">';
		wp_nonce_field( self::NONCE );

		echo '<nav class="ss-tabs" role="tablist" aria-label="Bagian pengaturan">';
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

			if ( 'publish' === $sec ) {
				self::test_box(
					'Uji Polylang',
					'Memeriksa pencocokan kode bahasa dengan bahasa Polylang dan kondisi artikel terakhir. "Perbaiki" mengatur ulang bahasa dan hubungan terjemahan semua artikel ID + EN yang sudah dibuat.',
					'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_polylang">Periksa Polylang</button> <button type="button" class="button" data-ss-test="repair_polylang">Perbaiki bahasa artikel yang sudah terbit</button></div>'
				);
			}
			if ( 'youtube' === $sec ) {
				self::test_box(
					'Uji YouTube',
					'Membaca upload terbaru tiap channel lewat YouTube Data API dengan nilai di form.',
					'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_youtube">Tes YouTube</button></div>'
				);
			}
			if ( 'transcript' === $sec ) {
				self::test_box(
					'Uji Supadata',
					'Mengambil transkrip satu video dengan key dan mode di form. Memakai kredit Supadata (native 1 kredit). Jika video sudah ada di daftar dan belum punya transkrip, hasilnya disimpan.',
					'<div class="ss-test__row"><input type="text" name="test_video_id" aria-label="ID video" placeholder="ID video (kosong = video terbaru)" data-ss-video> <button type="button" class="button button-primary" data-ss-test="test_supadata">Tes Supadata</button></div>'
				);
			}
			if ( 'ai' === $sec ) {
				self::test_box(
					'Uji AI',
					'Memakai provider dan key yang sedang ada di form, tanpa perlu menyimpan dulu.',
					'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_ai" data-mode="ping">Tes koneksi AI</button> <span class="ss-help">Cepat dan murah: hanya teks pendek.</span></div>'
					. '<div class="ss-test__row"><input type="text" name="test_video_id" aria-label="ID video" placeholder="ID video (kosong = video terbaru)" data-ss-video> <button type="button" class="button" data-ss-test="test_ai" data-mode="video">Tes dengan video</button> <span class="ss-help">Mengambil transkrip Supadata lalu memanggil AI sungguhan (memakai kredit dan token), tanpa menyimpan apa pun.</span></div>'
				);
			}
			if ( 'notify' === $sec ) {
				self::test_box(
					'Uji email',
					'Mengirim email tes ke penerima notifikasi memakai pengaturan SMTP di form.',
					'<div class="ss-test__row"><button type="button" class="button button-primary" data-ss-test="test_mail">Kirim email tes</button></div>'
				);
			}
			echo '</section>';
		}

		echo '<div class="ss-savebar"><span class="ss-help">Perubahan baru berlaku setelah disimpan.</span><button type="submit" class="button button-primary button-large">Simpan pengaturan</button></div>';
		echo '</form></div>';
	}

	private static function status_card(): void {
		$rows = [
			'Versi plugin / DB' => SHORTSMITH_VERSION . ' / ' . ( get_option( Migrator::OPTION_VERSION ) ?: '-' ),
			'Migrasi'           => count( Migrator::applied() ) . ' diterapkan, ' . count( Migrator::pending() ) . ' tertunda',
			'Bahasa artikel'    => strtoupper( implode( ', ', Languages::targets() ) ),
			'Zona waktu situs'  => wp_timezone_string(),
			'DISABLE_WP_CRON'   => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'aktif (pastikan cron server memanggil wp-cron.php)' : 'tidak aktif (jadwal bergantung pada kunjungan situs)',
			'Plugin bahasa'     => Polylang_Bridge::active() ? 'Polylang terdeteksi (' . implode( ', ', array_map( fn( $l ) => $l['slug'], Polylang_Bridge::languages() ) ) . ')' : 'Tidak ada Polylang: memakai hreflang manual',
		];
		echo '<div class="ss-card"><div class="ss-card__head"><h2>Status sistem</h2></div><table class="ss-kv"><tbody>';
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
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t}{$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $vals, [ $per, ( $paged - 1 ) * $per ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$base = [ 'page' => 'shortsmith-logs', 'q' => $q ];

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Log', 'Kejadian pipeline, error, dan peringatan. Data lama dipangkas otomatis sesuai pengaturan retensi.' );
		echo '<div class="ss-card"><div class="ss-toolbar"><nav class="ss-filters" aria-label="Filter level log">';
		foreach ( [ '' => 'Semua', 'error' => 'Error', 'warning' => 'Peringatan', 'info' => 'Info' ] as $k => $lbl ) {
			$n = '' === $k ? array_sum( $counts ) : $counts[ $k ];
			echo '<a class="ss-filter ss-filter--' . esc_attr( $k ) . ( $level === $k ? ' is-active" aria-current="page' : '' ) . '" href="' . esc_url( add_query_arg( array_merge( $base, [ 'level' => $k ] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $lbl ) . ' <span>' . (int) $n . '</span></a>';
		}
		echo '</nav><form method="get" class="ss-search" role="search"><input type="hidden" name="page" value="shortsmith-logs"><input type="hidden" name="level" value="' . esc_attr( $level ) . '"><input type="search" name="q" aria-label="Cari log" value="' . esc_attr( $q ) . '" placeholder="Cari pesan, event, atau ID video"><button class="button">Cari</button></form></div>';

		echo '<div class="ss-tablewrap"><table class="ss-table ss-table--logs"><colgroup><col class="c-time"><col class="c-level"><col class="c-event"><col class="c-lvideo"><col class="c-msg"></colgroup>';
		echo '<thead><tr><th>Waktu</th><th>Level</th><th>Event</th><th>Video</th><th>Pesan</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5" class="ss-empty"><strong>Tidak ada log yang cocok.</strong><br>Ubah filter level atau kata kunci pencarian.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$ts = strtotime( $r['created_at'] . ' UTC' );
			echo '<tr class="ss-tr ss-lv-' . esc_attr( $r['level'] ) . '"><td data-label="Waktu"><div>' . esc_html( wp_date( 'd M Y', $ts ) ) . '</div><div class="ss-sub">' . esc_html( wp_date( 'H:i:s', $ts ) ) . '</div></td>';
			echo '<td data-label="Level">' . self::level_badge( (string) $r['level'] ) . '</td>';
			echo '<td data-label="Event"><code>' . esc_html( $r['event'] ) . '</code></td>';
			echo '<td data-label="Video">' . ( $r['video_id'] ? '<a href="' . esc_url( Youtube::shorts_url( $r['video_id'] ) ) . '" target="_blank" rel="noopener"><code>' . esc_html( $r['video_id'] ) . '</code></a>' : '<span class="ss-muted">-</span>' ) . '</td>';
			echo '<td data-label="Pesan"><div class="ss-msg">' . esc_html( (string) $r['message'] ) . '</div>';
			if ( ! empty( $r['context'] ) ) {
				$ctx = json_decode( (string) $r['context'], true );
				echo '<details class="ss-ctx"><summary>Detail</summary><pre class="ss-pre">' . esc_html( is_array( $ctx ) ? wp_json_encode( $ctx, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : (string) $r['context'] ) . '</pre></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		self::pager( $total, $per, $paged, array_merge( $base, [ 'level' => $level ] ) );
		echo '</div></div>';
	}

	public static function page_changelog(): void {
		$file = SHORTSMITH_DIR . 'CHANGELOG.md';
		$md   = is_readable( $file ) ? (string) file_get_contents( $file ) : 'CHANGELOG.md tidak ditemukan.';

		echo '<div class="wrap ss-wrap">';
		self::hero( 'Changelog', 'Riwayat perubahan. Versi terpasang: ' . SHORTSMITH_VERSION );
		echo '<div class="ss-card ss-changelog">' . wp_kses_post( Changelog::to_html( $md ) ) . '</div>';
		echo '<p class="ss-help">Dibuat oleh <a href="' . esc_url( self::AUTHOR_URL ) . '" target="_blank" rel="noopener">' . esc_html( self::AUTHOR_NAME ) . '</a> &middot; ' . esc_html( preg_replace( '#^https?://#', '', self::AUTHOR_URL ) ) . '</p></div>';
	}
}

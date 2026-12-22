<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings. The schema in schema() is shared by the sanitizer and the admin form.
 * Fields of type "secret" (API keys, SMTP password) are stored encrypted.
 */
class Settings {
	const OPTION = 'shortsmith_settings';

	/** Minimum article length to be SEO-worthy (also applies to old stored values). */
	const SEO_MIN_WORDS = 300;

	private static ?array $cache = null;

	/** Static schema, built once per request (called many times via defaults() and secret_keys()). */
	private static ?array $schema_cache = null;

	public static function sections(): array {
		return [
			'youtube'    => 'YouTube',
			'transcript' => 'Transkrip (Supadata)',
			'ai'         => 'AI dan prompt',
			'publish'   => 'Jadwal dan penerbitan',
			'notify'    => 'Notifikasi, SMTP, dan monitoring',
			'retention' => 'Retensi data',
		];
	}

	public static function schema(): array {
		if ( null !== self::$schema_cache ) {
			return self::$schema_cache;
		}
		$days = [ 0 => 'Minggu', 1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu' ];

		$schema = [
			// YouTube.
			'channel_id'          => [ 'section' => 'youtube', 'type' => 'textarea', 'default' => '', 'label' => 'Channel YouTube', 'help' => 'Satu channel per baris: ID berawalan UC, @handle, atau URL channel. Channel publik mana pun bisa dipakai. Pastikan ada izin sebelum menerbitkan artikel dari video milik orang lain.' ],
			'youtube_api_key'     => [ 'section' => 'youtube', 'type' => 'secret', 'default' => '', 'label' => 'YouTube Data API key', 'help' => 'API key biasa (bukan OAuth). Dipakai untuk membaca durasi dan status video.' ],

			// Transcript.
			'supadata_api_key'    => [ 'section' => 'transcript', 'type' => 'secret', 'default' => '', 'label' => 'Supadata API key', 'help' => 'Dari dash.supadata.ai. Transkrip diambil otomatis untuk tiap video, disimpan di database, lalu dipakai AI atau diterbitkan langsung.' ],
			'supadata_mode'       => [ 'section' => 'transcript', 'type' => 'select', 'default' => 'auto', 'label' => 'Mode transkrip', 'options' => [ 'auto' => 'Auto (caption YouTube, jika tidak ada dibuat AI)', 'native' => 'Native (hanya caption YouTube, paling hemat)', 'generate' => 'Generate (selalu dibuat AI Supadata)' ], 'help' => 'Native 1 kredit per video. Generate 2 kredit per menit video.' ],
			'supadata_lang'       => [ 'section' => 'transcript', 'type' => 'text', 'default' => 'id', 'label' => 'Bahasa transkrip pilihan', 'help' => 'Kode ISO 639-1, mis. id atau en. Kosong = bahasa asli video. Jika tidak tersedia, Supadata memakai bahasa pertama yang ada.' ],

			// AI.
			'ai_enabled'          => [ 'section' => 'ai', 'type' => 'bool', 'default' => 1, 'label' => 'Aktifkan AI', 'help' => 'Matikan untuk menerbitkan transkrip langsung tanpa AI: satu artikel dalam bahasa video, tanpa FAQ, tanpa terjemahan. Setiap video juga bisa diproses dengan atau tanpa AI dari halaman Video.' ],
			'provider'            => [ 'section' => 'ai', 'type' => 'select', 'default' => 'gemini', 'label' => 'Provider AI (OpenAI-compatible)', 'options' => [ 'gemini' => 'Gemini (endpoint OpenAI-compatible)', 'openai' => 'OpenAI-compatible lain (base URL sendiri)' ], 'help' => 'Semua provider memakai format /chat/completions. AI hanya merapikan transkrip Supadata menjadi artikel yang terdengar manusia.' ],
			'gemini_api_key'      => [ 'section' => 'ai', 'type' => 'secret', 'default' => '', 'label' => 'Gemini API key' ],
			'gemini_model'        => [ 'section' => 'ai', 'type' => 'model', 'default' => 'gemini-flash-latest', 'label' => 'Model Gemini', 'help' => 'Klik "Ambil daftar model" untuk memilih dari API, atau ketik nama model manual.' ],
			'openai_base_url'     => [ 'section' => 'ai', 'type' => 'url', 'default' => 'https://api.openai.com/v1', 'label' => 'OpenAI-compatible: base URL' ],
			'openai_api_key'      => [ 'section' => 'ai', 'type' => 'secret', 'default' => '', 'label' => 'OpenAI-compatible: API key' ],
			'openai_model'        => [ 'section' => 'ai', 'type' => 'model', 'default' => 'gpt-4o-mini', 'label' => 'OpenAI-compatible: model', 'help' => 'Klik "Ambil daftar model" untuk memilih dari API, atau ketik nama model manual.' ],
			'min_words'           => [ 'section' => 'ai', 'type' => 'number', 'default' => 600, 'min' => self::SEO_MIN_WORDS, 'max' => 3000, 'label' => 'Standar panjang minimum (kata per artikel)', 'help' => 'Minimal 300 kata agar layak SEO. AI diminta menulis sampai batas ini (1 percobaan ulang otomatis bila kurang). Artikel yang tetap di bawah batas dibuat sebagai draft.' ],
			'glossary'            => [ 'section' => 'ai', 'type' => 'textarea', 'default' => '', 'label' => 'Glosarium istilah', 'help' => 'Satu istilah per baris, mis. "Laravel", "Cloudflare Turnstile". Awali dengan kode bahasa dalam kurung siku agar hanya berlaku untuk bahasa itu, mis. "[en] Form validation" atau "[id] Validasi formulir".' ],
			'prompt_style'        => [ 'section' => 'ai', 'type' => 'textarea', 'default' => '', 'label' => 'Gaya penulisan tambahan', 'help' => 'Ditambahkan ke prompt, mis. "gunakan sapaan kamu, nada santai".' ],
			'monthly_token_budget' => [ 'section' => 'ai', 'type' => 'number', 'default' => 0, 'min' => 0, 'max' => 1000000000, 'label' => 'Batas token AI per bulan (0 = tanpa batas)', 'help' => 'Total token masuk + keluar semua panggilan AI bulan ini. Jika tercapai, video yang butuh AI menunggu sampai bulan berikutnya (status tetap pending) dan email dikirim.' ],

			// Publish.
			'enabled'             => [ 'section' => 'publish', 'type' => 'bool', 'default' => 1, 'label' => 'Aktifkan cron mingguan' ],
			'schedule_day'        => [ 'section' => 'publish', 'type' => 'select', 'default' => '1', 'label' => 'Hari jalan', 'options' => $days ],
			'schedule_hour'       => [ 'section' => 'publish', 'type' => 'number', 'default' => 7, 'min' => 0, 'max' => 23, 'label' => 'Jam jalan (zona waktu situs)' ],
			'max_videos_per_run'  => [ 'section' => 'publish', 'type' => 'number', 'default' => 5, 'min' => 1, 'max' => 15, 'label' => 'Maks video per run', 'help' => 'Sisanya diproses di run berikutnya.' ],
			'publish_mode'        => [ 'section' => 'publish', 'type' => 'select', 'default' => 'publish', 'label' => 'Mode penerbitan', 'options' => [ 'publish' => 'Terbit otomatis', 'draft' => 'Simpan sebagai draft' ] ],
			'publish_per_day'     => [ 'section' => 'publish', 'type' => 'number', 'default' => 2, 'min' => 1, 'max' => 20, 'label' => 'Maks video terbit per hari', 'help' => 'Kelebihannya dijadwalkan ke hari berikutnya.' ],
			'publish_delay_hours' => [ 'section' => 'publish', 'type' => 'number', 'default' => 0, 'min' => 0, 'max' => 168, 'label' => 'Jeda terbit (jam)', 'help' => 'Isi mis. 24 agar ada waktu menarik artikel yang salah sebelum tayang.' ],
			'category_id'         => [ 'section' => 'publish', 'type' => 'number', 'default' => 0, 'min' => 0, 'max' => 99999999, 'label' => 'ID kategori default (0 = bawaan WP)' ],
			'default_tags'        => [ 'section' => 'publish', 'type' => 'text', 'default' => '', 'label' => 'Tag default (pisah koma)' ],
			'featured_image'      => [ 'section' => 'publish', 'type' => 'bool', 'default' => 1, 'label' => 'Unduh thumbnail YouTube sebagai featured image' ],
			'ai_label'            => [ 'section' => 'publish', 'type' => 'bool', 'default' => 1, 'label' => 'Tambah catatan "dibuat dengan bantuan AI" di akhir artikel' ],
			'target_languages'    => [ 'section' => 'publish', 'type' => 'langs', 'default' => 'id,en', 'label' => 'Bahasa artikel (kode ISO, pisah koma)', 'help' => 'Contoh: id,en atau id,en,ms. Maksimal 6. Tiap bahasa harus ada di Polylang jika dipakai. Bahasa yang belum ter-generate untuk video lama bisa dilengkapi dari halaman Video.' ],
			'lang_id'             => [ 'section' => 'publish', 'type' => 'text', 'default' => 'id', 'label' => 'Slug Polylang untuk Indonesia', 'help' => 'Hanya perlu diubah jika slug bahasa Indonesia di Polylang bukan id. Dicocokkan otomatis dengan locale bila tidak ada.' ],
			'lang_en'             => [ 'section' => 'publish', 'type' => 'text', 'default' => 'en', 'label' => 'Slug Polylang untuk Inggris', 'help' => 'Hanya perlu diubah jika slug bahasa Inggris di Polylang bukan en. Dicocokkan otomatis dengan locale bila tidak ada.' ],

			// Notify.
			'notify_email'        => [ 'section' => 'notify', 'type' => 'email', 'default' => '', 'label' => 'Email penerima notifikasi', 'help' => 'Kosong = email admin situs.' ],
			'smtp_enabled'        => [ 'section' => 'notify', 'type' => 'bool', 'default' => 0, 'label' => 'Kirim email lewat SMTP' ],
			'smtp_host'           => [ 'section' => 'notify', 'type' => 'text', 'default' => '', 'label' => 'SMTP host' ],
			'smtp_port'           => [ 'section' => 'notify', 'type' => 'number', 'default' => 587, 'min' => 1, 'max' => 65535, 'label' => 'SMTP port' ],
			'smtp_secure'         => [ 'section' => 'notify', 'type' => 'select', 'default' => 'tls', 'label' => 'Enkripsi SMTP', 'options' => [ 'tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'Tanpa enkripsi' ] ],
			'smtp_user'           => [ 'section' => 'notify', 'type' => 'text', 'default' => '', 'label' => 'SMTP user' ],
			'smtp_pass'           => [ 'section' => 'notify', 'type' => 'secret', 'default' => '', 'label' => 'SMTP password' ],
			'smtp_from'           => [ 'section' => 'notify', 'type' => 'email', 'default' => '', 'label' => 'Alamat pengirim' ],
			'smtp_from_name'      => [ 'section' => 'notify', 'type' => 'text', 'default' => 'Shortsmith', 'label' => 'Nama pengirim' ],
			'heartbeat_url'       => [ 'section' => 'notify', 'type' => 'url', 'default' => '', 'label' => 'URL heartbeat (opsional)', 'help' => 'Di-ping setelah tiap run sukses. Pakai monitor eksternal (mis. UptimeRobot heartbeat, Healthchecks) agar cron yang mati terdeteksi dari luar.' ],

			// Retention.
			'retention_rows'      => [ 'section' => 'retention', 'type' => 'number', 'default' => 500, 'min' => 50, 'max' => 100000, 'label' => 'Batas baris data', 'help' => 'Di atas batas ini, data berat (payload AI, transkrip) video lama dihapus. Baris minimal (ID video, ID post) tetap disimpan agar deteksi duplikasi tetap bekerja.' ],
			'retention_days'      => [ 'section' => 'retention', 'type' => 'number', 'default' => 90, 'min' => 7, 'max' => 3650, 'label' => 'Batas umur data (hari)' ],
			'uninstall_delete'    => [ 'section' => 'retention', 'type' => 'bool', 'default' => 0, 'label' => 'Hapus semua data plugin saat uninstall', 'help' => 'Artikel yang sudah terbit tidak pernah dihapus.' ],
		];

		// Fields shown only when another field has a given value (used by the admin form).
		$show_if = [
			'provider'        => 'ai_enabled=1',
			'gemini_api_key'  => 'ai_enabled=1&provider=gemini',
			'gemini_model'    => 'ai_enabled=1&provider=gemini',
			'openai_base_url' => 'ai_enabled=1&provider=openai',
			'openai_api_key'  => 'ai_enabled=1&provider=openai',
			'openai_model'    => 'ai_enabled=1&provider=openai',
			'glossary'        => 'ai_enabled=1',
			'prompt_style'    => 'ai_enabled=1',
			'monthly_token_budget' => 'ai_enabled=1',
		];
		foreach ( [ 'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_from_name' ] as $k ) {
			$show_if[ $k ] = 'smtp_enabled=1';
		}
		foreach ( $show_if as $k => $cond ) {
			$schema[ $k ]['show_if'] = $cond;
		}

		self::$schema_cache = $schema;
		return $schema;
	}

	public static function secret_keys(): array {
		return array_keys( array_filter( self::schema(), static fn( $f ) => 'secret' === $f['type'] ) );
	}

	public static function defaults(): array {
		return array_map( static fn( $f ) => $f['default'], self::schema() );
	}

	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored = (array) get_option( self::OPTION, [] );
		foreach ( self::secret_keys() as $key ) {
			if ( isset( $stored[ $key ] ) ) {
				$stored[ $key ] = Crypto::decrypt( (string) $stored[ $key ] );
			}
		}
		self::$cache = array_merge( self::defaults(), $stored );
		return self::$cache;
	}

	public static function get( string $key, $default = null ) {
		$all = self::all();
		return $all[ $key ] ?? $default;
	}

	/** Masked display for secrets: first and last 4 characters. */
	public static function mask( string $value ): string {
		$n = strlen( $value );
		if ( $n <= 8 ) {
			return str_repeat( '•', $n );
		}
		return substr( $value, 0, 4 ) . '…' . substr( $value, -4 );
	}

	/** Use form values for this request only (connection test without saving). */
	public static function override( array $clean ): void {
		self::$cache = array_merge( self::defaults(), $clean );
	}

	public static function min_words(): int {
		return max( self::SEO_MIN_WORDS, (int) self::get( 'min_words', 600 ) );
	}

	/** Notification recipient email, falling back to the admin email. */
	public static function recipient(): string {
		$email = (string) self::get( 'notify_email', '' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	/** @param array $raw Unslashed form input. */
	public static function sanitize( array $raw ): array {
		$current = self::all();
		$out     = [];

		foreach ( self::schema() as $key => $f ) {
			$val = $raw[ $key ] ?? null;

			switch ( $f['type'] ) {
				case 'bool':
					$out[ $key ] = empty( $val ) ? 0 : 1;
					break;
				case 'secret':
					$v           = is_string( $val ) ? trim( $val ) : '';
					$out[ $key ] = '' !== $v ? $v : (string) ( $current[ $key ] ?? '' );
					break;
				case 'select':
					$v           = is_scalar( $val ) ? (string) $val : '';
					$out[ $key ] = array_key_exists( $v, $f['options'] ) ? $v : (string) $f['default'];
					break;
				case 'number':
					if ( is_numeric( $val ) ) {
						$n = ! empty( $f['float'] ) ? (float) $val : (int) $val;
						$n = max( $f['min'], min( $f['max'], $n ) );
					} else {
						$n = $f['default'];
					}
					$out[ $key ] = $n;
					break;
				case 'textarea':
					$out[ $key ] = is_string( $val ) ? sanitize_textarea_field( $val ) : '';
					break;
				case 'langs':
					$list        = is_string( $val ) ? Languages::parse( $val ) : [];
					$out[ $key ] = implode( ',', $list ?: [ 'id', 'en' ] );
					break;
				case 'email':
					$out[ $key ] = is_string( $val ) ? sanitize_email( $val ) : '';
					break;
				case 'url':
					$out[ $key ] = is_string( $val ) ? esc_url_raw( trim( $val ) ) : '';
					break;
				default:
					$out[ $key ] = is_string( $val ) ? sanitize_text_field( $val ) : (string) $f['default'];
			}
		}

		return $out;
	}

	public static function save( array $clean ): void {
		$store = $clean;
		foreach ( self::secret_keys() as $key ) {
			$store[ $key ] = Crypto::encrypt( (string) ( $clean[ $key ] ?? '' ) );
		}
		update_option( self::OPTION, $store, false );
		self::$cache = null;
	}
}

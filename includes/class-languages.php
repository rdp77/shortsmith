<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** Article target languages and the video => post mapping per language. Mostly pure functions. */
class Languages {
	const MAX = 6;

	const NAMES = [
		'id' => 'Indonesian',
		'en' => 'English',
		'ms' => 'Malay',
		'ar' => 'Arabic',
		'zh' => 'Chinese',
		'ja' => 'Japanese',
		'ko' => 'Korean',
		'es' => 'Spanish',
		'fr' => 'French',
		'de' => 'German',
		'pt' => 'Portuguese',
		'ru' => 'Russian',
		'hi' => 'Hindi',
		'tr' => 'Turkish',
		'th' => 'Thai',
		'vi' => 'Vietnamese',
		'nl' => 'Dutch',
		'it' => 'Italian',
	];

	/** "ID, en ,ms,xx!" => ['id','en','ms','xx'] (2-3 letter codes, unique, at most 6). */
	public static function parse( string $csv ): array {
		$out = [];
		foreach ( preg_split( '/[\s,;]+/', strtolower( $csv ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $code ) {
			if ( preg_match( '/^[a-z]{2,3}$/', $code ) && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return array_slice( $out, 0, self::MAX );
	}

	/** Target languages from settings (default id, en). */
	public static function targets(): array {
		$list = self::parse( (string) Settings::get( 'target_languages', 'id,en' ) );
		return $list ?: [ 'id', 'en' ];
	}

	public static function name( string $code ): string {
		return self::NAMES[ $code ] ?? strtoupper( $code );
	}

	/** Target languages that do not have an article yet. */
	public static function missing( array $targets, array $posts ): array {
		$have = array_keys( array_filter( $posts ) );
		return array_values( array_diff( $targets, $have ) );
	}

	/**
	 * Language => post ID map from a video row. Uses posts_json, or the legacy post_id_id/post_id_en columns.
	 *
	 * @return array<string,int>
	 */
	public static function posts_map( array $row ): array {
		$map  = [];
		$json = json_decode( (string) ( $row['posts_json'] ?? '' ), true );
		if ( is_array( $json ) ) {
			foreach ( $json as $lang => $pid ) {
				if ( (int) $pid > 0 ) {
					$map[ (string) $lang ] = (int) $pid;
				}
			}
		}
		if ( ! $map ) {
			if ( (int) ( $row['post_id_id'] ?? 0 ) > 0 ) {
				$map['id'] = (int) $row['post_id_id'];
			}
			if ( (int) ( $row['post_id_en'] ?? 0 ) > 0 ) {
				$map['en'] = (int) $row['post_id_en'];
			}
		}
		return $map;
	}

	/** DB columns to save: posts_json plus the legacy id/en columns. */
	public static function db_columns( array $posts ): array {
		return [
			'posts_json' => wp_json_encode( $posts ),
			'post_id_id' => (int) ( $posts['id'] ?? 0 ),
			'post_id_en' => (int) ( $posts['en'] ?? 0 ),
		];
	}

	/** Language code used in the Polylang settings for a given ISO code. */
	public static function configured_code( string $iso ): string {
		if ( 'id' === $iso ) {
			return (string) Settings::get( 'lang_id' ) ?: 'id';
		}
		if ( 'en' === $iso ) {
			return (string) Settings::get( 'lang_en' ) ?: 'en';
		}
		return $iso;
	}

	/**
	 * Language code stored with an article: the Polylang slug, or the configured code without Polylang.
	 *
	 * @throws Config_Error When the language does not exist in Polylang.
	 */
	public static function site_code( string $iso ): string {
		$code = self::configured_code( $iso );
		return Polylang_Bridge::active() ? Polylang_Bridge::map( [ $iso => [ $code, $iso ] ] )[ $iso ] : $code;
	}

	/**
	 * Fixed text that appears inside published articles, per language. Unknown languages fall back to English.
	 * note: %s = link to the video (its text is the "video" label).
	 */
	const LABELS = [
		'id' => [ 'faq' => 'Pertanyaan yang sering diajukan', 'video' => 'video ini', 'note' => 'Artikel ini dibuat dengan bantuan AI dari %s.', 'play' => 'Putar video', 'related' => 'Baca juga' ],
		'en' => [ 'faq' => 'Frequently asked questions', 'video' => 'this video', 'note' => 'This article was created with AI assistance from %s.', 'play' => 'Play video', 'related' => 'Related articles' ],
		'ms' => [ 'faq' => 'Soalan lazim', 'video' => 'video ini', 'note' => 'Artikel ini dihasilkan dengan bantuan AI daripada %s.', 'play' => 'Main video', 'related' => 'Baca juga' ],
		'ar' => [ 'faq' => 'الأسئلة الشائعة', 'video' => 'هذا الفيديو', 'note' => 'كُتبت هذه المقالة بمساعدة الذكاء الاصطناعي استنادًا إلى %s.', 'play' => 'تشغيل الفيديو', 'related' => 'مقالات ذات صلة' ],
		'zh' => [ 'faq' => '常见问题', 'video' => '此视频', 'note' => '本文在 AI 的协助下根据%s撰写。', 'play' => '播放视频', 'related' => '相关文章' ],
		'ja' => [ 'faq' => 'よくある質問', 'video' => 'この動画', 'note' => 'この記事は%sをもとに AI の支援を受けて作成されました。', 'play' => '動画を再生', 'related' => '関連記事' ],
		'ko' => [ 'faq' => '자주 묻는 질문', 'video' => '이 영상', 'note' => '이 글은 %s을(를) 바탕으로 AI의 도움을 받아 작성되었습니다.', 'play' => '동영상 재생', 'related' => '관련 글' ],
		'es' => [ 'faq' => 'Preguntas frecuentes', 'video' => 'este video', 'note' => 'Este artículo se creó con ayuda de IA a partir de %s.', 'play' => 'Reproducir video', 'related' => 'Artículos relacionados' ],
		'fr' => [ 'faq' => 'Questions fréquentes', 'video' => 'cette vidéo', 'note' => "Cet article a été rédigé avec l'aide de l'IA à partir de %s.", 'play' => 'Lire la vidéo', 'related' => 'Articles similaires' ],
		'de' => [ 'faq' => 'Häufig gestellte Fragen', 'video' => 'diesem Video', 'note' => 'Dieser Artikel wurde mit KI-Unterstützung auf Basis von %s erstellt.', 'play' => 'Video abspielen', 'related' => 'Ähnliche Artikel' ],
		'pt' => [ 'faq' => 'Perguntas frequentes', 'video' => 'este vídeo', 'note' => 'Este artigo foi criado com a ajuda de IA a partir de %s.', 'play' => 'Reproduzir vídeo', 'related' => 'Artigos relacionados' ],
		'ru' => [ 'faq' => 'Часто задаваемые вопросы', 'video' => 'этого видео', 'note' => 'Эта статья создана с помощью ИИ на основе %s.', 'play' => 'Воспроизвести видео', 'related' => 'Похожие статьи' ],
		'hi' => [ 'faq' => 'अक्सर पूछे जाने वाले प्रश्न', 'video' => 'इस वीडियो', 'note' => 'यह लेख %s के आधार पर AI की सहायता से बनाया गया है।', 'play' => 'वीडियो चलाएँ', 'related' => 'संबंधित लेख' ],
		'tr' => [ 'faq' => 'Sıkça sorulan sorular', 'video' => 'bu video', 'note' => 'Bu makale %s temel alınarak yapay zekâ desteğiyle hazırlandı.', 'play' => 'Videoyu oynat', 'related' => 'İlgili yazılar' ],
		'th' => [ 'faq' => 'คำถามที่พบบ่อย', 'video' => 'วิดีโอนี้', 'note' => 'บทความนี้สร้างขึ้นด้วยความช่วยเหลือของ AI จาก%s', 'play' => 'เล่นวิดีโอ', 'related' => 'บทความที่เกี่ยวข้อง' ],
		'vi' => [ 'faq' => 'Câu hỏi thường gặp', 'video' => 'video này', 'note' => 'Bài viết này được tạo với sự hỗ trợ của AI từ %s.', 'play' => 'Phát video', 'related' => 'Bài viết liên quan' ],
		'nl' => [ 'faq' => 'Veelgestelde vragen', 'video' => 'deze video', 'note' => 'Dit artikel is met hulp van AI gemaakt op basis van %s.', 'play' => 'Video afspelen', 'related' => 'Gerelateerde artikelen' ],
		'it' => [ 'faq' => 'Domande frequenti', 'video' => 'questo video', 'note' => "Questo articolo è stato creato con l'aiuto dell'IA a partire da %s.", 'play' => 'Riproduci video', 'related' => 'Articoli correlati' ],
	];

	/** @param string $key faq | video | note | play | related */
	public static function label( string $code, string $key ): string {
		return self::LABELS[ $code ][ $key ] ?? self::LABELS['en'][ $key ];
	}

	/** AI disclosure sentence. $link is trusted HTML (already escaped by the caller). */
	public static function ai_note( string $code, string $link ): string {
		return sprintf( esc_html( self::label( $code, 'note' ) ), $link );
	}
}

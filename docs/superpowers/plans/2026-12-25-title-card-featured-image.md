# Title Card Featured Image Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give every article its own WebP title card as the featured image, instead of the YouTube thumbnail.

**Architecture:** `Title_Card` draws a card with GD and knows nothing about WordPress, so it is tested directly. `Featured_Image` stores cards in the media library, falls back to the YouTube thumbnail, and replaces old images. `Publisher` only calls `Featured_Image`.

**Tech Stack:** PHP 8.1+, GD with FreeType and WebP, WordPress 6.0+, Barlow Condensed (OFL).

**Spec:** `docs/superpowers/specs/2026-12-25-title-card-featured-image-design.md`

## Global Constraints

- Card: 1200x630 WebP, quality 90, flat background, near-black text, no gradient, icon, or decoration.
- Text contrast at least 4.5:1 on every background color.
- One card per article language. All languages of one video share one color.
- A failed image never stops publishing. An image the user chose is never replaced. Replaced images stay in the media library.
- The Short embed and its VideoObject schema do not change.
- No new dependencies. Follow `AGENTS.md`: English everywhere, `Shortsmith` namespace, `class-*.php`, AJAX through `Ajax::guard()`.
- Version 0.18.0. No database migration.
- Work on branch `title-card`. After code changes run `php tests/run.php` and `graphify update .`.

## Review Focus

1. A very long title or one very long word: the text shrinks and stays inside the card (Task 1).
2. A title stored with HTML entities (`Tips &amp; Trik`): the card shows `Tips & Trik` (Task 1).
3. A keyword of four or more words: it wraps to two lines and stays readable (Task 1).
4. A title in an uncovered script: no empty boxes on the card, the thumbnail is used (Tasks 1 and 2).
5. One old article that cannot get a card: the replace button continues with the rest and does not loop forever (Task 3).

---

### Task 1: Draw the card

**Files:**
- Create: `assets/fonts/BarlowCondensed-SemiBold.ttf`, `assets/fonts/BarlowCondensed-ExtraBold.ttf`, `assets/fonts/OFL.txt`
- Create: `includes/class-title-card.php`
- Test: `tests/run.php`

**Interfaces:**
- Produces, all static on `Shortsmith\Title_Card`:
  - `const VERSION = '1'`, `const WIDTH = 1200`, `const HEIGHT = 630`, `const INK = '17130f'`
  - `const COLORS = [ 'e8593a', 'f0b91f', '8fb8de', '6fbf8b', 'f29bb0', '4fb8b0' ]`
  - `supported(): bool`: `imagewebp` and `imagettftext` exist and `gd_info()['WebP Support']` is true
  - `text( string $s ): string`: strips tags, decodes entities, collapses whitespace
  - `covers( string $s ): bool`
  - `color( string $video_id ): string`: `COLORS[ crc32( $video_id ) % count( COLORS ) ]`
  - `layout( string $title, string $keyword, string $domain ): array`: list of `[ 'role' => 'title'|'domain'|'keyword', 'text' => string, 'font' => string, 'size' => float, 'x' => int, 'y' => int, 'box' => [ left, top, right, bottom ] ]`, one entry per line of text
  - `render( string $title, string $keyword, string $domain, string $video_id ): string`: WebP bytes, throws `\RuntimeException`

- [ ] **Step 1: Add the fonts**

Download the three files from `https://raw.githubusercontent.com/google/fonts/main/ofl/barlowcondensed/` (`OFL.txt` included).
Run: `ls -l assets/fonts`
Expected: two TTF files of about 110 KB and `OFL.txt`.

- [ ] **Step 2: Write the failing tests**

Add `Title_Card` to the `use` line of `tests/run.php`, then before the final `echo`:

```php
// ---- Title_Card
$long = 'Cara Aman Upload File di Laravel Tanpa Membuka Celah Keamanan pada Server Produksi Milik Perusahaan Anda';
t( 'card: entities decoded', Title_Card::text( "Tips &amp; <b>Trik</b>\n Laravel" ), 'Tips & Trik Laravel' );
foreach ( [ 'Cara Aman: 5 Tips & “Trik”', 'Où développer en français ?', 'Hướng dẫn tải tệp', 'Yazılım İpuçları' ] as $s ) {
	t( "card: covers {$s}", Title_Card::covers( $s ), true );
}
foreach ( [ 'よくある質問', 'Привет', 'الأسئلة', 'हिन्दी', 'คำถาม', 'Tips 🔥' ] as $s ) {
	t( "card: does not cover {$s}", Title_Card::covers( $s ), false );
}
t( 'card: color is stable per video', Title_Card::color( 'AAAAAAAAAAA' ), Title_Card::color( 'AAAAAAAAAAA' ) );

$lum = static function ( string $hex ): float {
	$c = array_map( static fn( $h ) => ( $v = hexdec( $h ) / 255 ) <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4, str_split( $hex, 2 ) );
	return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
foreach ( Title_Card::COLORS as $hex ) {
	t( "card: contrast on {$hex}", ( $lum( $hex ) + 0.05 ) / ( $lum( Title_Card::INK ) + 0.05 ) >= 4.5, true );
}

t( 'card: GD with FreeType and WebP is available for the tests', Title_Card::supported(), true );
$overlap = static fn( $a, $b ) => $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
foreach ( [
	'short'         => [ 'Apa Itu Cloudflare Turnstile?', 'Turnstile' ],
	'long title'    => [ $long, 'upload file' ],
	'long word'     => [ str_repeat( 'Keamanan', 12 ), str_repeat( 'keamanan', 6 ) ],
	'long keyword'  => [ 'Cara Aman Upload File di Laravel', 'cara upload file aman di laravel' ],
	'no keyword'    => [ $long, '' ],
	'short, no key' => [ 'Laravel', '' ],
] as $name => [ $title, $keyword ] ) {
	$lines  = Title_Card::layout( $title, $keyword, 'domain-yang-cukup-panjang.example.com' );
	$inside = true;
	$clear  = true;
	foreach ( $lines as $i => $a ) {
		$bottom = 'keyword' === $a['role'] ? $a['box'][3] <= 660 : $a['box'][3] <= 600;
		$inside = $inside && $a['box'][0] >= 40 && $a['box'][1] >= 30 && $a['box'][2] <= 1160 && $bottom;
		foreach ( array_slice( $lines, $i + 1 ) as $b ) {
			$clear = $clear && ( $a['role'] === $b['role'] || ! $overlap( $a['box'], $b['box'] ) );
		}
	}
	$text = static fn( $role ) => implode( ' ', array_column( array_filter( $lines, static fn( $l ) => $role === $l['role'] ), 'text' ) );
	t( "card layout, {$name}: inside the card", $inside, true );
	t( "card layout, {$name}: nothing overlaps", $clear, true );
	t( "card layout, {$name}: full title kept", $text( 'title' ), $title );
	t( "card layout, {$name}: full keyword kept", $text( 'keyword' ), $keyword );
}
$key = array_filter( Title_Card::layout( 'Cara Aman Upload File di Laravel', 'cara upload file aman di laravel', 'a.com' ), static fn( $l ) => 'keyword' === $l['role'] );
t( 'card layout: long keyword uses two lines', count( $key ), 2 );

$webp = Title_Card::render( 'Apa Itu Cloudflare Turnstile?', 'Turnstile', 'a.com', 'AAAAAAAAAAA' );
$info = getimagesizefromstring( $webp );
t( 'card: 1200x630 WebP', [ $info[0], $info[1], $info['mime'] ], [ 1200, 630, 'image/webp' ] );
```

- [ ] **Step 3: Run the tests to see them fail**

Run: `php tests/run.php`
Expected: fatal error, class `Shortsmith\Title_Card` not found.

- [ ] **Step 4: Implement `Title_Card`**

Measure with `imagettfbbox` (GD sizes are points: px = pt x 96 / 72). Decisions:

- Margin 60 px. Domain: SemiBold 30 px, top right, shrunk to at most 320 px wide.
- Title: SemiBold, line height 1.02, starts at 77 px and shrinks in steps of 2 px until it fits its area. Words wrap greedily and are never cut. Width is 720 px, so it always clears the domain. It must end at least 30 px above the keyword.
- Title without a keyword: starts at 150 px, uses the full 1080 px width below the domain, and ends by 570 px.
- Keyword: ExtraBold, as large as fits 1080 px, at most 370 px. If one line would be under 170 px and there are several words, use the two-line split with the most even widths, at most 170 px. The last baseline sits just below the card edge, so about 6% of the letter height is cropped.
- `covers()` matches the whole string against the font's characters:
  `20-7E A0-113 116-12B 12D-131 133-137 139-13E 140-148 14A-14D 14F-17E 1A0-1A1 1AF-1B0 218-21B 1E80-1E85 1EA0-1EF9 2010 2013-2014 2018-201A 201C-201E 2020-2022 2026 20AC 2122 2212`
- `render()` throws when GD is unsupported or `imagewebp` fails or returns no bytes. Capture the output with `ob_start()` and always close the buffer.

- [ ] **Step 5: Run the tests**

Run: `php tests/run.php`
Expected: `0 failed`.

- [ ] **Step 6: Look at real cards**

Write the six cases above, plus a Vietnamese title, to `$HOME/.cache/shortsmith-cards/` as WebP and open each one. PHP runs in a container here and cannot use `/tmp`.
Expected: matches mockup A, the keyword is readable, the text edges are clean, and the card is still readable at 220 px wide. Adjust sizes if not, then rerun Step 5.

- [ ] **Step 7: Commit**

```bash
git add assets/fonts includes/class-title-card.php tests/run.php
git commit -m "Draw article title cards as WebP"
```

---

### Task 2: Use the card when publishing and refreshing

**Files:**
- Create: `includes/class-featured-image.php`
- Modify: `includes/class-publisher.php` (`create`, `update_posts`; remove `sideload_thumbnail`)
- Modify: `includes/class-settings.php:71`, `includes/class-ajax.php:309`
- Test: `tests/run.php`

**Interfaces:**
- Consumes: `Title_Card` from Task 1.
- Produces, all static on `Shortsmith\Featured_Image`:
  - `const META = '_shortsmith_card'`: attachment meta holding the card's fingerprint
  - `fingerprint( string $title, string $keyword, string $domain, string $video_id ): string`: pure, SHA-1 that includes `Title_Card::VERSION`
  - `is_youtube( string $source_url ): bool`: pure, true for `https://i.ytimg.com/vi/...`
  - `create( string $vid, string $title, string $keyword, string $lang_code ): int`: card, else thumbnail, else 0
  - `card( string $vid, string $title, string $keyword, string $lang_code ): int`: card only, throws `\RuntimeException` with the reason
  - `refresh( int $post_id, string $vid, string $title, string $keyword, string $lang_code ): void`

- [ ] **Step 1: Write the failing tests**

```php
// ---- Featured_Image
$fp = Featured_Image::fingerprint( 'Judul', 'kunci', 'a.com', 'AAAAAAAAAAA' );
t( 'featured: same input, same card', Featured_Image::fingerprint( 'Judul', 'kunci', 'a.com', 'AAAAAAAAAAA' ), $fp );
t( 'featured: new title, new card', Featured_Image::fingerprint( 'Judul baru', 'kunci', 'a.com', 'AAAAAAAAAAA' ) === $fp, false );
t( 'featured: new keyword, new card', Featured_Image::fingerprint( 'Judul', 'lain', 'a.com', 'AAAAAAAAAAA' ) === $fp, false );
t( 'featured: YouTube source', Featured_Image::is_youtube( 'https://i.ytimg.com/vi/AAAAAAAAAAA/maxresdefault.jpg' ), true );
t( 'featured: other source', Featured_Image::is_youtube( 'https://example.com/i.ytimg.com/vi/a.jpg' ), false );
t( 'featured: no source', Featured_Image::is_youtube( '' ), false );
```

Run: `php tests/run.php`
Expected: class `Shortsmith\Featured_Image` not found.

- [ ] **Step 2: Implement `Featured_Image`**

- `card()`: clean the title and keyword with `Title_Card::text()`. Throw when `supported()` is false or `covers()` is false for either. Write the bytes to a `wp_tempnam()` file, store it with `media_handle_sideload()` as `{sanitize_title(title)}.webp`, and remove the temp file on failure. Set the alt text to the title and save the fingerprint in `META`.
- Domain: host of `home_url()` without a leading `www.`.
- `create()`: call `Lock::touch()`, try `card()`, and on any `\Throwable` log warning `title_card_failed` with the reason and use the thumbnail. Move `sideload_thumbnail()` here unchanged.
- Set the attachment language with `pll_set_post_language()` when Polylang is active and `media_translated()` is true, for cards and thumbnails.
- `refresh()`: return early unless the current featured image has `META` and its fingerprint differs. Otherwise call `create()` and set the result only when it is above 0.

- [ ] **Step 3: Connect `Publisher`**

- `create()`: when `featured_image` is on, each article calls `Featured_Image::create( $vid, $art['title'], (string) ( $art['focus_keyword'] ?? '' ), $codes[ $key ] )`. Remove all `$shared` logic: an existing article's image has the wrong language.
- `update_posts()`: after each successful update, call `Featured_Image::refresh()` when `featured_image` is on.

- [ ] **Step 4: Update the admin text**

- Setting label: `Create a title card as the featured image`
- Setting help: `A WebP image with the article title and keyword, in the article language. The YouTube thumbnail is used when a card cannot be created.`
- Polylang check: `on (each image gets the language of its article)` / `off (images have no language)`

- [ ] **Step 5: Verify**

Run: `php tests/run.php && find includes -name '*.php' -print0 | xargs -0 -n1 php -l | grep -v '^No syntax'; grep -rn "sideload_thumbnail\|\$shared" includes`
Expected: `0 failed`, no syntax errors, and `sideload_thumbnail` only in `class-featured-image.php`.

- [ ] **Step 6: Commit**

```bash
git add includes tests/run.php
git commit -m "Use title cards as featured images"
```

---

### Task 3: Replace old thumbnails, docs, and version

**Files:**
- Modify: `includes/class-featured-image.php`, `includes/class-ajax.php`, `includes/class-admin.php` (`page_settings`), `assets/admin.js` (test button handler)
- Modify: `shortsmith.php`, `CHANGELOG.md`, `README.md`
- Test: `tests/run.php`

**Interfaces:**
- Consumes: `Featured_Image::card()` and `is_youtube()` from Task 2.
- Produces:
  - `Featured_Image::replace_old( int $after, int $limit = 5 ): array{replaced:int,failed:string[],next:int}`: `next` is the last post ID handled, or 0 when nothing is left
  - AJAX action `shortsmith_replace_thumbnails`, input `after` (int), which adds `next`, `replaced`, and `failed` to the usual result fields

- [ ] **Step 1: Implement `replace_old()`**

Query posts by ascending ID above `$after`, joined to `_shortsmith_video_id` and to a featured image whose `_source_url` starts with `https://i.ytimg.com/vi/`. Use `$wpdb->prepare` and `esc_like`, and exclude `trash` and `auto-draft`. For each post, call `card()` with its title, `_shortsmith_focus_keyword`, and `_shortsmith_lang`, then `set_post_thumbnail()`. On failure keep the old image and add `#ID: reason` to `failed`. Always advancing by ID is what prevents an endless loop. Recheck the source with `is_youtube()` before replacing.

- [ ] **Step 2: Add the AJAX handler**

`handle_replace_thumbnails()` starts with `self::guard()`, reads `after` with `absint`, and logs `thumbnails_replaced` when a batch replaced something. When `Title_Card::supported()` is false, return a failed result: `This server cannot create title cards` with the line `PHP needs the GD extension with FreeType and WebP support.`

- [ ] **Step 3: Add the button**

In the publish section, after the Polylang box:

- Title: `Old featured images`
- Text: `Replaces YouTube thumbnails on existing articles with title cards. Uses no AI tokens. Images you chose yourself are not changed, and the old files stay in the media library.`
- Button: `Replace old thumbnails` (`data-ss-test="replace_thumbnails"`)

In the click handler, when the response has `next > 0`, post again with `after = next`. Add up the counts, show `Replacing... N done` while it runs, and keep the button disabled until the end. If a request fails partway, show the error with the number already done. Other test buttons behave as before.

Final result: title `N thumbnails replaced`, then the failed lines. With nothing to do: `There are no old thumbnails to replace.`

- [ ] **Step 4: Guard the browser logic**

Run: `node --check assets/admin.js && php tests/run.php`
Expected: no syntax error and `0 failed`.

- [ ] **Step 5: Test in WordPress**

On a disposable WordPress install with the plugin, never the live site:
1. Publish one video in two languages: two different WebP cards in the same color, each with its own alt text, and the Short still plays.
2. Give three old posts a YouTube thumbnail and one a custom image, with one Japanese title among the three. Press the button: two replaced, one reported, the custom image unchanged. Press again: it ends, and reports only the Japanese one.
3. Refresh an article so its title changes: the card changes. Repeat with a custom image: it stays.

If no such install is available, say clearly that this step was not done.

- [ ] **Step 6: Docs and version**

- `shortsmith.php`: `0.18.0` in the header and the constant.
- `CHANGELOG.md`: `## [0.18.0]` with the date of the change. Added: title cards and the replace button. Changed: one image per article language.
- `README.md`: describe the cards, the GD/FreeType/WebP requirement, the fallback, and the button. Add `assets/fonts` and its OFL license to the layout.

- [ ] **Step 7: Final checks and commit**

Run: `php tests/run.php && graphify update . && git archive --format=zip HEAD assets | bsdtar -tf - | grep fonts`
Expected: `0 failed`, and all three font files listed.

```bash
git add shortsmith.php includes assets tests CHANGELOG.md README.md docs
git commit -m "Replace old thumbnails with title cards and bump to 0.18.0"
```

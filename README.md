# Shortsmith

Built by **rdp77** ([ravidwiputra.web.id](https://ravidwiputra.web.id)).

A personal WordPress plugin that turns **your own YouTube Shorts** into two articles (Indonesian and English) with FAQ and schema, then publishes them automatically every week.

- PHP 8.1+, WordPress 6.0+
- No OAuth: static API keys only (YouTube Data API, Supadata, and an OpenAI-compatible endpoint such as Gemini or OpenAI)

> The admin UI is in Indonesian. Button and menu labels below are quoted exactly as they appear, with an English translation in parentheses.

## Installation

1. Copy the `shortsmith` folder to `wp-content/plugins/` and activate it. Database migrations run automatically on activation.
2. Open **Shortsmith > Pengaturan** (Settings) and fill in the Channel ID, YouTube API key, and the AI provider API key.
3. Click **Tes YouTube** (Test YouTube) and **Tes koneksi AI** (Test AI connection) in their tabs. Tests use the values currently in the form, so you can try them before saving. The AI tab also has **Tes dengan video** (Test with video), which fetches the Supadata transcript for one video and generates an article from it without saving anything. **Ambil daftar model** (Fetch model list) next to the model field loads model IDs from the provider's `GET /models`; you can still type a model name manually.
4. Fill in SMTP and the recipient email in the Notifikasi (Notifications) tab, then click **Kirim email tes** (Send test email).
5. Open **Shortsmith > Video**, click **Dry-run sekarang** (Dry-run now), and review the output on 5-10 Shorts before enabling auto-publish (or set the publish mode to "draft" first).
6. To process today without waiting for the weekly schedule, click **Proses sekarang** (Process now) on the Job card (progress and logs show live). If WP-Cron does not pick up the job, use **Jalankan langsung di halaman ini** (Run directly on this page).

The changelog is available at **Shortsmith > Changelog** or in `CHANGELOG.md`.

## Cron (recommended, aaPanel)

Disable the built-in WP-Cron and call it from the server cron every 5 minutes:

```php
// wp-config.php
define( 'DISABLE_WP_CRON', true );
```

```
*/5 * * * * curl -s https://your-domain.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

Set the **heartbeat URL** to an external monitor (e.g. an UptimeRobot heartbeat) so a dead cron is detected from outside.

## Transcripts (Supadata) and no-AI mode

- Fill in the **Supadata API key** in the Transkrip (Transcript) tab. Transcripts are fetched via `GET /v1/transcript`, **stored in the database** once per video, then used by the AI or published directly.
- `auto` mode uses YouTube captions and falls back to Supadata AI transcription when none exist; `native` uses captions only (1 credit); `generate` always uses AI (2 credits per minute).
- **Aktifkan AI** (Enable AI, AI tab): when disabled, the transcript becomes a single article in the video's language, with no FAQ and no translation.
- On the **Video** page, each video can be processed directly: "Buat artikel (AI)" (Create article, AI), "Buat artikel tanpa AI" (Create article without AI), or "Dry-run".
- **Minimum length standard** (default 600 words, never below 300 for SEO): the AI is asked to reach it, with one automatic rewrite if it falls short. Output that is still too short is saved as a draft.

## Multiple languages and filling in missing ones

- **Pengaturan > Jadwal dan penerbitan > Bahasa artikel** (Settings > Schedule and publishing > Article languages): comma-separated ISO codes (default `id,en`, max 6). A normal run creates all target languages.
- Videos that have only some languages (e.g. Indonesian only) get a dashed badge in the Artikel (Article) column. Click **Buat bahasa yang belum ada (EN)** (Create missing languages) on the video row, or **Lengkapi bahasa yang belum ada** (Complete missing languages) on the Job card for all videos.
- Extra languages are created from the already published article (adaptation, not word-for-word translation), follow the source article's status, and are linked as Polylang translations. If they fail the quality gate, they are saved as drafts. The status of already published videos does not change.
- Every language in use must exist in Polylang. A language that cannot be found stops processing before any post is created.

## Polylang

- Language codes in the settings (default `id` and `en`) are matched to Polylang languages by slug or locale. If the language does not exist in Polylang yet, the video is marked `failed` and an email is sent **before** any post is created.
- Each post's language is verified after being set, then categories, tags, and the thumbnail are created per language, and the articles are linked as translations.
- **Pengaturan > Jadwal dan penerbitan > Uji Polylang** (Test Polylang): "Periksa Polylang" (Check Polylang) shows detected languages and the state of the latest articles. "Perbaiki bahasa artikel yang sudah terbit" (Fix language of published articles) resets the language and translation links of older articles. Per-video buttons are in the Video list.
- No-AI mode produces only one article (the transcript's language), so there are no other language versions.

## Article structure

AI mode produces: an opening paragraph without a heading, 3-5 descriptive `<h2>` sections, a conclusion, a 3-5 item FAQ, and the minimum length from the settings. The quality gate checks length, headings, FAQ, and language. If anything fails, the AI is asked to rewrite once before the article is either published or saved as a draft.

## Flow

```mermaid
flowchart TD
    A["Weekly scheduler (site timezone)<br/>or Process now / WP-CLI"] --> B["Fetch channel RSS"]
    B --> C{"New video?"}
    C -- Yes --> D{"Short? (≤ 180 s)"}
    D -- No --> SK["Status: skipped"]
    D -- Yes --> PEN["Status: pending"]
    C -- No --> QU
    PEN --> QU["Queue: pending + failed with < 3 attempts<br/>(max videos per run)"]

    QU --> T["1. Fetch transcript via Supadata<br/>(stored in DB once per video)"]
    T --> TC{"Transcript needed<br/>but missing?"}
    TC -- Yes --> NT["Status: needs_transcript + email"]
    TC -- No --> G{"AI enabled?"}

    G -- Yes --> AI["2. AI writes article per language + FAQ"]
    AI --> QA{"Quality gate"}
    QA -- Fail --> RW["AI rewrites once"]
    RW --> QG
    QA -- Pass --> QG
    G -- No --> PL["2. Transcript becomes one article<br/>(video language, no FAQ)"]
    PL --> QG

    QG{"3. Quality gate<br/>length, headings, FAQ, language"} --> DUP{"Similar to an<br/>existing post?"}
    DUP -- Yes --> DU["Status: duplicate + email"]
    DUP -- No --> DRY{"Dry-run?"}
    DRY -- Yes --> DR["Status: dryrun (nothing published)"]
    DRY -- No --> LANG{"All languages exist<br/>in Polylang?"}
    LANG -- No --> FL["Status: failed + email<br/>(no post created)"]
    LANG -- Yes --> GATE{"Passed quality gate?"}
    GATE -- No --> DRF["Save as draft + email"]
    GATE -- Yes --> PUB["Publish or schedule<br/>(publish mode, daily limit, publish delay)"]
    PUB --> LNK["Set language, categories, tags, thumbnail<br/>link Polylang translations"]
    DRF --> LNK

    LNK --> W["After the queue: check published videos"]
    W --> WC{"Deleted, private,<br/>or title changed?"}
    WC -- Yes --> WE["Flag in log + email"]
    WC -- No --> END["Summary + heartbeat ping"]
    WE --> END
```

Any unexpected error marks the video `failed` and sends an email; it is retried on the next run (up to 3 attempts). A separate cleanup cron runs daily.

1. The scheduler (weekly, site timezone) fetches the channel RSS.
2. New videos are checked for duration; only Shorts (≤ 180 seconds) continue.
3. The transcript is fetched via Supadata and stored (required before the next step).
4. The AI builds the article JSON for ID + EN + FAQ (or, when AI is disabled, the transcript becomes the article directly).
5. Quality gate. Pass: published (or scheduled per the daily limit). Fail: draft + email.
6. Already published videos are checked: deleted/private/title changes are flagged in the log + email.
7. Every error is emailed immediately. A cleanup cron runs daily.

## AI providers

All providers use the OpenAI-compatible `/chat/completions` API. The AI only rewrites the Supadata transcript into a human-sounding article (humanizer rules based on [blader/humanizer](https://github.com/blader/humanizer), voice rules based on [article-writing-skills](https://github.com/IrtezaAsadRizvi/article-writing-skills)). It never reads the video itself.

| Provider | Base URL | Notes |
|---|---|---|
| Gemini (OpenAI-compatible) | `https://generativelanguage.googleapis.com/v1beta/openai` (fixed) | Uses the Gemini API key |
| OpenAI-compatible | Your own base URL | OpenAI, OpenRouter, Groq, local servers, etc. |

## Database migrations

Files in `migrations/` run in name order and are recorded in the `shortsmith_migrations` option. To add a migration, create a new file, e.g. `2026_12_15_000004_name.php`:

```php
<?php
return [
	'up'   => static function (): void { /* change schema */ },
	'down' => static function (): void { /* revert */ },
];
```

Bump `SHORTSMITH_VERSION` and note it in `CHANGELOG.md`. Pending migrations run automatically. WP-CLI:

```
wp shortsmith migrate              # run pending
wp shortsmith migrate --rollback   # revert the last one
```

## WP-CLI

```
wp shortsmith run [--dry-run] [--video=<id>]
wp shortsmith status
wp shortsmith cleanup
```

## Layout

```
shortsmith.php            bootstrap
includes/                 classes (autoload: Shortsmith\Quality_Gate => class-quality-gate.php)
migrations/               ordered database migrations
assets/                   embed facade + admin CSS
tests/run.php             pure logic tests (php tests/run.php)
uninstall.php             optional cleanup
CHANGELOG.md
```

## Security

- API keys and the SMTP password are stored encrypted with a key derived from the WordPress salts. If the salts in `wp-config.php` change, re-enter the keys.
- All admin actions use nonces and the `manage_options` capability.
- AI output is sanitized (`wp_kses_post`), JSON-LD is escaped, and video content is treated as data in the prompt.

## Important notes

- This plugin has not been tested on a real WordPress install yet. See "Known limitations" in `CHANGELOG.md`.
- Auto-publish means AI mistakes get indexed right away. Consider a 24-hour **publish delay** and a daily limit.

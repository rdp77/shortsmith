# Shortsmith

A personal WordPress plugin that turns **your own YouTube Shorts** into two articles (Indonesian and English) with FAQ and schema, then publishes them automatically every week.

- PHP 8.1+, WordPress 6.0+
- GD with FreeType and WebP for the title cards (without it, the YouTube thumbnail is used)
- No login flow: static keys only (YouTube Data API, Supadata, an OpenAI-compatible endpoint such as Gemini or OpenAI, and optionally a Google service account for Search Console)

> The admin UI is in English. Button and menu labels below are quoted exactly as they appear.

## Installation

1. Upload `shortsmith.zip` from the GitHub release under **Plugins > Add New > Upload Plugin** (or copy the `shortsmith` folder to `wp-content/plugins/`) and activate it. To update, upload the new zip and choose to replace the current version. Database migrations run automatically on activation.
2. Open **Shortsmith > Settings** and fill in the YouTube channels (one per line: `UC...` ID, `@handle`, or channel URL), the YouTube API key, and the AI provider API key.
3. Click **Test YouTube** and **Test AI connection** in their tabs. Tests use the values currently in the form, so you can try them before saving. The AI tab also has **Test with a video**, which fetches the Supadata transcript for one video and generates an article from it without saving anything. **Fetch model list** next to the model field loads model IDs from the provider's `GET /models`; you can still type a model name manually.
4. Fill in SMTP and the recipient email in the Notifications tab, then click **Send test email**.
5. Open **Shortsmith > Videos**, click **Dry-run now**, and review the output on 5-10 Shorts before enabling auto-publish (or set the publish mode to "draft" first).
6. To process today without waiting for the weekly schedule, click **Process now** on the Job card (progress and logs show live). **Fetch YouTube data** only refreshes the video list from every channel, directly and without cron, Supadata credits, or AI tokens. If WP-Cron does not pick up the job, use **Run directly on this page**.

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

- Fill in the **Supadata API key** in the Transcript tab. Transcripts are fetched via `GET /v1/transcript`, **stored in the database** once per video, then used by the AI or published directly.
- `auto` mode uses YouTube captions and falls back to Supadata AI transcription when none exist; `native` uses captions only (1 credit); `generate` always uses AI (2 credits per minute).
- **Enable AI** (AI tab): when disabled, the transcript becomes a single article in the video's language, with no FAQ and no translation.
- On the **Videos** page, each video can be processed directly: "Create article (AI)", "Create article without AI", or "Dry-run". After a dry-run, "Create article from this result" publishes that text without using the AI again. A video marked as a duplicate has "Create anyway".
- **Minimum length standard** (default 600 words, never below 300 for SEO): the AI is asked to reach it, with one automatic rewrite if it falls short. Output that is still too short is saved as a draft.

## Multiple languages and filling in missing ones

- **Settings > Schedule and publishing > Article languages**: comma-separated ISO codes (default `id,en`, max 6). A normal run creates all target languages.
- Videos that have only some languages (e.g. Indonesian only) get a dashed badge in the Articles column. Click **Create missing languages (EN)** on the video row, or **Complete missing languages** on the Job card for all videos.
- Extra languages are created from the already published article (adaptation, not word-for-word translation), follow the source article's status, and are linked as Polylang translations. If they fail the quality gate, they are saved as drafts. The status of already published videos does not change.
- Every language in use must exist in Polylang. A language that cannot be found stops processing before any post is created.

## Featured images

- Every article gets a 1200x630 WebP title card: its title, the site domain, and its focus keyword in very large type. All languages of one video share one color. Cards are drawn by PHP on your server, without AI or outside services.
- The YouTube thumbnail is used instead when PHP cannot create the card, or when the title or keyword uses characters the font does not have (Arabic, Chinese, Japanese, Korean, Russian, Hindi, Thai). The reason is in the Log.
- Updating an old article also redraws its card or replaces its YouTube thumbnail. If that fails, the current image stays.
- **Settings > Schedule and publishing > Replace old thumbnails** gives existing articles a card. Images you chose yourself are never changed, and the old files stay in the media library.
- With title cards on, Polylang does not synchronize the featured image between translations of these articles. Set your own image on each language separately.

## IndexNow

New and updated articles are sent to [IndexNow](https://www.indexnow.org/) (Bing, Yandex, and others, not Google) about a minute after publishing. The plugin answers the key file URL itself, so no file is written to the site root. It needs permalinks other than Plain. Turn it off under **Settings > Schedule and publishing** when another plugin already does this; Rank Math and Yoast Premium are detected automatically.

## Search Console (optional)

Shows Google clicks, impressions, and average position of the last 28 days per article, and lists the articles at position 8 to 20, where an improvement helps the most.

1. In Google Cloud, enable the **Google Search Console API**, create a service account, and create a JSON key for it.
2. In Search Console, open **Settings > Users and permissions** and add the email address of the service account. **Restricted** is enough.
3. In **Settings > Search Console**, paste the whole JSON file, enter the property if it is not the address of this site (`sc-domain:example.com` for a domain property), click **Test Search Console**, and save.

The numbers are updated once a day and are about 3 days behind, like in Search Console itself. The key can only read, and it is stored encrypted.

## Polylang

- Language codes in the settings (default `id` and `en`) are matched to Polylang languages by slug or locale. If the language does not exist in Polylang yet, the video is marked `failed` and an email is sent **before** any post is created.
- Each post's language is verified after being set, then categories, tags, and the featured image are set per language, and the articles are linked as translations. The other languages use the translations of the first article's categories. A missing translation is created and linked.
- **Settings > Schedule and publishing > Test Polylang**: "Check Polylang" shows detected languages and the state of the latest articles. "Fix language of existing articles" resets the language and translation links of older articles. Per-video buttons are in the video list.
- No-AI mode produces only one article (the transcript's language), so there are no other language versions.

## Article structure

AI mode (prompt 3.1) produces, per language:

- **SEO fields:** a focus keyword (2-4 words), a 50-65 character title with the keyword that is not a copy of the video title, a 3-6 word slug, a 120-155 character meta description, a 2-3 sentence summary, 1-3 categories, and 3-5 tags. The meta description and focus keyword are also written to Yoast (`_yoast_wpseo_metadesc`, `_yoast_wpseo_focuskw`) and Rank Math (`rank_math_description`, `rank_math_focus_keyword`).
- **Hierarchy:** an opening paragraph without a heading (keyword in the first sentence), 4-6 descriptive `<h2>` sections of 120-250 words, `<h3>` only inside an `<h2>` section, no `<h1>` or `<h4>`-`<h6>`, and a closing `<h2>` with next steps. Then the FAQ (`<h2>` + one `<h3>` per question), related articles, and the AI note.
- **Length:** at least the minimum from the settings (default 600 words, never below 300). Shorts transcripts are short, so the AI may **expand the topic** with accurate general knowledge (definitions, background, steps, pitfalls, examples) that stays on the video's topic. Inventing specific numbers, prices, versions, quotes, or claims about what the video said is forbidden. The video description and tags (YouTube Data API) are sent as extra context.
- **Categories and tags:** the AI gets the names already on the site (the 100 most used categories and 200 most used tags) and picks from them. The plugin then compares its answer with every term, ignoring case, accents, punctuation, and word order. An article gets at most 3 categories and 5 tags (default tags included), of which at most 1 category and 2 tags are new. Versions stay in tags but not in categories: "PHP 7" and "PHP 8" are two tags in the category "PHP". When no category fits, and in no-AI mode, the default category from the settings is used. The video list shows both per article.
- **Internal links:** up to 3 published Shortsmith articles in the same language, preferring shared tags.
- **Links inside the text (optional, off by default):** where an article contains the focus keyword of another published article in the same language, it links there, up to 3 times. Headings, code, and the FAQ are skipped. The links are added when the page is shown and are not stored.
- **Schema:** FAQPage and VideoObject (upload date and duration from the video), injected into Yoast / Rank Math when active, and `hreflang` with `x-default` when Polylang is not used.

Emoji and hashtags are removed from every article title, in AI and no-AI mode.

The quality gate checks length (languages without spaces such as zh, ja, th are converted to words), the heading hierarchy, focus keyword placement in the title and opening, that no other article in the same language uses that keyword, that the title is not a near copy of the video title, FAQ count, meta description, and the article language (stopwords for id/en, script for ar/zh/ja/ko/th/ru/hi, an English check for other Latin-script languages). If anything fails, the AI revises its own draft once before the article is either published or saved as a draft. When the gate is wrong, **Publish now** or **Schedule** (next free slot) in the video list releases the draft.

Each language is a separate AI call: the first language (the transcript's language, if it is a target) is written from the transcript, the others are adaptations of it. A long article in many languages can no longer be cut off, and a failed extra language does not stop the video: it is published with the languages that succeeded, and the rest can be completed with **Create missing languages**.

**Update old articles to prompt 3.1** (Job card) and **Update to prompt 3.1** (per video) rewrite the title, content, excerpt, FAQ, and SEO meta of existing AI articles in place. Slug, status, date, category, tags, and translation links stay unchanged, and a language is only replaced when its new version passes the quality gate.

## Flow

```mermaid
flowchart TD
    A["Weekly scheduler (site timezone)<br/>or Process now / WP-CLI"] --> B["Fetch the latest uploads per channel (50 by default)<br/>(YouTube Data API, RSS fallback)"]
    B --> C{"New video?"}
    C -- Yes --> D{"Short? (checked via<br/>youtube.com/shorts/ID)"}
    D -- No --> SK["Status: skipped"]
    D -- Yes --> PEN["Status: pending"]
    C -- No --> QU
    PEN --> QU["Queue: pending + failed with < 3 attempts<br/>(max videos per run)"]

    QU --> T["1. Fetch transcript via Supadata<br/>(stored in DB once per video)"]
    T --> TC{"Transcript needed<br/>but missing?"}
    TC -- Yes --> NT["Status: needs_transcript"]
    TC -- No --> RE{"Same transcript as a<br/>video with an article?"}
    RE -- Yes --> DU
    RE -- No --> G{"AI enabled?"}

    G -- Yes --> AI["2. AI writes the first language from the transcript,<br/>then one call per other language"]
    AI --> QA{"Quality gate"}
    QA -- Fail --> RW["AI rewrites once"]
    RW --> QG
    QA -- Pass --> QG
    G -- No --> PL["2. Transcript becomes one article<br/>(video language, no FAQ)"]
    PL --> QG

    QG{"3. Quality gate<br/>length, hierarchy, keyword, FAQ, language"} --> DUP{"Similar to an<br/>existing post?"}
    DUP -- Yes --> DU["Status: duplicate"]
    DUP -- No --> DRY{"Dry-run?"}
    DRY -- Yes --> DR["Status: dryrun (nothing published)"]
    DRY -- No --> LANG{"All languages exist<br/>in Polylang?"}
    LANG -- No --> FL["Status: failed + email<br/>(no post created)"]
    LANG -- Yes --> GATE{"Passed quality gate?"}
    GATE -- No --> DRF["Save as draft"]
    GATE -- Yes --> PUB["Publish or schedule<br/>(publish mode, daily limit, publish delay)"]
    PUB --> LNK["Set language, categories, tags, title card<br/>link Polylang translations"]
    DRF --> LNK

    LNK --> W["After the queue: check published videos"]
    W --> WC{"Deleted, private,<br/>or title changed?"}
    WC -- Yes --> WE["Flag in log"]
    WC -- No --> END["Summary + heartbeat ping"]
    WE --> END
```

Any unexpected error marks the video `failed`; it is retried on the next run (up to 3 attempts; rate limits, timeouts, and server errors are tried again after about 6 hours, up to 4 times, and HTTP 429 does not use up an attempt). An email is sent when no retry is left. A separate cleanup cron runs daily.

**Job queue.** Heavy work (creating, completing, and refreshing articles, dry-runs, the weekly run) waits in the `shortsmith_jobs` table and runs one job at a time; the Job card lists waiting jobs and can cancel them. **Fetch YouTube data** runs directly, or waits when a job is running. Quick actions (marking Shorts, pulling to draft, transcripts, Polylang repair) always run immediately. A job stays in the table until it is finished. When its PHP process dies, it continues automatically after about 10 minutes and keeps the languages that were already written; after 4 deaths at the same point it is removed and reported in the Log.

**Video status follows the posts.** When an article is published, scheduled, set to draft, or trashed in WordPress (or goes live at its scheduled time), the video moves to the matching tab. One published language is enough for **Published**.

Long jobs are split: after 60 seconds of work in one web request, the rest continues in a new background request, also between two AI steps of one video (WP-CLI processes everything at once). An optional **monthly AI token budget** (AI tab) stops AI processing for the rest of the month; the Job card shows this month's token usage.

1. The scheduler (weekly, site timezone) fetches the latest uploads, 50 per channel by default (RSS, limited to 15, is the fallback).
2. New videos are checked for duration; only Shorts (≤ 180 seconds) continue.
3. The transcript is fetched via Supadata and stored (required before the next step).
4. The AI writes one article JSON per target language (or, when AI is disabled, the transcript becomes the article directly).
5. Quality gate. Pass: published (or scheduled per the daily limit). Fail: draft.
6. Already published videos are checked: deleted/private/title changes are flagged in the log.
7. Everything is logged; only problems you have to act on are emailed (see below). A cleanup cron runs daily.

## Emails and error tracking

**Email** is sent only when you have to act, at most once per 24 hours for the same problem:

- a channel or API key is missing or rejected, or its quota or credit is used up
- a run crashed, or a job was removed because PHP died repeatedly
- a video failed and no retry is left
- the monthly AI token budget is reached
- articles were created but the Polylang integration has problems

Drafts, similar articles, missing transcripts, failed languages, and changed videos are only in the Log and on the Videos page.

**Sentry (optional).** Turn on **Send plugin errors to Sentry** in Settings > Notifications and enter the DSN of a Sentry project or a compatible service. It receives crashes, PHP fatal errors of this plugin, unexpected failures, and invalid AI output. Rate limits, network errors, and rejected keys are not sent. An event holds the error message, code location, stack trace without arguments, video ID, site domain, and versions. API keys are masked. Transcripts and AI output are not attached, but an error message can quote a short part of a response. A process killed by the server itself cannot be reported.

## AI providers

All providers use the OpenAI-compatible `/chat/completions` API with `response_format: json_schema` (strict), falling back to `json_object` and then plain JSON for servers that do not support it. The AI turns the Supadata transcript into a human-sounding article (humanizer rules based on [blader/humanizer](https://github.com/blader/humanizer), voice rules based on [article-writing-skills](https://github.com/IrtezaAsadRizvi/article-writing-skills)). It never reads the video itself.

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
assets/fonts/             Barlow Condensed for the title cards (SIL Open Font License, see OFL.txt)
tests/run.php             pure logic tests (php tests/run.php)
tests/wordpress.sh        tests in a real WordPress (needs Docker)
uninstall.php             optional cleanup
CHANGELOG.md
```

## Release

1. Set the new version in `shortsmith.php` (twice), describe it in `CHANGELOG.md`, and commit to `main`.
2. Run `bash release.sh`. It needs the [GitHub CLI](https://cli.github.com/), signed in.

The script pushes `main`, waits for the tests on GitHub, publishes the release with the notes from the changelog, and waits until `shortsmith.zip` is attached. It stops before the release when something is wrong.

## Security

- API keys and the SMTP password are stored encrypted with a random key that the plugin keeps in the database, so changing the WordPress salts does not affect them. Someone with the whole database or a backup of it can decrypt them, so keep backups private.
- All admin actions use nonces and the `manage_options` capability.
- AI output is sanitized (`wp_kses_post`), JSON-LD is escaped, and video content is treated as data in the prompt.

## Important notes

- This plugin has not been tested on a real WordPress install yet. See "Known limitations" in `CHANGELOG.md`.
- Auto-publish means AI mistakes get indexed right away. Consider a 24-hour **publish delay** and a daily limit.

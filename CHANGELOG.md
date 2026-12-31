# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

## [0.25.0] - 2026-12-31

### Added
- **"Create article from this result"** on a video with a dry-run result publishes that text without using AI tokens again.
- **"Create anyway"** on a video marked as a duplicate creates its article. It uses the text that is already written, if there is any.
- **Search Console** (Settings > Search Console), off until you add a service account key. Each article shows its Google clicks, impressions, and position of the last 28 days, and a list on the Videos page shows the articles at position 8 to 20. Updated once a day.
- "Dismiss title change" removes the "Video changed" badge, which used to stay forever.

### Changed
- **A Short that was uploaded again is recognized before the AI writes**, by comparing its transcript with those of the last 200 videos with an article. Transcripts with different numbers never count as the same.

### Fixed
- The heartbeat reported a successful run when the YouTube list could not be read and the run continued in a new request.
- Two requests right after an update could run the database migrations at the same time.

## [0.24.1] - 2026-12-31

### Changed
- "Refetch transcript" asks first when it would replace a transcript you saved by hand.

### Fixed
- **A failed dry-run put the video in the queue** when it was skipped, a duplicate, an earlier dry-run, or waiting for a transcript. The next weekly run then published it.
- **AI models that only accept their default temperature** (such as OpenAI reasoning models) rejected every request.
- **Changes made by hand to the FAQ of an article were ignored** by the FAQ schema and by new translations. Both now use the FAQ in the article, and removing it also removes the schema.
- An empty Polylang slug in the settings left articles without a language code. It now falls back to `id` or `en`.
- The Log page could show an empty page number after the cleanup.
- Saving a transcript reported success even when it was not saved.

## [0.24.0] - 2026-12-31

### Changed
- **Updating old articles in bulk skips the ones you edited by hand.** To update such an article anyway, use the button of that video, which asks first. Edits made before this version were not recorded, so every article that was opened in the editor counts as edited.
- **Timeouts and server errors are tried again after about 6 hours**, like rate limits, instead of waiting for the next weekly run. This also applies when the AI could not finish the revision of a draft.

### Fixed
- **A network timeout while fetching the transcript left the video on "needs transcript"**, and it was never tried again.
- **New translations used the text the AI wrote first**, without the changes you made to the article since then.
- Articles in the trash were translated and updated by the bulk buttons, which used AI tokens.
- The daily cleanup never removed AI output and transcripts that were stored again after an earlier cleanup. Videos changed in the last 7 days now keep this data.
- IndexNow got a key file on the wrong domain when Polylang uses one domain per language.
- An article saved as a draft because every publish slot in the next 60 days is taken now says so in the video list and the Log.
- A run that lost its lock no longer removes the lock of the run that took over.

## [0.23.0] - 2026-12-30

### Added
- **Links inside the text** (Settings > Schedule and publishing), off by default. Where an article contains the focus keyword of another published article in the same language, it links there, up to 3 times. The links are added when the page is shown: old articles also link to new ones, and the stored articles do not change.
- **IndexNow**, on by default. The URL of a new or updated article is sent to Bing, Yandex, and other search engines (not Google) about a minute later. Skipped when Rank Math or Yoast Premium already does this, when the site is hidden from search engines, or when permalinks are set to Plain.

### Changed
- **Two articles no longer target the same focus keyword.** The AI gets the keywords that other articles in the same language use. When it still picks one of them, it revises the article once, and a conflict that stays makes the article a draft.

## [0.22.0] - 2026-12-30

### Added
- **Error tracking with Sentry** or a compatible service (Settings > Notifications), off by default. Bugs in the plugin are sent with their code location and stack trace. A button sends a test event.
- PHP fatal errors in the plugin, or during one of its jobs, are now in the Log with their cause.

### Changed
- **Emails are sent only when you have to act**: a missing or rejected key, used-up credit, a crash, a video with no retry left, the AI token budget, or Polylang problems. Run summaries, drafts, similar articles, missing transcripts, changed videos, and failures that are retried are only in the Log.
- The same problem is emailed at most once per 24 hours instead of once per hour, and a rejected key gives one email per service.

### Security
- Stack traces in the Log and in emails no longer contain call arguments, which could hold part of an API key.

## [0.21.0] - 2026-12-29

### Added
- **Warning for missing keys** on every admin page when a key that your settings need is empty or cannot be read.
- **Uploads to check per channel** (Settings > YouTube), 50 by default and up to 1000, to import older Shorts. Older videos are processed first and use Supadata credits and AI tokens.
- The tests now also run in a real WordPress (`tests/wordpress.sh`).

### Changed
- **A video that hits a rate limit (HTTP 429) is tried again after about 6 hours**, up to 4 times, instead of waiting for the next weekly run. This also applies to translations of an article that is already published.
- Retries wait as long as the service asks, up to 60 seconds (10 seconds for buttons in the admin). When it asks for more, the request stops right away.
- Checking which uploads are new takes 2 database queries instead of one per new video.

### Fixed
- Without Polylang, an article with only one published language no longer gets an `x-default` hreflang tag.
- **API keys and the SMTP password became empty when the WordPress salts changed**, for example through a security plugin that rotates them. They are now encrypted with the plugin's own key, stored in the database. Existing values are converted automatically during the update. Values that were already unreadable must be entered once more.
- Saving the settings no longer erases a stored key that cannot be read, and the settings page now says "saved but unreadable" instead of "empty".

### Security
- The encryption key is stored in the same database as the encrypted values, so anyone who can read the whole database (or a backup of it) can also read the API keys.

## [0.20.0] - 2026-12-25

### Added
- **Automatic categories.** The AI picks up to 3 categories per article from the ones on your site, and adds at most 1 new one when nothing fits. "PHP 8" is filed under "PHP". With Polylang, the other languages get the linked translations. The default category is used when no category fits and in no-AI mode.
- The video list shows the categories and tags of every article, and the dry-run result shows the suggested categories.

### Changed
- **Tags reuse the ones on your site**, also when the spelling differs ("Node.js" and "NodeJS"). An article gets at most 5 tags including your default tags, and at most 2 of them are new. Existing articles keep their categories and tags.

### Fixed
- With Polylang, a tag you made yourself (`laravel`) was not found, and a second one (`laravel-id`) was created.
- **Fix language (Polylang)** replaced the categories of an article with the default category.
- With Polylang, related articles were never chosen by shared tags, only by date.

## [0.19.0] - 2026-12-25

### Added
- **Publish now** and **Schedule** buttons for videos with draft articles, for example when the quality gate was wrong. Schedule uses the next free slot from your schedule settings, and tomorrow at the earliest when there is no publish delay.

### Changed
- The author link now goes to [ravidwiputra.com](https://ravidwiputra.com).

## [0.18.0] - 2026-12-25

### Added
- **Title cards as featured images.** Every article gets its own 1200x630 WebP image with its title and focus keyword, in the article's language, made on your server without AI or outside services. Refreshing an article redraws its card when the title or keyword changed, or when it still has the YouTube thumbnail. If that fails, the current image stays.
- **Replace old thumbnails** (Settings > Schedule and publishing) gives existing articles a title card. Images you chose yourself are not changed, and the old files stay in the media library.

### Changed
- Each language now has its own featured image. Before, all languages of a video could share one thumbnail. Polylang's featured image synchronization is therefore skipped for these articles while title cards are on, also for images you choose yourself.
- The YouTube thumbnail is only used when a card cannot be created: PHP has no GD, FreeType, or WebP support, or the title or keyword uses characters the font does not have (for example Arabic, Chinese, Japanese, Korean, Russian, Hindi, or Thai). The reason is in the Log.

## [0.17.0] - 2026-12-23

### Added
- **A job whose PHP process died continues automatically**, about 10 minutes later. Languages that were already written are kept, so only the unfinished AI call is repeated. A job that dies 4 times at the same point is removed from the queue and reported in the Log.

### Changed
- After 60 seconds of work, a job continues in a new request, also in the middle of a video (between two AI steps). Before, one video with several languages always ran in a single long request, which some hosts kill. This now also applies to completing languages and updating old articles.
- **Run directly on this page** repeats by itself until the queue is empty.

## [0.16.0] - 2026-12-22

### Changed
- **The plugin is now in English**: plugin description, admin pages, notices, log messages, emails, WP-CLI output, and this changelog. Articles are still written in the languages chosen in the settings. Messages saved before this version stay in Indonesian.

## [0.15.1] - 2026-12-22

### Fixed
- The "Languages that could not be created" message on a dry-run result pointed to a button that does not exist there. It now points to **Dry-run** or **Create article (AI)**.

### Added
- AI answers that cannot be read are now stored in full on the Log page (event `output_invalid`), together with the reason the JSON is broken.

## [0.15.0] - 2026-12-22

### Added
- Every GitHub release automatically gets a `shortsmith.zip` that is ready to install.

### Fixed
- **Installing a new version now replaces the old one**, whatever the folder inside the zip is called (including the "Source code" zip from GitHub). Before, it was installed as a second plugin.
- When several copies of Shortsmith are active, only the newest one stays active. Before, the oldest one was running.
- Deleting an old copy can no longer delete the settings and video list that are still in use.

## [0.14.5] - 2026-12-22

### Changed
- Dry-run results start closed, including the panel of each language, to keep the video list short.

## [0.14.4] - 2026-12-22

### Changed
- **Dry-run results per language** show as separate collapsible panels: word count, quality gate result, SEO data, article content, and FAQ.

## [0.14.3] - 2026-12-22

### Fixed
- The video list was not refreshed during a job when the WordPress page took more than 3 seconds to load. The list is now also always refreshed when a job finishes.
- The job summary separates fully updated articles (`refreshed`) from partly updated ones (`refreshed_partly`, some languages failed).

## [0.14.2] - 2026-12-22

### Fixed
- Duplicate articles when the process died right after creating an article. The existing article is now used instead of being written again.
- A video could not get a new article after its article was permanently deleted in WordPress.
- **Update old articles** and **Complete languages** got stuck on the same video when that video always failed. The last one tried now moves to the back.
- Cancelling a queued job set the video to Waiting, and the next run then published it.
- An AI answer with broken JSON counted as a failure right away. It is now requested once more.
- A temporary Supadata problem (429 or 5xx) left the video waiting for manual action. It is now retried automatically.
- Articles created by cron had no author. They now use the first administrator.
- A daily publish limit above 5 scheduled some articles past midnight.
- The job status kept showing the last step after its process died.
- An SMTP server that did not respond held up the job for up to 5 minutes per email (now 20 seconds).
- A scheduled date changed in WordPress was not updated in the video list.

## [0.14.1] - 2026-12-22

### Fixed
- **The video status follows its articles in WordPress.** Publishing, scheduling, drafting, or trashing an article in WordPress now moves the video to the right tab immediately. Scheduled articles also move to **Published** when they go live. Older videos with a wrong status are corrected once during the update.

## [0.14.0] - 2026-12-22

### Added
- **Job queue.** Clicking while another job is running is no longer refused: the job joins the queue and jobs run automatically one by one. The list shows on the Job card with a **Cancel** button. The same job is never queued twice.
- A log entry whenever a language is finished, and a status while the AI revises a draft.

### Changed
- Queued: Process now, Dry-run, Create article, Complete languages, Update articles, and the weekly schedule. **Fetch YouTube data** runs directly, or waits when another job is running.
- Immediate, without the queue: marking a video as a Short or not, Move to draft, saving and fetching transcripts, Fix language. Only a video whose article is being written cannot be marked yet.
- Marking a video as not a Short also cancels its job in the queue.
- A job that died halfway blocks other jobs for at most 10 minutes (was 40 minutes), then the queue continues by itself.

### Fixed
- The weekly schedule skipped a week when another job was running at that moment.
- The reason for a refused request was not visible because the job status replaced it immediately.

## [0.13.0] - 2026-12-22

### Added
- The Articles column has **Edit** and **View** links per language. Draft and scheduled articles use **Preview**. All of them open in a new tab.

### Changed
- **Mark as not a Short** is now available for every video, including videos that already have articles. After confirmation, the articles are moved to draft (not deleted) and the video moves to the **Skipped** tab. **Mark as a Short** returns the video to the Draft tab without creating duplicate articles.

## [0.12.0] - 2026-12-22

### Changed
- **Article titles no longer copy the video title (prompt 3.1).** The AI writes a new title from the article content and focus keyword. The quality gate compares it with the video title (ignoring case, punctuation, emoji, and hashtags). If they are too similar, the AI revises once; if they are still similar, the article is saved as a draft.
- Old AI articles can get a new title through **Update old articles**. Slug and URL stay the same. No-AI mode still uses the video title.
- **Article titles have no hashtags or emoji**, with or without AI. Hashtags at the end of the title are removed; in the middle of a sentence only the # sign is removed. `C#` and series numbers such as `#3` stay.

## [0.11.0] - 2026-12-22

### Changed
- **The Videos page is live, without reloading.** The list, tab counts, and token usage refresh by themselves: every 3 seconds during a job and every 15 seconds while idle (including runs started by cron). Only changed rows are replaced, so a transcript you are typing is not lost.
- Filters, page numbers, and row actions (move to draft, mark Shorts, save and fetch transcripts) work without reloading the page.

## [0.10.0] - 2026-12-22

### Added
- **Mark as not a Short** button in the video list: moves the video to the **Skipped** tab. That tab has **Mark as a Short** to return it to the queue. The automatic check does not override a manual choice.

### Changed
- After an action in the video list, the page returns to the same tab and page number.

## [0.9.0] - 2026-12-22

### Added
- **Fetch YouTube data** button on the Job card: refreshes the video list from every channel and rechecks which videos are Shorts, directly and without waiting for cron. It creates no articles and uses no Supadata credits or AI tokens.
- An explanation of each main button on the Job card.

### Fixed
- The hover color of the yellow buttons (Process now, Save settings) disappeared because its color token pointed to itself. Hover on other buttons on dark surfaces is also clearer.

## [0.8.1] - 2026-12-22

### Fixed
- **Shorts detection uses the answer from YouTube instead of duration only.** The plugin checks `youtube.com/shorts/ID`: a Short opens directly, a regular video redirects to `/watch`. Landscape videos under 3 minutes no longer count as Shorts. No extra API quota. If YouTube gives no clear answer, the plugin uses the duration and orientation of the video, then checks again in the next run.
- Older videos without an article are rechecked (up to 50 per run) and moved to the right status (migration `2026_12_22_000008_add_is_short`).

## [0.8.0] - 2026-12-22

### Added
- **Multiple channels.** The YouTube channels field accepts one channel per line: an ID starting with UC, an @handle, or a channel URL. An existing channel ID keeps working. A channel that fails is reported through the log and email without stopping the others.
- **Test YouTube** shows the result per channel.

### Changed
- Skipped videos (not Shorts) no longer show in the **All** tab, only in the **Skipped** tab.

## [0.7.0] - 2026-12-21

### Added
- **Prompt 3.0 (SEO).** Every article has a focus keyword (in the title, first sentence, at least one `<h2>`, meta description, and closing), a 50-65 character title, a 3-6 word slug, and a 120-155 character meta description. Required hierarchy: an opening paragraph without a heading, 4-6 `<h2>` sections (120-250 words), `<h3>` only inside an `<h2>` section, and a closing `<h2>` with next steps.
- **Content expansion.** Short Shorts transcripts may be expanded with accurate general knowledge on the same topic (definitions, background, detailed steps, common mistakes, examples), so the minimum length is reached without filler. Inventing numbers, prices, versions, quotes, or claims about the video is still forbidden.
- The video description and tags from the YouTube Data API are stored (migration `2026_12_21_000007_add_video_description_and_tags`) and sent to the AI as context. Older videos fetch them once when they are processed.
- **SEO meta** is written to Yoast (`_yoast_wpseo_metadesc`, `_yoast_wpseo_focuskw`) and Rank Math (`rank_math_description`, `rank_math_focus_keyword`).
- **VideoObject schema** (upload date, duration, thumbnail, embed) next to FAQPage, also through Yoast and Rank Math. `hreflang="x-default"` when Polylang is not used.
- **"Read also" internal links**: up to 3 published Shortsmith articles in the same language, preferring shared tags.
- **Update old articles to the latest prompt** (Job card and per video): rewrites the title, content, summary, FAQ, and SEO meta in place. Slug, status, date, categories, tags, and translation links stay the same. A new version is only used when it passes the quality gate.
- **Monthly AI token limit** (AI tab, 0 = no limit). The Job card shows the token usage of this month.
- Glossary per language: lines starting with `[en]`, `[id]`, and so on apply to that language only.
- Fixed text inside articles (FAQ heading, "Read also", AI note, play button label) for 18 languages.

### Changed
- **One AI call per language.** The first language (the transcript language if it is a target) is written from the transcript, the others are adapted from it. Output with many languages is no longer cut off, and fixing one language does not rewrite all of them. An additional language that fails does not fail the video: it is published with the languages that succeeded, and the rest can be completed later.
- The automatic rewrite now improves the previous draft (sent to the AI) instead of starting from zero.
- **Quality gate**: checks the focus keyword in the title and opening, content must start with a paragraph, and `<h4>`-`<h6>` are rejected. Word counts for languages without spaces (zh, ja, th) are based on characters. The content language is checked by script for ar, zh, ja, ko, th, ru, and hi, and other Latin-script languages are checked for not being English.
- New videos are found through the uploads playlist (latest 50, YouTube Data API). RSS (up to 15) is only a fallback. The **Test YouTube** button also uses the uploads playlist.
- AI responses use `response_format: json_schema` (strict), falling back to `json_object` and then plain text when the server does not support it.
- Long queues are split: after 120 seconds in one request, the remaining videos continue in the next background request (WP-CLI still runs in one go).
- Similar title detection ignores series: titles with different numbers ("part 3" and "part 4") are not duplicates.
- Meta descriptions are cut at a word boundary, not in the middle of a word.
- `Faq_Schema` became `Schema` (FAQPage and VideoObject).

### Fixed
- AI output cut off by the token limit of the model is now reported clearly (before: "not valid JSON").
- HTTP 429 errors (rate limit or quota) no longer use up the 3 attempts of a video.
- Articles in languages other than ID/EN no longer use English text for the FAQ heading and AI note, and the play button label is no longer always Indonesian.

## [0.6.1] - 2026-12-21

### Fixed
- **Videos stuck in the `processing` status.** If PHP dies halfway (timeout, fatal error), the video is now set to `failed` in the next run and retried. This is logged and emailed (`stuck_recovered`). The reprocess button on the Videos page also accepts this status.
- **Atomic run lock.** The lock uses `INSERT IGNORE` in the options table (before: a transient that could be taken twice and expired after 30 minutes in the middle of a long run). The lock is refreshed for each video and counts as stale after 40 minutes without a heartbeat. The "running" status in the admin reads the same lock.
- Failed database writes (updating a video status, inserting a new video, writing a log) are no longer silent: they are thrown as errors or logged with the MySQL message. Log entries that cannot be written to the table go to the PHP `error_log`.

### Changed
- **More detailed log.** Errors record the step that failed (`transcript`, `generate_ai`, `quality_gate`, `publish`, and so on), the exception class, HTTP code, file:line location, and part of the stack trace. HTTP errors name the service host (e.g. `HTTP 429 from api.openai.com`), and every HTTP retry is logged (`http_retry`).
- Fewer queries: checking for new videos in the feed uses one `IN (...)` query, the publish schedule uses one `GROUP BY` query (was up to 60 queries), similar title detection has no N+1, completing languages no longer loads the transcripts and payloads of 300 videos at once, the settings schema is cached per request, and the migrator does not scan the `migrations/` folder on every request.
- Migration `2026_12_21_000006_add_publish_at_and_log_date_indexes`: indexes on `publish_at` (videos) and `created_at` (logs).

## [0.6.0] - 2026-12-04

### Added
- **Fetch model list** next to the model field: loads model IDs from `GET {base}/models` of the provider (uses the form values, without saving). A model name can still be typed manually.
- **Prompt 2.0 (humanizer).** The AI only turns the transcript into an article that sounds written by a human: first person, active sentences, specific details from the transcript, and a ban on AI writing patterns (the "not X, but Y" formula, dramatic closings, overused AI words, promotional language, em dashes, chatbot leftovers). The rules are adapted from [blader/humanizer](https://github.com/blader/humanizer) and [article-writing-skills](https://github.com/IrtezaAsadRizvi/article-writing-skills) (both MIT).
- **SEO minimum length**: the length standard is never below 300 words (default 600), including older stored values. The prompt asks for the main keyword in the title, meta description, opening, and headings.

### Changed
- **OpenAI-compatible AI providers only.** The "Gemini" option now uses the OpenAI-compatible endpoint of Gemini (`https://generativelanguage.googleapis.com/v1beta/openai`) with the saved Gemini API key and model. The other option uses your own base URL.
- **The Supadata transcript is always required.** The AI never reads the video. Without a transcript, the video gets the `needs_transcript` status. **Test with a video** now fetches the Supadata transcript first and is available for every provider.
- The admin pages use the full screen width.
- The "AI and cost" column in the video list became "AI and tokens".
- Plugin version 0.5.0 to 0.6.0, prompt version 1.3 to 2.0.

### Removed
- The **Attach video to Gemini**, **Input price**, and **Output price** settings (and the cost estimate in the log).
- The native Gemini provider (`Provider_Gemini`).

## [0.5.0] - 2026-12-02

### Added
- **Complete missing languages.** Videos that only have an Indonesian article (or another language) can now be completed: a **Create missing languages (EN, ...)** button on each video row, and **Complete missing languages** on the Job card for all videos at once (limited by "max videos per run"). The published article is the source (a natural adaptation, not a word-for-word translation) with the transcript as a reference, so the facts, heading structure, and FAQ stay the same.
- Additional language articles follow the status of the source article (published, scheduled at the same time, or draft). If they fail the quality gate, they are created as drafts. They are linked as Polylang translations and included in hreflang. The status of the video and its existing articles does not change, and failures are only logged and emailed.
- **Multiple languages.** New **Article languages** setting (comma-separated ISO codes, up to 6, default `id,en`). A normal run creates every target language. Prompt 1.3 builds the output schema from the language list.
- **Uniform badges in every list**: video status labels with consistent colors (Published, Scheduled, Draft, Failed, and so on), an AI mode badge, a transcript badge, log level badges (Info, Warning, Error), and a **language badge per article** (green published, blue scheduled, yellow draft, dashed not created yet) that can be clicked to edit.
- Migration `2026_12_02_000005_add_posts_json`: the `posts_json` column (language => post ID), filled from existing data. The `post_id_id` and `post_id_en` columns stay in sync.
- Automated tests for the language list, the multi-language parser, and the dynamic prompt (97 assertions in total).

### Changed
- Plugin version 0.4.0 to 0.5.0, prompt version 1.2 to 1.3.
- The Articles column in the video list shows every target language, including missing ones. "Move to draft" and "Fix language (Polylang)" apply to every language of the video. Check Polylang checks every target language.
- Manual hreflang uses the `_shortsmith_alts` meta (supports more than two languages). Older data can still be read.
- The "Indonesian/English article language code" settings were renamed to "Polylang slug for ..." and only need to be changed when the slug in Polylang differs; if it does not match, the language is matched by locale automatically.
- The quality gate does not check the content language for languages other than Indonesian and English (there is no common word list for other languages yet).

## [0.4.0] - 2026-12-02

### Added
- **Transcript first.** The pipeline now runs in three explicit steps, with progress on the Job card: `[1/3]` fetch the transcript (Supadata) and store it, `[2/3]` the AI writes the article from the transcript (or the article comes straight from the transcript without AI), `[3/3]` quality gate and publishing. When Supadata is configured, the transcript **must** exist before the AI runs. If it cannot be fetched, the video gets the `needs_transcript` status and an email is sent; the AI does not run without a transcript.
- **Heading structure and article length.** Prompt 1.2 requires an opening paragraph without a heading, 3-5 descriptive `<h2>` sections (no duplicates, up to 70 characters), `<h3>` only inside a section, a conclusion at the end, and the minimum length spread evenly over the sections. The transcript is the main source.
- **Structure quality gate** (AI mode): no `<h1>`, at least 3 `<h2>` (2 when the minimum length is below 200 words), no `<h3>` before an `<h2>`, and headings that are unique, not empty, and at most 100 characters.
- **The automatic rewrite now covers every gate problem** (length, headings, FAQ, language), with the list of problems as notes for the AI.
- **Attach video to Gemini** option (in addition to the transcript). Turn it off to save tokens.
- **Stronger Polylang integration**: the language codes in the settings are matched with the languages that really exist in Polylang (by slug or locale, e.g. `en` matches `en_US`), checked before a post is created, and the language of each post is verified after it is set. Categories, tags, and thumbnails are created per language. Any problem is emailed.
- **Check Polylang** and **Fix language of existing articles** buttons (all videos, or per video from the list) to fix articles that were already created.
- Automated tests for the heading structure and Polylang language matching (75 assertions in total).

### Changed
- Plugin version 0.3.0 to 0.4.0. No new database migrations.
- **Redesigned Videos and Log tables**: fixed column widths, sticky headers, thumbnails, status and notes in one cell, tidy actions, and a detail row for the transcript and dry-run result.
- Video filters now run on the server (links, 20 videos per page) with a pager. The log has a level filter with counts, search (message, event, video ID), 50 rows per page, and context details that can be opened.

### Fixed
- **English articles did not show in Polylang.** When the English language code in the settings differed from the language slug in Polylang, the post was created without a language and did not show on the site. The code is now matched automatically, checked before the post is created, and verified afterwards. Categories and tags are also no longer assigned across languages.

## [0.3.0] - 2026-12-01

### Added
- **Supadata REST API** integration to turn YouTube videos into text. The transcript is fetched automatically when a video is processed, **stored in the database** (once per video, saves credits), then used by the AI or published directly. Supports direct responses (200) and asynchronous jobs (202, polled until done). New **Transcript (Supadata)** tab with `auto`/`native`/`generate` modes and a preferred language, a **Test Supadata** button, and a **Fetch transcript** button per video.
- **Enable AI** option. When it is off, the article is created straight from the transcript without AI: one article in the language of the video, no FAQ, no translations.
- **Videos can be processed straight from the list**: each video has "Create article (AI)", "Create article without AI", and "Dry-run" buttons, with progress on the Job card. The transcript of each video can be viewed and edited.
- **Minimum length standard**: the prompt asks for at least N words (default 200), and if the AI article is still too short, the AI is asked to rewrite it once automatically before the quality gate.
- Migration `2026_12_01_000004_add_transcript_and_ai_mode`: the `transcript_lang`, `transcript_source`, `transcript_at`, and `ai_mode` columns.
- Status filters in the video list (Waiting, Published, Scheduled, Draft, Problems, Skipped) and video thumbnails.
- Automated tests for Supadata and articles without AI (61 assertions in total).

### Changed
- The admin pages are now **full width**. The video list was redesigned: thumbnail, title, status, transcript/AI chips, articles, cost, and actions in tidy rows.
- The **Show** button on keys (YouTube, AI, Supadata, SMTP) now really shows the saved value. The value is fetched from the server on request (never printed in the page HTML), and a chip shows a masked version, e.g. `AIza…x9f2`.
- OpenAI-compatible mode no longer depends on manual transcripts: they come from Supadata automatically, and pasting one manually stays available as a fallback. Gemini now receives both the video and the transcript.
- The default minimum length went from 120 to 200 words. Prompt version 1.0 to 1.1.
- The "Reprocess" button was replaced by the process buttons in the video list. Saving a manual transcript no longer processes the video automatically.
- The publisher supports one article (no-AI mode) as well as two articles (ID + EN).
- The plugin list no longer shows "Made by rdp77" (the credit stays in the plugin header and admin footer).
- The `[Unreleased]` section was removed from the changelog; changes are recorded per release.

### Fixed
- The Show/Hide button on key fields showed nothing because the saved value was never put into the input.

## [0.2.0] - 2026-12-01

### Added
- New **Settings** page: tabs (YouTube, AI, Schedule, Notifications, Retention), cards, toggles, show/hide buttons for keys, fields that adapt to the provider and SMTP, and a save bar that is always visible.
- **AI connection test**: a short message to the provider to confirm that the key, model, and endpoint work (model, reply, latency, tokens).
- **Test with a video** (Gemini): creates an ID + EN article from one real video and shows the result and quality gate, without saving anything. Leave the video ID empty to use the latest video.
- **YouTube test** (RSS feed, API key, duration, Shorts marker) and **email test** (SMTP). Every test uses the values currently in the form, so there is no need to save first.
- **Job**: "Process now" and "Dry-run now" buttons (process today without waiting for the weekly schedule) with status, a progress bar, and a live log. If WP-Cron does not pick up the job within 20 seconds, a "Run directly on this page" button appears.
- **Changelog** page in the admin, a "View changelog" button, and Changelog and Settings links in the plugin list.
- Author credit: **rdp77** ([ravidwiputra.com](https://ravidwiputra.com)) in the plugin header, admin footer, plugin list, and README.
- Automated tests for the changelog renderer (46 assertions in total).

### Changed
- Plugin version 0.1.0 to 0.2.0. No new database migrations.
- The `Provider` interface has a new `ping()` method.
- The test email button moved from admin-post to AJAX and uses the form values. The sender address filter is now always attached and checks the settings when an email is sent.
- The "Reprocess" button only shows for videos without an article (failed, needs_transcript, dryrun, duplicate, skipped).

## [0.1.0] - 2026-11-30

First release, based on PRD v0.3.

### Added
- Weekly pipeline: YouTube channel RSS, Shorts filter (≤ 180 seconds, through `videos.list` with an API key), Indonesian and English articles generated from one source, quality gate, then automatic publishing.
- AI providers behind a single interface: **Gemini** (reads the video URL directly) and **OpenAI-compatible** (`/chat/completions`, transcript input).
- Structured output per language: title, slug, meta description, summary, 200-400 words of content, 3-5 FAQs, tags. Versioned prompt (`Prompt::VERSION`), video content treated as data (prompt injection mitigation), output sanitized with `wp_kses_post`.
- The FAQ shows as a block at the end of the article and as `FAQPage` schema (JSON-LD). It is injected through the Yoast SEO and Rank Math filters when active, or printed through `wp_head`.
- Three layers of duplicate detection: video ID in the plugin table, the `_shortsmith_video_id` post meta, and similarity of the generated title/slug.
- Quality gate: minimum length, number of FAQs, content language, meta description, model refusals/placeholders. Failing the gate means the article is created as a draft.
- Gradual publish queue (at most N videos per day, the rest is scheduled) and an optional publish delay.
- Featured image from the YouTube thumbnail (downloaded to the media library), a `youtube-nocookie` facade embed, and a "created with the help of AI" note (can be turned off).
- Immediate error notifications by email with configurable SMTP and a test email button. Identical errors within 1 hour are merged into one email with a count.
- Check of published videos in every run: deleted/private videos or changed titles are flagged in the log and notified, the articles are left as they are.
- Optional heartbeat URL for an external monitor, and an admin banner when cron has not run for more than 8 days.
- Daily cleanup cron: heavy data (payload, transcript) and old logs are deleted when they exceed the row/age limit, and minimal rows are kept so duplicate detection keeps working.
- Admin pages: Videos (status, articles, tokens, cost, actions), Settings, Log. Dry-run mode, reprocess, move to draft, paste a manual transcript.
- WP-CLI commands: `wp shortsmith run|migrate|status|cleanup`.
- Encrypted storage of API keys and the SMTP password (sodium secretbox).
- Sequential database migrations (`/migrations`) with `up` and `down`:
  - `2026_11_30_000001_create_videos_table`
  - `2026_11_30_000002_create_logs_table`
  - `2026_11_30_000003_add_prune_marker_and_status_index`
- Option to delete all data on uninstall (default: kept). Articles are never deleted.
- Pure logic tests: `php tests/run.php` (39 assertions).

### Deviations from the PRD
- Scheduling uses a **WP-Cron single event** that is rescheduled after every run, not Action Scheduler (avoids bundling a library). `DISABLE_WP_CRON` plus a server cron is recommended.
- Multiple languages: **Polylang** and **manual hreflang**. WPML is not supported yet.
- Tests are a plain PHP runner, not PHPUnit.
- There is no "video without speech" detection (every Short is assumed to contain speech).

### Known limitations
- Not tested yet on a real WordPress install, the YouTube Data API, or Gemini. Run a dry-run on 5-10 Shorts before enabling auto-publish.
- The schema integration with Yoast and Rank Math has not been tested yet.
- OpenAI-compatible mode only accepts manually pasted transcripts (there is no automatic transcript source yet).
- Dry-run results cannot be published directly; the video has to be processed again (calls the AI again).
- Videos that fail are retried automatically up to 3 times, after that they have to be reprocessed manually.
- The interface is in Indonesian only (it does not use i18n functions yet).
- The default model `gemini-flash-latest` is an alias; use a fixed model name for stable results.

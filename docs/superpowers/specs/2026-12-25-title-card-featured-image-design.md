# Title card as the featured image

Status: approved on 2026-12-25

## Intent

Articles currently use the YouTube thumbnail as their featured image. Replace it with a title card made by the plugin. The card must not look generic or AI-made, and must be a WebP file.

The Short stays embedded in the article, and its VideoObject schema does not change.

## Approaches

How the card looks (the user picked A from browser mockups):

- **A. Giant keyword (picked):** the focus keyword is set very large and slightly cropped by the bottom edge, with the full title above it. The topic is readable at small sizes.
- B. Title next to a frame of the Short: depends on the quality of the frame.
- C. Bars built from the title: can be mistaken for a data chart.

How the card is made (builder's call):

- **PHP GD on the server (chosen):** free, no external service, works from cron.
- Imagick: similar output, but GD alone is enough and a second renderer is more to maintain.
- Browser or image API: extra infrastructure or cost per image.

## The card

- 1200x630 WebP, quality 90.
- Flat background color, near-black text, no gradient, icon, or decoration.
- Title top left (Barlow Condensed SemiBold), site domain top right, keyword at the bottom (Barlow Condensed ExtraBold).
- The title shrinks and wraps to fit, and never overlaps the domain or the keyword.
- The keyword shrinks to fit the width, and wraps to two lines when it is long.
- Without a focus keyword (for example no-AI mode), the title fills the card instead.
- The color comes from a small fixed palette, chosen from the video ID: every language of one video has the same color. All colors keep at least 4.5:1 contrast with the text.

## Behavior

- One card per article language, because the title differs. Alt text is the article title.
- With Polylang media translation on, the card gets the language of its article.
- Refreshing an article redraws its card when the title or keyword changed. An image the user chose is never replaced.
- Existing articles: a button in Settings > Schedule and publishing replaces old YouTube thumbnails with cards. It uses no AI tokens and only touches images recognized as downloaded from YouTube by their stored source URL.
- Replaced images stay in the media library, because other content may use them.
- The existing on/off setting stays, with a new label: "Create a title card as the featured image".

## Fallback

The YouTube thumbnail (JPG) is used, with a warning in the Log, when:

- the server's PHP has no GD, FreeType, or WebP support;
- the title or keyword has characters the font does not cover (Arabic, Chinese, Japanese, Korean, Russian, Hindi, Thai);
- creating or saving the card fails.

A failed image never stops publishing.

## Non-goals

- Changing the Short embed.
- A card editor, style choices, or a brand color setting.
- AI images or stock photos.

## Constraints

- PHP 8.1+, WordPress 6.0+, no new dependencies.
- The two font files (about 110 KB each) and their OFL license ship in `assets/fonts/`, which the release zip already includes.
- Text layout logic is pure and covered by `tests/run.php`. Real cards are checked by eye with long, short, and accented titles.
- Admin text, README, and changelog are updated in English, and the version is bumped to 0.18.0.

## Left to the builder

Exact palette, font sizes, class structure, and how the button processes many articles without a timeout.

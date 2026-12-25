# Automatic categories and tags

## Intent

Every article gets fitting categories and tags without manual work. Terms that already exist on the
site are reused. New ones are created only when nothing fits, without spam or near-duplicates.
The video list shows the categories and tags of each article.

## Today

- The AI writes 3-5 tags without knowing which tags exist. Missing tags are created.
- Every article gets the single "Default category ID" from Settings.
- The video list shows neither.

## Approaches

1. **The AI picks from the site's list, the plugin checks again (chosen by the user).** Catches terms
   with the same meaning and terms with different spelling. Costs some extra input tokens.
2. Plugin-only matching. No extra tokens, but misses synonyms ("Keamanan" / "Security").
3. A second AI call for terms only. Slower and more expensive per article.

## Rules

Decided by the user:

- At most 3 categories and 5 tags per article.
- Reuse an existing term first. Create one only if none fits.
- Java and JavaScript are different terms.
- Versions: PHP 7 and PHP 8 are different **tags** but the same **category**, PHP.
- The video list shows categories and tags.

Proposed in the conversation and accepted with approach 1:

- At most 1 new category and 2 new tags per article. The 5-tag limit includes the default tags.
- The default category is used when the AI gives no usable category, and in no-AI mode.
- With Polylang, new categories are created per language and linked as translations.
- Existing articles are not changed. "Update to prompt" also keeps their categories and tags.

## Design

**Prompt.** The AI gets the existing category and tag names in the article language, most used first
(up to 100 categories and 200 tags). It returns `categories` (1-3) and `tags` (3-5), prefers exact names from
the lists, and never puts a version number in a category. Term names are data, not instructions.

**Matching.** One class handles both taxonomies. It checks all terms on the site, not only the ones sent to the AI:

- Ignores case, accents, punctuation, spacing, and word order: "Tips Laravel" = "laravel-tips",
  "Node.js" = "NodeJS".
- Keeps `+` and `#`, so C, C++, and C# stay different.
- Never matches on part of a word, so Java does not match JavaScript.
- Categories: an exact match wins. Otherwise a version at the end is dropped before matching and creating
  ("PHP 8.3" and "Laravel v11" become "PHP" and "Laravel"). Tags keep the version.
- Terms over the "new" limit are dropped. Existing terms do not count toward it.

**Polylang.** Only terms in the article language are matched. This also fixes the current duplicates, where a manual
`laravel` tag is missed and `laravel-id` is created. A translated article uses the translations of the source
article's categories. If one has no translation, it is created from the AI's name and linked.

**Repair button.** "Fix language (Polylang)" currently replaces the categories with the default one. It will
keep them, and set the default only when the article has no category of its own.

**Video list.** The Articles column shows Categories and Tags under each language badge, read from the
WordPress post, so manual edits show too. Terms load in one query per page, not one per article. An article
without terms shows "-". The dry-run preview also lists the suggested categories.

## Builder's calls

- `Prompt::VERSION` stays at 3.1. A bump would offer to rewrite every old article, which costs tokens and would
  not change its categories.
- No new settings and no database migration. The limits are constants.
- Release as 0.20.0 with CHANGELOG and README updates.

## Non-goals

- Categorizing old articles.
- Merging or deleting duplicate terms that already exist.
- Subcategories: new categories are top level.

## Tests

- `tests/run.php`: matching (Java/JavaScript, PHP 7/PHP 8 for tags and categories, C/C++/C#, word order), limits,
  parser, and fallback.
- A trial WordPress with Polylang: create, reuse, translation links, repair, and the video list.

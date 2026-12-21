# AGENTS.md

Rules for agents and contributors who change the Shortsmith plugin.

## Code

Every change must be reusable, maintainable, readable, and no more complex than its job requires.

- **Reuse first.** Check `includes/` before writing a new helper. Existing examples: `Admin::badge()`, `Settings::get()`, `Http`, `Logger`, `Languages`, `Db::table()`.
- **One responsibility per class or function.** Logic used in two or more places moves into one shared function instead of being copied.
- **Fix at the root.** If a shared function is wrong, fix that function once. Do not add guards at every caller.
- **Keep it simple.** No new abstractions, interfaces, or dependencies until they are needed. Short functions, early returns, clear names.
- **Readable.** Descriptive names for variables and functions. Comments explain *why*, not *what*. Follow the style of the surrounding file (WordPress Coding Standards, `Shortsmith` namespace, `class-*.php` files).
- **Guard trust boundaries.** Sanitize `$_POST`/`$_GET` input, route AJAX through `Ajax::guard()` (capability + nonce), escape output (`esc_html`, `esc_attr`, `esc_url`), and run SQL through `$wpdb->prepare`.
- **Technical content is in English.** Code comments, docblocks, file headers, identifiers (variables, functions, internal status and step names), log event names, log context keys, test descriptions, commit messages, and developer docs are all written in English. Only text the site admin reads stays Indonesian: UI labels, admin notices, log and error messages, emails, and the AI prompt content.
- **Database schema changes** go in a new file under `migrations/`, never as direct table edits. Always bump `SHORTSMITH_VERSION` with it: the migrator only runs when the version changes.
- **After changing code:** run `php tests/run.php` and `graphify update .`.

## Design (admin UI)

The UI must be consistent across every admin page.

- **Tokens, not raw values.** Colors, radii, and shadows use the `--ss-*` variables on `.ss-wrap` (`assets/admin.css`). Add a new token there if needed. Do not hardcode hex values in components.
- **Palette:** plum `--ss-plum` (ink and dark surfaces), violet `--ss-accent` (primary actions), and the spectrum `--ss-spectrum` (coral, saffron, teal, violet). The spectrum is only for the header rule and the progress bar. Do not use it as decoration anywhere else.
- **The plum surface** is reserved for places where an action is run or saved (`.ss-job`, `.ss-savebar`). The primary button there is saffron. New components on a dark surface override `--ss-*` tokens instead of rewriting styles.
- **Flat cards** with no shadow. Hierarchy comes from surface and heading size, not shadows or gradients.
- **Reuse existing components:** `.ss-card`, `.ss-card__head`, `.ss-hero`, `.ss-actions`, `.ss-help`, `.ss-muted`, `.ss-progress`, and badges via `Admin::badge()` / `status_badge()` / `level_badge()`.
- **One source for form controls.** Inputs, selects, and textareas are styled automatically inside `.ss-wrap` (height `--ss-control-h`, border, radius, focus). New components only set width or flex. Do not repeat border, height, or radius.
- **Choosers use native elements.** Use `<select>` for a fixed list, or `<input>` + `<datalist>` when the user can also type a value (like the model field). Do not build a custom dropdown.
- **Buttons use WP classes** (`button`, `button-primary`) in three sizes: `button-small` (30px), default (matches inputs, 40px), and `button-large` (46px). All become 44px on mobile. Do not create your own button classes.
- **Badge tones are limited** to `neutral`, `info`, `success`, `warn`, and `danger`. A status always has text, never color alone.
- **Class prefix `ss-`** with BEM naming (`.ss-block__elem--mod`). Scope every style to `.ss-wrap` so nothing leaks into WP admin.
- **Accessibility:** text contrast at least WCAG AA (4.5:1). Focus is visible through `:focus-visible` (never `outline: none` without a replacement). Every control works with a keyboard. Touch targets are at least 44px on mobile. No horizontal overflow.
- **Data has three visible states:** empty, loading, and error.
- **UI language:** labels in Indonesian, with technical terms in English in parentheses where needed. No dead buttons or links that go nowhere.

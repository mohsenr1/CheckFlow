# Checkflow — working notes for AI agents

Checkflow is a WordPress plugin that turns WooCommerce's cart → checkout →
thank-you flow into a designable journey. This file is the short version; the
authoritative guide is `docs/PLAN.md`.

## Read first

`docs/PLAN.md` is the architecture reference, the build roadmap and the record
of every decision, one numbered section per release. Read the sections for the
area you are about to touch (the last section is always the current version).
If you change runtime behaviour, admin markup or UX copy, append a new numbered
section explaining what changed and why, then update the `readme.txt` changelog
and bump `CHECKFLOW_VERSION` in `checkflow.php`.

## Layout

- `includes/` — runtime classes. `class-admin.php` holds every admin screen:
  `screen_funnels` (list), `screen_editor`, `screen_stats`, `screen_settings`,
  `screen_health`. Line numbers drift, so grep for `function screen_` first.
- `assets/css/admin.css`, `assets/js/admin.js`, `assets/js/flow.js` — admin UI.
- `templates/` — front-end markup. `includes/helpers.php` — `checkflow_settings()`,
  `checkflow_admin_url()`, `checkflow_price()`.
- `tests/` — `harness.php` and regression scripts run by `bin/run-tests.sh`.
- `preview-*.png` in the repo root are scratch screenshots. Leave them alone.

## Commands

- Syntax check: `"C:\Program Files (x86)\Local\resources\extraResources\lightning-services\php-8.2.29+0\bin\win64\php.exe" -l includes/class-admin.php`
- Regression harness: `bash bin/run-tests.sh http://test-84.local` — needs the
  Local site running, because the PHP CLI here cannot bootstrap WordPress. It
  installs a token-gated mu-plugin and removes it on exit.
- Translation template: `php bin/make-pot.php`. Never edit `languages/*.pot`
  by hand.

## Code conventions

- Tabs, WordPress PHPCS. Escape every output (`esc_html`, `esc_attr`,
  `esc_url`, `wp_kses_post`) and unslash every input.
- Every string goes through `__( '…', 'checkflow' )`; add a
  `/* translators: … */` comment above any call with a placeholder, and use
  `_n()` with both forms.
- No inline styles for static styling. Put classes in `assets/css/admin.css`
  and use logical properties (`margin-inline-start`, `inset-inline-end`,
  `scroll-margin-block-start`) so right-to-left locales work. A computed value
  that changes per row — such as the width of a `.checkflow-bar` — stays inline.
- No new dependencies, no build step, no copyright headers. Remove inline
  styles you touch while you are in the file.
- Do not commit, branch or push unless asked.

## UX rules for admin screens

These come from `docs/PLAN.md` §37 and apply to every new screen or field.

1. One sentence of help per control. Longer explanations go in
   `<details class="checkflow-more">`, not a paragraph under the card.
2. Show a human label, store a machine key. Use
   `Checkflow_Admin::status_label()` instead of `ucfirst( $status )`.
3. Prefer a choice (select, switch) to free text.
4. Every list and report needs an empty state that names the next action.
5. Filters filter. Maintenance and repair actions live in a collapsed
   `checkflow-maintenance` block, away from the filter row.
6. Destructive row actions belong in `.row-actions`, last, with a confirmation.
7. Every table cell has a labelled header; no blank `<th>`.
8. If a screen prints a statistic people misread, explain it in one line next
   to the number, and only when it is relevant.
9. A rate is sessions that did the thing divided by sessions that could have
   (`COUNT(DISTINCT session_id)`, never rows), and a displayed percentage is
   capped at 100. If a number can pass 100%, fix the unit, not the display.
   See `docs/PLAN.md` §38.

## Definition of done

`php -l` every changed PHP file, run the harness when the site is reachable,
re-read the diff for escaping and translation coverage, and leave the version,
changelog and `docs/PLAN.md` section in sync.

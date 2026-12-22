# Checkflow — working plan for "every detail works" and the AI Connector

This plan turns the goal into small tasks. Each task has one action and one
check. A task is done only when its check passes and the result is written
down (test, `docs/PLAN.md` section, changelog, version bump when runtime
behaviour changes).

Status (updated 2026-12-20, P0 close-out):

- `php -l` is clean on every PHP file in the plugin.
- `node --check` is clean on `admin.js`, `flow.js`, `checkflow.js`.
- `tests/flow-*.js` all pass.
- **P0.1 and P0.2 are done.** `http://test-84.local` answered HTTP 200 and
  `bash bin/run-tests.sh http://test-84.local` reported **715 passed, 0
  failed**, plus 9 flow text, 5 layout, 15 links and 3 touch checks. Exit 0.
- **P1.1–P1.11 are done in 0.10.119–0.10.133** (schema, repository/models,
  resolver, router, conditions, capture, forms, branches, step types,
  variants, auth; defects D17–D51 fixed, including the P1.4 router, P1.5
  conditions and P1.6 capture follow-ups in 0.10.125–0.10.127, the browser
  form handoff check in 0.10.128, the P1.8 branches audit in 0.10.129, the
  D37 editor options round-trip fix in 0.10.130, the P1.9 step types audit
  in 0.10.131, the P1.10 variants audit in 0.10.132 and the P1.11 auth
  audit in 0.10.133).
  **D6–D9 are fixed in 0.10.120** (recovery erasure by phone, order-meta
  decision, unused capability removed, settings unknown-key test). Harness:
  1205 passed, 0 failed. P1.12 is the next open microtask.
- P0.3 had nothing to fix.
- **P0.4, P0.5 and P0.6 are done** (below): the class and screen map, the
  route table and the one-command gate in `bin/run-tests.sh`.
- There is **no** Abilities API / AI Connector layer in the plugin yet.
  AI is only the "Write variants with AI" admin action (OpenAI-compatible
  endpoint in Settings).
- The first static pass (P4.1–P4.5) fixed four defects in 0.10.113, and
  **D5 was fixed in 0.10.115**; the fixed and open defects are listed under
  "Defect log" at the end.
- A browser UI/UX pass on the Local site (logged in as admin) covered P3.1,
  P3.2, P3.3, P3.5, P3.6 and P3.7 and fixed four defects in 0.10.114
  (D10–D13). **P3.4's keyboard drag paths, P3.8 RTL and P3.9 (360/768/1440 px
  on all five screens) are done in 0.10.118** (D14–D16 fixed).

Task IDs: `P0` baseline, `P1` runtime, `P2` payments, `P3` admin UX,
`P4` security/i18n, `P5` end-to-end journeys, `P6` AI Connector,
`P7` release. Microtasks are ordered; do them in order unless a task says
otherwise. Do not batch two microtasks into one check.

---

## P0 — Baseline and safety net

- **P0.1** Start the Local site `test-84` and check `curl -I http://test-84.local`.
  Done when HTTP 200 returns.
- **P0.2** Run `bash bin/run-tests.sh http://test-84.local` and save the log.
  Done when the pass/fail counts are recorded in `docs/PLAN.md`.
- **P0.3** Fix any failing harness case before any other work. One commit-sized
  change per failure; rerun the single case if possible, then the harness.
- **P0.4** Build a feature → code → test map in `docs/AUDIT-PLAN.md` (one row
  per class in `includes/` and per admin screen). Done when every class has
  at least one covering harness assertion or an explicit "uncovered" mark.
- **P0.5** List every `wp_ajax_checkflow_*`, `admin_post_checkflow_*` and REST
  route with its handler, nonce, capability and test. Done when the table has
  no blank cell.
- **P0.6** Add a "no regressions" gate: harness + `flow-*.js` + `php -l` +
  `node --check` in one command (`bin/run-tests.sh` already does most of it).
  Done when one command reports all four results.

## P0.4 — Feature → code → test map

One row per class file in `includes/` (class files only; `includes/lib/` is the
bundled tFPDF library). "Harness §N" means an assertion in `tests/harness.php`
section N. "Uncovered" names the microtask that must add coverage.

| Class / file | Feature | Covering test |
| --- | --- | --- |
| `Checkflow_Admin` (`class-admin.php`) | Admin screens, funnel save, settings save, AJAX testers, maintenance actions | Harness §4, §6, §7, §26c, §26g, §26h, §27b, §27c, §28b, §30, §79; browser P3 pass |
| `Checkflow_Assets` (`class-assets.php`) | Admin and front-end script/style loading | **Uncovered** — P1.28 |
| `Checkflow_Attribution` (`class-attribution.php`) | First-touch traffic source | Harness §9 |
| `Checkflow_Auth` (`class-auth.php`) | Password, OTP, JWT, SSO sign-in | Harness §78, §91 |
| `Checkflow_Blocks` (`class-blocks.php`) | Checkout and funnel blocks | **Uncovered** — P1.24 |
| `Checkflow_Branches` (`class-branches.php`) | Branch selection, email/webhook actions, failed-email log | Harness §4, §26e, §26f, §26g, §26h, §29, §88 |
| `Checkflow_Bumps` (`class-bumps.php`) | Order bumps in the cart | Harness §3 |
| `Checkflow_Capture` (`class-capture.php`) | Visitor field values across funnel steps | Harness §86 |
| `Checkflow_Charging` (`class-charging.php`) | Shared one-click charge registry and settlement | Harness §27b–§27g (gateway flows), §27f fallback |
| `Checkflow_Commerce` (`class-commerce.php`) | Order revenue, net revenue, repair | **Uncovered** — repair path belongs to P1.20 |
| `Checkflow_Conditions` (`class-conditions.php`) | Rule engine and evaluation context | Harness §2, §9, §26b, §26c, §85 |
| `Checkflow_Copy` (`class-copy.php`) | AI copy request and answer parsing | Harness §30 |
| `Checkflow_Coupons` (`class-coupons.php`) | Coupon rules on checkout steps | Harness §7 |
| `Checkflow_Events` (`class-events.php`) | Event writes and reporting window | Harness §1, §9, §10 |
| `Checkflow_Fields` (`class-fields.php`) | Custom checkout fields, classic and block | Harness §28 |
| `Checkflow_Forms` (`class-forms.php`) | Form step rendering and submit | Harness §87 |
| `Checkflow_Health` (`class-health.php`) | Health checks | Harness §8, §27b (health screen render) |
| `Checkflow_Invoice` (`class-invoice.php`) | Invoice shortcode, PDF build, access check | Harness §28 (PDF, RTL text, URL); download handler untested |
| `Checkflow_Models` (`class-models.php`: Funnel, Step, Variant) | Funnel/step/variant data shapes | Harness §7, §26e, §30; hydrate checks in §81 |
| `Checkflow_Mollie_Charging` (`class-mollie-charging.php`) | Mollie off-session charge | Harness §27g |
| `Checkflow_Offers` (`class-offers.php`) | Upsell, downsell, cross-sell offers | Harness §27c, §28 |
| `Checkflow_PayPal_Charging` (`class-paypal-charging.php`) | PayPal off-session charge | **Uncovered** — P2.4 |
| `Checkflow_PDF_Text` (`class-pdf-text.php`) | Arabic/Persian shaping and bidi for PDF | Harness §28 |
| `Checkflow_Plugin` (`class-plugin.php`) | Boot loader | Implicit — every harness request boots it |
| `Checkflow_Portability` (`class-portability.php`) | Export/import, catalogue, templates | Harness §4, §10, §26f |
| `Checkflow_Privacy` (`class-privacy.php`) | Exporter and eraser | Harness §5, §26f, §78, §83 |
| `Checkflow_Recovery` (`class-recovery.php`) | Abandoned checkout recovery | Harness §5 |
| `Checkflow_Repository` (`class-repository.php`) | Funnel storage, slugs, caches, overrides | Harness §4, §10, §26c, §26d, §26f, §28, §28b, §30, §81 |
| `Checkflow_Resolver` (`class-resolver.php`) | Funnel and step lookup for a request | Harness §82 |
| `Checkflow_Rest` (`class-rest.php`) | `checkflow/v1` routes | **Uncovered** — P1.25 |
| `Checkflow_Router` (`class-router.php`) | Rewrites, cart/checkout takeover, redirects | Harness §84 |
| `Checkflow_Rules` (`class-rules.php`) | Payment and shipping gateway rules | **Uncovered** — P1.14 |
| `Checkflow_Schema` (`class-schema.php`) | Tables, versions, activation, uninstall | Harness §80, plus bootstrap (top), §5, §10 |
| `Checkflow_Segments` (`class-segments.php`) | Store-wide audience segments | Harness §26c, §26d |
| `Checkflow_Settings` (`class-settings.php`) | Settings access and defaults | Harness §4, §5, §26c, §26d, §29, §30, §79 |
| `Checkflow_Shortcodes` (`class-shortcodes.php`) | Funnel shortcodes | **Uncovered** — P1.24 |
| `Checkflow_Sms` (`class-sms.php`) | SMS presets and sending | **Uncovered** — P1.12 (only stored SMS log rows in §5, §78) |
| `Checkflow_Square_Charging` (`class-square-charging.php`) | Square off-session charge | Harness §27e |
| `Checkflow_Stats` (`class-stats.php`) | Views, orders, revenue, variants | Harness §1, §9, §10, §90 |
| `Checkflow_Step_Types` (`class-step-types.php`) | Step type registration and render callbacks | Harness §10, §89 |
| `Checkflow_Steps` (`class-steps.php`) | Step routing and validation | Harness §4, §10 |
| `Checkflow_Stripe_Charging` (`class-stripe-charging.php`) | Stripe off-session charge | Harness §27b, §27c, §28 |
| `Checkflow_Variants` (`class-variants.php`) | A/B weights, schedules, auto-stop | Harness §7, §10, §90 |
| `Checkflow_WooPayments_Charging` (`class-woopayments-charging.php`) | WooPayments off-session charge | Harness §27d |
| `Checkflow_WPML` (`class-wpml.php`) | WPML string and URL integration | **Uncovered** — P1.26 |
| `helpers.php` (no class) | Shared helper functions | Covered indirectly by every harness section |

### Admin screens

| Screen | Code | Covering test |
| --- | --- | --- |
| Funnels | `Checkflow_Admin::screen_funnels()` | Browser UI pass 0.10.114 and width sweep 0.10.118; no harness assertion (uncovered in harness) |
| Templates | `Checkflow_Admin::screen_templates()` | Browser UI pass 0.10.114 and width sweep 0.10.118; no harness assertion (uncovered in harness) |
| Funnel editor | `Checkflow_Admin::screen_editor()` | Browser keyboard/RTL/width checks 0.10.116–0.10.118; harness covers only save and offer editor (§6, §27c, §28b, §30); full render uncovered |
| Statistics | `Checkflow_Admin::screen_stats()` | Browser RTL/width checks 0.10.118; Stats data in §1, §9; full render uncovered |
| Settings | `Checkflow_Admin::screen_settings()` | Harness §79 (secret fields render and save); browser RTL/width checks 0.10.118; rest of render uncovered |
| Health | `Checkflow_Admin::screen_health()` | Harness §27b renders the screen; checks in §8 |

## P0.5 — Route table

Every `admin_post_checkflow_*`, `wp_ajax_checkflow_*` and `checkflow/v1` route.
"None (open)" means no test calls the handler yet; the row names the
microtask that will cover it.

| Route / action | Handler | Nonce | Capability | Test |
| --- | --- | --- | --- | --- |
| `admin_post_checkflow_save_funnel` | `Checkflow_Admin::save_funnel()` | `check_admin_referer('checkflow_save_funnel')` (`_wpnonce`) | `manage_woocommerce` | Harness §6, §26c, §28b |
| `admin_post_checkflow_delete_funnel` | `Checkflow_Admin::delete_funnel()` | `checkflow_delete_funnel_{id}` | `manage_woocommerce` | None (open) |
| `admin_post_checkflow_save_settings` | `Checkflow_Admin::save_settings()` | `checkflow_save_settings` | `manage_woocommerce` | Harness §79 |
| `admin_post_checkflow_refresh_catalogue` | `Checkflow_Admin::refresh_catalogue()` | `checkflow_refresh_catalogue` | `manage_woocommerce` | None (open) |
| `admin_post_checkflow_forget_failed_email` | `Checkflow_Admin::forget_failed_email()` | `checkflow_forget_failed_email` | `manage_woocommerce` | None directly (model path in §26f) |
| `admin_post_checkflow_resend_failed_email` | `Checkflow_Admin::resend_failed_email()` | `checkflow_resend_failed_email` | `manage_woocommerce` | Harness §26h |
| `admin_post_checkflow_settle_charges` | `Checkflow_Admin::settle_charges()` | `checkflow_settle_charges` | `manage_woocommerce` | Harness §27b |
| `admin_post_checkflow_repair_revenue` | `Checkflow_Admin::repair_revenue()` | `checkflow_repair_revenue` | `manage_woocommerce` | None (open; P1.20) |
| `admin_post_checkflow_export_funnel` | `Checkflow_Admin::export_funnel()` | `checkflow_export_funnel_{id}` | `manage_woocommerce` | None directly (Portability export in §4) |
| `admin_post_checkflow_import_funnel` | `Checkflow_Admin::import_funnel()` | `checkflow_import_funnel` | `manage_woocommerce` | None directly (Portability import in §4) |
| `wp_ajax_checkflow_test_rule` | `Checkflow_Admin::test_rule()` | `check_ajax_referer('checkflow_test_rule', 'nonce', false)` (`nonce`) | `manage_woocommerce` | Harness §85 |
| `wp_ajax_checkflow_ai_copy` | `Checkflow_Admin::ai_copy()` | `check_ajax_referer('checkflow_ai_copy', 'nonce', false)` (`nonce`) | `manage_woocommerce` | None directly (Copy in §30) |
| `admin_post_checkflow_invoice_pdf` and `admin_post_nopriv_checkflow_invoice_pdf` | `Checkflow_Invoice::download_pdf()` | No nonce; `key` must be the order key, checked by `Checkflow_Invoice::can_view()` | `manage_woocommerce` or matching order key (nopriv allowed with the key) | None for handler (PDF build and URL in §28) |
| `POST checkflow/v1/auth/otp` | `Checkflow_Rest::otp()` | `public_permission()`: `X-WP-Nonce` = `wp_rest` | Public (logged-out allowed) | None (open; P1.25) |
| `POST checkflow/v1/auth/verify` | `Checkflow_Rest::verify()` | `public_permission()`: `X-WP-Nonce` = `wp_rest` | Public (logged-out allowed) | None (open; P1.25) |
| `POST checkflow/v1/auth/logout` | `Checkflow_Rest::logout()` | `logged_in_permission()`: `X-WP-Nonce` = `wp_rest` | Logged-in user | None (open; P1.25) |
| `POST checkflow/v1/events` | `Checkflow_Rest::track()` | `public_permission()`: `X-WP-Nonce` = `wp_rest` | Public (logged-out allowed) | None for route (Events in §1, §9; P1.25) |
| `GET checkflow/v1/stats` | `Checkflow_Rest::stats()` | `admin_permission()`: `X-WP-Nonce` = `wp_rest` | `manage_woocommerce` | None for route (Stats in §1, §9; P1.25) |
| `GET checkflow/v1/funnels` | `Checkflow_Rest::funnels()` | `admin_permission()`: `X-WP-Nonce` = `wp_rest` | `manage_woocommerce` | None for route (Repository in §4, §26c; P1.25) |

## P0.6 — One-command gate

`bash bin/run-tests.sh http://test-84.local` now runs and reports four checks
in one command, then prints a `Summary:` line and exits non-zero if any check
fails:

1. `php -l` on every plugin PHP file outside `includes/lib/` and `node_modules/`.
2. `node --check` on every `assets/js/*.js` file.
3. The HTTP harness (`tests/harness.php`).
4. All `tests/flow-*.js` checks.

The PHP binary is taken from `CHECKFLOW_PHP`, then `php` on PATH, then the
Local PHP 8.2 path on this machine.

## P1 — Runtime engine audit (one class per microtask)

For each class: read the code, write one failing test for a real edge case
if a gap exists, fix, rerun. Done when the class has a passing test for the
normal path and one for the failure path.

- **P1.1** `Checkflow_Schema` — activation, `maybe_upgrade()` from 1.0/1.1/1.2
  to 1.3.0, missing table repair, multisite, uninstall.
- **P1.2** `Checkflow_Models` / `Checkflow_Repository` — hydrate, save,
  delete, slug uniqueness, `update_settings` merge (unknown keys kept),
  `save_steps` unknown keys kept, step key change keeps other keys, cache
  flush, override single-owner.
- **P1.3** `Checkflow_Resolver` — entry step, step lookup by key/page,
  missing step, unpublished funnel, preview mode, cart/checkout override
  lookup, funnel priority tie-break.
- **P1.4** `Checkflow_Router` — native `/cart/` and `/checkout/` takeover,
  301 forward from funnel URLs, rewrite flush after version change, query
  vars, canonical redirects, REST/AJAX requests not intercepted.
- **P1.5** `Checkflow_Conditions` — every source, every operator, nested
  `all`/`any`/`none`, depth guard, missing data, type coercion (0, "0",
  empty string), invalid JSON, `is_not` on deleted segment, evaluation
  context parity between editor tester and runtime.
- **P1.6** `Checkflow_Capture` — GET/POST carry-over, session storage,
  prefill, sanitization, expiry, multiple steps with same field key.
- **P1.7** `Checkflow_Forms` — form render, required fields, nonce, submit
  target, button step navigation, error states, spam/duplicate guard.
- **P1.8** `Checkflow_Branches` — branch selection order, first match wins,
  webhook payload/tokens, email subject/body tokens, no send in preview or
  admin, `checkflow_branch_email` filter, failed-email record/limit/drop
  counter, resend, remove, multi-recipient retry. Done in 0.10.129;
  harness §88.
- **P1.9** `Checkflow_Step_Types` — registration, filter, duplicate key,
  render callback, shared routing/conditions/variants/analytics. Done in
  0.10.131; harness §89.
- **P1.10** `Checkflow_Variants` — sticky assignment, weight 0, weights not
  summing to 100, schedule start/end UTC, auto-stop winner only for new
  visitors, winner schedule closes, preview ignores schedule. Done in
  0.10.132; harness §90.
- **P1.11** `Checkflow_Auth` — password, phone OTP, JWT, SSO, verified-phone
  gate, nonce/rate limit on OTP, code expiry, replay, logged-in bypass,
  redirect back, guest access when allowed. Done in 0.10.133; harness §91.
- **P1.12** `Checkflow_SMS` — provider presets, `checkflow_sms_send` hook,
  missing credentials error, timeout handling, no key in logs.
- **P1.13** `Checkflow_Bumps` — conditional eligibility, price/tax/shipping,
  add/remove in cart, quantity, block checkout path, order meta, refund.
- **P1.14** `Checkflow_Rules` — payment gateway rules, shipping method rules,
  first match, empty rule set, rules after checkout refresh, blocks checkout.
- **P1.15** `Checkflow_Coupons` — condition match, already applied, invalid
  code, usage limit, removal policy (never auto-removed), session.
- **P1.16** `Checkflow_Offers` — upsell/downsell/cross-sell eligibility, accept
  and skip actions, order item added, total/tax recalculated, decline
  rollback, one offer per step, offer after payment.
- **P1.17** `Checkflow_Fields` — field types, validation, required, hide
  rules, label/placeholder/default, `_checkflow_<key>` meta save, order
  emails/export, Checkout block Additional Fields API, classic vs block
  differences documented.
- **P1.18** `Checkflow_Recovery` — cart capture, contact capture, reminder
  once only, token link restores cart and A/B variant, expiry, unsubscribe,
  cron, retention cleanup.
- **P1.19** `Checkflow_Events` / `Checkflow_Attribution` — event writes,
  first-touch source, 30-day cookie, internal referrer, UTM source+medium,
  visitor source rule source.
- **P1.20** `Checkflow_Stats` — session-based rates (never > 100%), empty
  period, revenue per source, variant confidence / chance to be best,
  auto-stop status, cache invalidation, repair revenue.
- **P1.21** `Checkflow_Portability` — export/import round-trip, unknown keys,
  segments merge/collision, catalogue validation, cache 12h/15min, category
  labels, templates filter, starter import as draft, file errors.
- **P1.22** `Checkflow_Privacy` — exporter/eraser for events, visitors,
  failed emails (whole-value match), recovery carts, phone OTP records,
  suggested policy text.
- **P1.23** `Checkflow_Invoice` — shortcodes, access check (order key,
  customer, manager), print/PDF, PDF download nonce, RTL shaping, missing
  fields, logo/footer/note settings.
- **P1.24** `Checkflow_Blocks` / `Checkflow_Shortcodes` — every block and
  shortcode renders in draft, published, and non-funnel pages; attributes
  sanitized; no fatal when WooCommerce template is missing.
- **P1.25** `Checkflow_Rest` — each route: method, permission, input
  validation, error shape, nonce/application password, rate limit, no data
  leak for public routes.
- **P1.26** `Checkflow_WPML` — translated strings, per-language step URLs,
  language switch keeps journey state.
- **P1.27** `Checkflow_Health` — each check has a true positive and a fixed
  false positive test; manual actions (settle charges, resend, remove,
  repair) use nonce and capability; warning count matches list.
- **P1.28** `Checkflow_Assets` — scripts/styles load only where needed,
  versioned URLs, front-end JS works with cache headers, no inline static
  styles (per AGENTS.md).

## P2 — Payments and one-click charging

One microtask per gateway plus one shared.

- **P2.1** `Checkflow_Charging` — listener registry, fallback "unavailable"
  order note, pending query, 5-minute lock, manual settle bypass, unknown
  state, rollback helper restores total and removes item.
- **P2.2** Stripe — success, decline, timeout/5xx unknown, pending settle,
  idempotency key replay, test/live mode, missing keys.
- **P2.3** WooPayments — same six cases as P2.2.
- **P2.4** PayPal — same six cases as P2.2.
- **P2.5** Square — same six cases as P2.2.
- **P2.6** Mollie — same six cases as P2.2.
- **P2.7** Cross-gateway matrix test: one order per gateway through the same
  harness scenario, assert identical order meta, notes and status.
- **P2.8** Refund/cancel after charge: document and test what happens to the
  offer item and total.

## P3 — Admin UX audit (apply AGENTS.md UX rules 1–9)

One microtask per screen; each ends with the screen's checklist below.

- **P3.1** Shared checklist: every control has ≤ 1 sentence help; no inline
  static styles; every list has an empty state naming the next action; all
  destructive actions are last in `.row-actions` with confirmation; filters
  and maintenance are separate; every `<th>` has text; misreadable stats have
  a one-line note; percentages use sessions, capped by unit.
- **P3.2** `screen_funnels` — status labels via `status_label()`, step
  preview, empty state, row actions. No inline styles.
- **P3.3** `screen_templates` — search, category/source filters, empty state,
  catalogue status, import error, remote failure.
- **P3.4** `screen_editor` — General, steps, routing, conditions, offers,
  bumps, forms, branches, variants, AI copy, flow diagram. Keyboard path for
  every drag action. Unsaved-changes guard. Save round-trip keeps unknown
  keys. Delete/duplicate/reorder step.
- **P3.5** `screen_stats` — period filter, empty state, rates, source table,
  variant table, maintenance block.
- **P3.6** `screen_settings` — jump bar, each section saves only its fields,
  unknown keys kept, validation messages, AI endpoint/key handling (key
  never printed back).
- **P3.7** `screen_health` — count, problems first, checks link to the fix
  screen, maintenance actions with confirmation.
- **P3.8** RTL check: switch site to an RTL locale, check the editor, flow
  diagram, stats and settings. Done when no clipped labels or broken margins.
- **P3.9** Responsive check at 360, 768, 1440 px on all five screens.

## P4 — Security, escaping and translation

- **P4.1** Run a grep audit for `echo` without `esc_*` / `wp_kses_post` in
  `includes/` and `templates/`; fix each real gap.
- **P4.2** Run a grep audit for `$_GET`/`$_POST`/`$_REQUEST` without
  `wp_unslash` + sanitize; fix each gap.
- **P4.3** Check every AJAX and admin-post handler has nonce + capability in
  the right order (nonce, capability, then work).
- **P4.4** Check every REST route's permission and input schema.
- **P4.5** Check every SQL query is prepared or uses int-cast placeholders.
- **P4.6** Check every output goes through `__()` with text domain and every
  placeholder call has a `/* translators: */` comment; run
  `php bin/make-pot.php`; no diff in strings that were not changed.
- **P4.7** Check `uninstall.php` removes options, tables, transients and
  scheduled events, and only when the store asked for data removal.
- **P4.8** Check webhook URL handling (scheme allow-list, no local loopback
  unless filter allows, timeouts, no secret in logs).
- **P4.9** Check AI copy endpoint: key stored and never returned, URL
  validation, response size limit, timeout, no request when key is empty.

## P5 — End-to-end merchant journeys (real site, real WooCommerce)

Each microtask is a scripted walkthrough with a written pass/fail list.

- **P5.1** Guest checkout funnel: cart → checkout → thank-you with one
  product, one bump, one offer, one custom field, one conditional gateway.
- **P5.2** Logged-in checkout with saved card and one-click upsell on Stripe
  (test mode) and Mollie (test mode).
- **P5.3** Login wall: phone OTP and password; verify redirect and return.
- **P5.4** Lead funnel: landing → form → branch email + webhook → thank-you.
- **P5.5** A/B test: two variants, 100 views, auto-stop serves winner, stats
  show it.
- **P5.6** Recovery: abandoned checkout → reminder email → link restores cart
  and variant.
- **P5.7** Coupon and audience segment: segment rule changes coupon, field
  and offer in one run.
- **P5.8** Import/export: export funnel, import on a clean state, compare
  step settings and behaviour.
- **P5.9** Checkout block: custom fields appear, rules hide/require, bumps
  and shipping/payment rules work, documented limits hold.
- **P5.10** Plugin deactivate/reactivate and upgrade from previous version
  preserve data and do not fatal.

## P6 — WordPress AI Connector: funnel actions for AI agents

Goal: a user can ask an AI agent to add, change or remove something in a
funnel, and the agent does it through WordPress. The WordPress way in 2026
is the **Abilities API** (`wp_register_ability`, core since 6.9), exposed to
agents as MCP tools by the **MCP Adapter** plugin, with the **AI Client**
(core since 7.0) for generating content. Checkflow must register abilities;
it must not build its own AI endpoint for edits.

Design rules:

- Register only when `function_exists( 'wp_register_ability' )`. On older
  WordPress, show an admin notice that names the minimum version.
- Every ability is small and does one thing. Prefer `update_step` with a
  partial patch over "replace_funnel".
- Every ability validates its input against a JSON schema, returns a clear
  error, and checks capability inside the callback too (not only in the
  meta permission callback).
- Every write ability returns the changed object and a short human summary.
- Destructive abilities (delete funnel, delete step, remove offer) need an
  explicit confirmation flag in input and are annotated `destructive: true`.
- No ability can output secrets (AI key, SMS key, gateway keys).
- All writes go through the same repository and save path as the admin
  screen, so validation, unknown-key preservation and cache flush are
  identical.
- Add an optional audit log entry (user, ability, funnel, summary) under
  Checkflow → Health or Settings.

Microtasks:

- **P6.1** Spike: confirm Abilities API function names and annotations on the
  installed WordPress (check `wp_get_ability`, `wp_has_ability`,
  `wp_register_ability`, categories). Write the result in `docs/PLAN.md`.
- **P6.2** New `includes/class-abilities.php` and load it from `class-plugin.php`
  only when the Abilities API exists. Category `checkflow`.
- **P6.3** Read abilities: `checkflow/list-funnels`, `checkflow/get-funnel`
  (full steps, settings, variants), `checkflow/list-steps`,
  `checkflow/get-step`, `checkflow/get-stats`, `checkflow/list-templates`.
- **P6.4** Funnel write abilities: `checkflow/create-funnel` (title, optional
  template), `checkflow/update-funnel` (title, status, settings patch),
  `checkflow/delete-funnel` (confirm flag).
- **P6.5** Step write abilities: `checkflow/add-step` (type, title, after
  step key), `checkflow/update-step` (partial patch of content, routing,
  conditions, skip conditions, form fields, offers, bumps, branches,
  variants), `checkflow/remove-step` (confirm), `checkflow/reorder-steps`
  (ordered keys, same validation as editor drag).
- **P6.6** Rule helpers so an agent does not hand-write JSON:
  `checkflow/set-step-conditions`, `checkflow/set-skip-conditions`,
  `checkflow/test-rules` against the current request. Document the rule
  shape inside the ability description.
- **P6.7** Commerce write abilities: bumps, offers, coupons, field rules,
  payment/shipping rules. One ability per object, partial patch.
- **P6.8** Settings abilities: `checkflow/get-settings`,
  `checkflow/update-settings` with an allow-list of safe keys; never return
  or accept secret fields through a read ability.
- **P6.9** Validation parity test: for each write ability, feed the same
  invalid input the admin handler rejects and assert the same rejection.
- **P6.10** Round-trip test: `add-step` → `update-step` → `set-step-conditions`
  → `reorder-steps` → `get-funnel`; assert the funnel renders and the harness
  save checks still pass.
- **P6.11** Permission matrix: administrator passes; shop manager passes only
  with `manage_woocommerce`; editor/subscriber fails; unauthenticated fails.
- **P6.12** Public exposure decision: set `show_in_rest` / MCP `public` only
  per ability and only for read abilities by default; write abilities require
  an explicit filter `checkflow_abilities_public_writes` to go public.
  Document the filter in `readme.txt`.
- **P6.13** Abilities Explorer check: every ability has a label, description,
  input schema, output schema, category, and a working example in the
  description. Test in Tools → Abilities Explorer.
- **P6.14** MCP smoke test with the MCP Adapter: list tools shows the
  Checkflow abilities; an agent can "add a step after checkout and skip it
  when cart total is under 50" using only the exposed tools.
- **P6.15** Replace the hand-rolled AI copy HTTP code with a path that uses
  the WordPress AI Client when available, keeping the existing custom
  endpoint as fallback. Keep the same admin response and error messages.
- **P6.16** `readme.txt` FAQ: "Can an AI assistant edit my funnels?" with
  setup steps (WordPress 6.9+, MCP Adapter, AI plugin, permission).
- **P6.17** New `docs/PLAN.md` section describing the ability surface and the
  decision not to add a second AI endpoint.

## P7 — Release checks (after each group, and at the end)

- **P7.1** `php -l` every changed PHP file.
- **P7.2** `node --check` every changed JS file; run `tests/flow-*.js`.
- **P7.3** Run the full harness against the Local site; fix every failure.
- **P7.4** `php bin/make-pot.php`; check only intended strings changed.
- **P7.5** Bump `CHECKFLOW_VERSION` in `checkflow.php`, add `readme.txt`
  changelog entry, append the numbered `docs/PLAN.md` section, and update the
  Stable tag.
- **P7.6** Re-read `git diff` for escaping, unslashing, translation comments,
  inline styles and logical CSS properties.

---

## Definition of done for the whole goal

1. Every class in P1 and P2 has a passing harness test for its normal path
   and its main failure path.
2. P3, P4 and P5 checklists have no open row.
3. The Abilities surface in P6 passes the permission matrix, validation
   parity and an MCP smoke test, so an agent can add, change and remove a
   funnel step through WordPress AI tools.
4. Version, changelog, `docs/PLAN.md` and `.pot` are in sync.

---

## Execution log

### 2026-12-20 — P0.4–P0.6, then P1.1–P1.3

- **P0.4** class and screen map written above. **P0.5** route table written
  above with no blank cell. **P0.6** `bin/run-tests.sh` now runs `php -l` (54
  files), `node --check` (5 files), the harness and `flow-*.js`, prints a
  `Summary:` line and exits non-zero on any failure.
- **P1.1** Schema (§80 in harness): missing-table repair at current version,
  upgrades from 1.0/1.1/1.2, idempotent activation, uninstall file check.
- **P1.2** Models/Repository (§81): fixed null-status insert failure,
  settings merge in `update_settings()`, unknown step settings kept and step
  id/variants kept on key rename; editor sends a hidden step id.
- **P1.3** Resolver (§82): draft/archived funnels hidden from visitors, still
  open in preview; entry step, key/page lookup, missing step, native
  overrides and priority tie-break tested.
- Gate after P1.3: 715 passed, 0 failed; flow 9/5/15/3; `php -l` 0 and
  `node --check` 0 failures. Version 0.10.119.

### 2026-12-20 — D6–D9 close-out (0.10.120)

- **D6:** `Checkflow_Privacy::recovery_phones()` now feeds export and erase,
  so empty-email recovery rows with a matching captured phone are exported
  and erased; tested with an account phone and with a phone taken from an
  email row.
- **D7:** Decision written in `docs/PLAN.md` §83 and commented in
  `uninstall.php`: order charge meta is kept, `_checkflow_step` post meta is
  removed. Harness §83 checks the file.
- **D8:** `manage_checkflow` removed from schema activation; one-time cleanup
  removes it from administrators and keeps `manage_woocommerce`; uninstall
  removes the cleanup option. Tested in §83.
- **D9:** Harness §83 saves settings with a `future_setting_*` key stored
  and asserts it survives.
- Gate: 730 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.120.

### 2026-12-20 — P1.4 Router (0.10.121)

- **P1.4** `Checkflow_Router` (§84 in harness): query vars, pretty rules,
  one-time rewrite flush per version (moved into the router), canonical
  redirect guard for `cf_funnel` and `cf_step`, 301 forward from override
  funnel cart and checkout steps with failure paths (no override, preview,
  POST, AJAX, cron), render decision for virtual steps and the native
  cart/checkout override (order POST stays on its page, step handoff
  renders), preview button and Store API checkout guard, and a plain request
  left alone.
- Gate: 762 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.121.

### 2026-12-21 — P1.5 Conditions (0.10.122)

- **P1.5** `Checkflow_Conditions` (§85 in harness): fixed the customer
  context object overwrite (D20), the rule tester nonce field (D21), builder
  `between` bounds (D22), malformed and combined rule groups (D23) and
  validation gaps (D24). Tests cover every source and operator, nested
  groups, depth guard, missing data, type coercion, invalid JSON, deleted
  segments and editor tester/runtime parity.
- Gate: 836 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.122.

### 2026-12-21 — P1.6 Capture (0.10.123)

- **P1.6** `Checkflow_Capture` (§86 in harness): fixed double unslash in
  prefill (D25) and session bucket recency on an updated step (D26). Tests
  cover sanitization caps and types, GET/POST carry-over, control parameter
  filtering, session storage and the 12-bucket limit, prefill sources and
  fallback, duplicate and missing values, XSS stripping, array joins, the
  40-row cap, `value_for()` and `string_for_token()`.
- Gate: 886 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.123.

### 2026-12-21 — P1.7 Forms (0.10.124)

- **P1.7** `Checkflow_Forms` (§87 in harness): fixed required checkbox and
  select controls (D27), GET handoff and explicit-target button source and
  route args (D28), added handoff tokens, nonces, honeypot, duplicate window,
  server validation and the error flash state (D29), and mapped server
  show_if sources to submitted field data (D30). Tests cover rendering,
  escaping, required markers, prefill and defaults, show_if visibility,
  button config and markup, valid handoff, branch email, capture, spam,
  duplicate and changed-data handoffs, nonce failure, required and type
  errors and the one-time error state.
- Gate: 943 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.124.

### 2026-12-21 — P1.4 Router follow-up (0.10.125)

- **P1.4 follow-up** `Checkflow_Router` (§84 extended): fixed D31 so a
  canonical redirect does not strip `cf_funnel=0` or `cf_step=0`. Added
  router tests for rewrite pattern matching, zero query vars, non-commerce
  and variant forwards, page-assigned override steps, admin/REST bypass,
  native cart takeover and cart update POSTs, native checkout self-redirect
  prevention, `wc-ajax` checkout POSTs and unknown step handoffs.
- Gate: 963 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.125.

### 2026-12-21 — P1.5 Conditions follow-up (0.10.126)

- **P1.5 follow-up** `Checkflow_Conditions` (§85 extended): fixed D32 so
  `empty` treats `false` and float `0.0` as empty, and D33 so validation
  rejects a rule with an operator or value but no source. Added tests for
  every static source value, list operators, operator edges, malformed
  nested groups, segment cycles, deleted segment operators, missing-source
  validation, oversized rule tester input and nested-group tester parity.
- Gate: 979 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.126.

### 2026-12-21 — P1.6 Capture follow-up (0.10.127)

- **P1.6 follow-up** `Checkflow_Capture` (§86 extended): fixed D34 so
  captured step buckets expire after two days (filter
  `checkflow_capture_ttl`), D35 so all plugin control parameters are
  skipped in `request_data()`, and D36 so malformed prefill rows are
  skipped without a PHP error. Added tests for expiry, timestamp trimming,
  legacy buckets, malformed prefill rows, control parameters, backslashes
  from query/POST/cookie, duplicate-target fallthrough, current-step empty
  override, selector shapes and token edge values.
- Gate: 1000 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.127.

### 2026-12-21 — P1.11 Auth (0.10.133)

- **P1.11** `Checkflow_Auth` (§91 in harness): fixed D48 so malformed auth
  inputs, provider filters and JWT claims are rejected or ignored without
  warnings, D49 so an OTP cannot verify or stay cached past its time limit,
  D50 so a failed SMS leaves no pending code, and D51 so password login sets
  the current user in the same request. Added tests for password login,
  phone OTP send, attempts, expiry, replay, phone and IP throttle limits,
  REST nonce and OTP callback, JWT verification, claims and account
  mapping, SSO filters, guest/optional/required modes, verified-phone gate
  and admin bypass, login screen rendering, redirects back and the REST
  verify endpoint.
- Gate: 1205 passed, 0 failed; flow 9/5/15/3; `php -l` clean. Version
  0.10.133.

### 2026-12-21 — P1.10 Variants (0.10.132)

- **P1.10** `Checkflow_Variants` (§90 in harness): fixed D45 so empty,
  non-scalar and unreadable schedule values return 0 without warnings, D46
  so malformed preview flag or variant query values are ignored, and D47 so
  a stored auto-stop winner is served immediately instead of being ignored
  for seven days and replaced by a later traffic swing. Added tests for
  sticky assignments across requests and weight changes, weight 0 and
  negative weights, weights not summing to 100, UTC schedule parsing and
  malformed schedules, expired and future assignments, closed variants,
  preview ignoring schedules without storing an assignment, auto-stop for
  new visitors, a closed winner schedule falling back to open variants and
  the stored winner staying authoritative after a traffic swing.
- Gate: 1104 passed, 0 failed; flow 9/5/15/3; `php -l` clean. Version
  0.10.132.

### 2026-12-21 — P1.9 Step types (0.10.131)

- **P1.9** `Checkflow_Step_Types` (§89 in harness): fixed D42 so malformed
  step type keys and labels are ignored without PHP warnings and a non-array
  filter return leaves the registry unchanged, D43 so a duplicate add-on key
  is refused and keeps the first type, and D44 so a throwing or non-scalar
  render callback falls back to empty content. Added tests for built-in and
  add-on registration, duplicate and invalid keys, filter additions and
  malformed filter return, render callback arguments and failures, shared
  resolver and next-step routing, conditions, variants and view analytics.
- Gate: 1071 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.131.

### 2026-12-21 — D37 options round-trip follow-up (0.10.130)

- **D37 follow-up** `Checkflow_Admin::form_field_row()` now joins array
  options with `, ` instead of newlines in the single-line options input, so
  saving the editor cannot merge adjacent choices. `Checkflow_Forms::options()`
  still parses both comma and newline lists with `Label|value` pairs or plain
  labels. The harness checks the exact rendered value and parse round-trip,
  and the live editor shows `Alpha|a, Beta|b`.
- Gate: 1047 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.130.

### 2026-12-21 — P1.8 Branches (0.10.129)

- **P1.8** `Checkflow_Branches` (§88 in harness): fixed D38 so malformed
  branch rows and `cf_from` arrays are ignored without PHP warnings or
  errors, D39 so an unsafe webhook scheme is skipped instead of blocking a
  later branch, and D40 so `fire()` defaults a missing webhook method to
  POST. Added tests for branch order and first match, step context, webhook
  POST and GET payloads/tokens/filter/action, email tokens/filter/fallback,
  preview/admin/AJAX suppression, invalid handoff paths, resend fallback and
  invalid recipients, limit clamps and the forget action guard/nonce.
- Gate: 1045 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.129.

### 2026-12-21 — Browser form handoff check (0.10.128)

- **Browser check** on live step `/checkflow/harness-forms-76616/lead/`:
  query prefill, POST handoff, GET handoff after an editor method switch,
  native required validation, tampered-nonce error state with kept values,
  one-time error flash and honeypot rejection all behaved as expected. Fixed
  D37 so the editor keeps array `Label|value` form options when a step is
  saved; restored the live step to POST with its original choices.
- Gate: 1002 passed, 0 failed; flow 9/5/15/3; `php -l` and `node --check`
  clean. Version 0.10.128.

### 2026-12-20 — P0 and the first static pass

- **P0.1** done: `http://test-84.local` returned HTTP 200.
- **P0.2** done: `bash bin/run-tests.sh http://test-84.local` → 621 passed,
  0 failed (PHP harness), 9 + 5 + 15 + 3 passed (flow checks), exit 0.
- **P0.3** done: no failure to fix.
- Static reads for P1.11, P1.22, P1.25, P4.1–P4.7, P4.9 were run.
- **Defects D1–D4 were fixed in 0.10.113** (see `docs/PLAN.md` §78).
  Harness checks were added for D1.

### 2026-12-20 — P3 close-out (keyboard, RTL, widths)

- **P3.4 keyboard drag paths** verified in the browser: rail Alt+↑/↓ keeps
  focus on the moved rail item; drag handle ↑/↓ moves the step and keeps
  focus; flow Alt+↑/↓ moves a step, refuses an order-breaking move with a
  message and keeps focus; Enter+Enter links and Delete unlinks with focus
  kept; the skip-choice dialog focuses its first button, Escape closes it
  and returns focus.
- **P3.8 RTL** checked on Funnels, Templates, Statistics, Settings, Health,
  the editor step view and the flow diagram at 1280 px with the plugin
  container in `dir=rtl`:
  no overflow or clipped labels; screenshots reviewed. The flow card labels
  were drawn outside their boxes until SVG direction was pinned to LTR.
- **P3.9 widths** checked at 360, 768 and 1440 px on all five screens plus
  the editor: Funnels and Statistics tables now scroll inside a wrapper,
  Statistics filters and step headers wrap. No horizontal page scroll or
  clipped control remains.
- **D14–D16 fixed in 0.10.118** (`docs/PLAN.md` §81).

### 2026-12-20 — UI/UX pass (browser on test-84.local)

- Screens checked: Funnels, Templates, Statistics, Settings, Health and the
  Main checkout editor (journey list, step settings, flow diagram, add step).
- Settings save round-trip works (Saved notice, no lost fields).
- Responsive: no horizontal overflow at 390 px on editor and settings.
- **D10–D13 were fixed in 0.10.114** (see `docs/PLAN.md` §79).

## Defect log

### Fixed

- **D1 `Checkflow_Privacy::erase()`** deleted the user meta `checkflow_otp`,
  which no code writes; the pending code is the transient
  `checkflow_otp_<md5(phone)>`. It also reported `items_removed = true` for
  every user account even when nothing was stored. Fixed in 0.10.113.
- **D2 `uninstall.php`** with `delete_data` on left the `checkflow_phone`,
  `checkflow_phone_verified` and legacy `checkflow_otp` user meta, and every
  Checkflow transient (pending OTP codes, request throttles, catalogue cache,
  PayPal token, reconcile locks). Fixed in 0.10.113.
- **D3 `Checkflow_Sms::send()`** wrote the full OTP message, code included, to
  the WooCommerce log for the `log` gateway. `log` is the default gateway, so a
  live store wrote every sign-in code to its log. Fixed in 0.10.113 (the code
  is masked outside `wp_get_environment_type() === 'local'`).
- **D4 `Checkflow_Auth::verify_otp()`** overwrote `billing_phone` on every
  phone sign-in, including a billing phone the customer entered at checkout.
  Fixed in 0.10.113 (set only when the customer has none).
- **D5 (P4.9) Secrets were printed back in the Settings HTML.**
  `screen_settings()` put `sms_api_key`, `sms_secret`, `jwt_secret` and
  `ai_api_key` into the input `value` attribute. Fixed in 0.10.115: the four
  fields render empty, show “Saved — leave empty to keep” when a value is
  stored, keep the stored value when posted empty, and have a “Remove the
  saved key” checkbox per secret. Harness section 79 covers the screen HTML,
  keep-on-empty, replace and remove.
- **D10 (P3.4) Unsaved-state badge ignored structural edits.** Adding a step,
  removing a step or row, duplicating a variant, adding a segment rule and
  dragging to reorder did not set the editor state to “Unsaved changes” and
  did not arm the leave-page warning. Fixed in 0.10.114 (the first script
  block sends `checkflow:dirty`; the journey workspace calls `markDirty()`).
- **D11 (P3.4/P4.6) Untranslated confirm.** Removing a step in the editor
  used the hardcoded English string “Remove this step?”. Fixed in 0.10.114
  with a translated `removeStep` key.
- **D12 (P3.1) Unlabeled variant fields.** Variant name, traffic-weight number
  and “More overrides (JSON)” had no programmatic label. Fixed in 0.10.114
  with `aria-label`.
- **D13 (P3.1) Icon-only remove buttons had no accessible name.** The bump,
  offer, field mapping, form field, prefill and branch remove buttons now
  include screen-reader text. Fixed in 0.10.114.
- **D14 (P3.8) Flow diagram text ran outside its boxes in RTL.** The SVG
  inherited right-to-left direction and drew card labels left of their
  anchor, outside the card box. Fixed in 0.10.118 with
  `.checkflow-flow svg { direction: ltr; }`, plus logical properties for the
  admin margins, borders and insets.
- **D15 (P3.4/P3.9) Tables and filters broke 360 px layouts.** The Funnels
  and Statistics tables widened the page and the Statistics filter row did
  not wrap. Fixed in 0.10.118 with `.checkflow-table-wrap` scrollers,
  wrapping filters, and a wrapping `.checkflow-step__head`.
- **D16 (P3.4) Keyboard gaps in drag actions.** No keyboard reorder in the
  flow diagram; focus fell to the page after a rail reorder, a flow link,
  Delete or a refused flow move; the focusable drag handle did nothing on
  keys. Fixed in 0.10.118.
- **D17 (P1.1) A missing table was not repaired at the current schema
  version.** `maybe_upgrade()` only looked at the stored version option.
  Fixed in 0.10.119 with `missing_tables()`.
- **D18 (P1.2) Funnel save failed without a status; repository writes lost
  unknown settings and step renames lost the step id, settings and variants.**
  Fixed in 0.10.119.
- **D19 (P1.3) Draft and archived funnels resolved by slug for visitors.**
  Fixed in 0.10.119; previewing managers can still open them.
- **D6 (P1.22 decision) Recovery rows are matched by email only.** Decided
  to match the captured phone too: recovery rows with an empty email are
  exported and erased when their phone matches the account phone or a phone
  on a row with that email. Fixed in 0.10.120; test in §83.
- **D7 (P4.7 decision) Order meta on uninstall.** Decision recorded in
  `docs/PLAN.md` §83: `_checkflow_step` post meta is deleted, order meta
  `_checkflow_offer_charge` and `_checkflow_offer_charges` is kept so past
  orders stay readable. Comment added in `uninstall.php`; §83 checks it.
- **D8 (P1.20/P1.22) Unused capability.** Decided to remove
  `manage_checkflow`; screens keep checking `manage_woocommerce`. Removed in
  0.10.120 and cleaned from the administrator role once; §83 tests it.
- **D9 (P1.24/P4.3) Settings save and unknown keys.** Confirmed by test in
  §83 (0.10.120): a stored `future_setting_*` key survives a settings save.
- **D20 (P1.5) Customer rules read a missing path.** `context()` overwrote
  the customer array with `WC()->customer`, so every `customer.*` source was
  null on a live store. Fixed in 0.10.122 with a separate `$wc_customer`
  variable; §85.
- **D21 (P1.5) The rule tester always reported an expired page.** The
  editor sends `nonce`, the handler read `_ajax_nonce`/`_wpnonce`. Fixed in
  0.10.122; §85.
- **D22 (P1.5) Builder `between` compared single characters.** A comma
  string was read as two characters. Fixed in 0.10.122 in the parser,
  comparator and classic checkout JS; §85.
- **D23 (P1.5) Malformed and combined rule sets.** Malformed shapes matched
  everyone and an `any` beside an `all` was ignored. Fixed in 0.10.122;
  §85.
- **D24 (P1.5) Rule validation gaps.** `validate()` now rejects non-list
  groups, scalar rules, unknown operators and a `between` rule without two
  values. Fixed in 0.10.122; §85.
- **D25 (P1.6) Prefill removed a literal backslash.** GET, POST and cookie
  values were unslashed twice and session values once. Fixed in 0.10.123;
  §86.
- **D26 (P1.6) A revisited step stayed in its old session bucket order.**
  Rules and prefill could read an older step answer for a shared field key.
  Fixed in 0.10.123; §86.
- **D27 (P1.7) Required checkbox and select did not enforce a choice.**
  Fixed in 0.10.124; §87.
- **D28 (P1.7) GET buttons and explicit-target buttons lost the source
  step, and GET forms on plain permalinks lost the route query args.**
  Fixed in 0.10.124; §87.
- **D29 (P1.7) Form handoffs had no nonce, spam, duplicate or server-side
  validation and no error state.** Fixed in 0.10.124; §87.
- **D30 (P1.7) Server show_if evaluation did not map field/data sources to
  submitted values.** Fixed in 0.10.124; §87.
- **D31 (P1.4 follow-up) Canonical redirect guard ignored a `0` funnel or
  step query var.** Fixed in 0.10.125; §84.
- **D32 (P1.5 follow-up) `empty` ignored `false` and float `0.0`.**
  Fixed in 0.10.126; §85.
- **D33 (P1.5 follow-up) Validation accepted a rule with no source.**
  Fixed in 0.10.126; §85.
- **D34 (P1.6 follow-up) Captured step buckets had no time expiry.**
  Fixed in 0.10.127; §86.
- **D35 (P1.6 follow-up) Plugin control parameters entered captured data.**
  Fixed in 0.10.127; §86.
- **D36 (P1.6 follow-up) Malformed prefill rows could raise a PHP error.**
  Fixed in 0.10.127; §86.
- **D37 (Browser form check) Editing a step could wipe array form options.**
  Fixed in 0.10.128; §91.
- **D38 (P1.8) Malformed branch fields and `cf_from` arrays could raise PHP
  errors.** Fixed in 0.10.129; §88.
- **D39 (P1.8) A branch with an unsafe webhook scheme blocked later
  branches.** Fixed in 0.10.129; §88.
- **D40 (P1.8) `fire()` read a missing webhook method key.** Fixed in
  0.10.129; §88.
- **D41 (D37 follow-up) Array form options were rendered with newlines in a
  single-line editor input, so saving could merge choices.** Fixed in
  0.10.130; §93.
- **D42 (P1.9) Malformed step type keys and labels could raise PHP errors,
  and a non-array types filter added a bogus type.** Fixed in 0.10.131; §89.
- **D43 (P1.9) A duplicate add-on step type key replaced the first type.**
  Fixed in 0.10.131; §89.
- **D44 (P1.9) A throwing or non-scalar step type render callback could break
  the step.** Fixed in 0.10.131; §89.
- **D45 (P1.10) An empty or non-scalar schedule value returned the current
  time or raised a PHP warning.** Fixed in 0.10.132; §90.
- **D46 (P1.10) Malformed preview query values could select a variant or
  raise a PHP warning.** Fixed in 0.10.132; §90.
- **D47 (P1.10) A stored auto-stop winner was ignored for seven days, so a
  later traffic swing could replace it.** Fixed in 0.10.132; §90.
- **D48 (P1.11) Malformed auth inputs, provider lists and JWT claims could
  raise PHP warnings or be accepted.** Fixed in 0.10.133; §91.
- **D49 (P1.11) An OTP could stay valid or cached past its time limit.**
  Fixed in 0.10.133; §91.
- **D50 (P1.11) A failed SMS left a pending OTP stored.** Fixed in 0.10.133;
  §91.
- **D51 (P1.11) Password login did not set the current user in the same
  request.** Fixed in 0.10.133; §91.

### Open

No open defects from the earlier audits.

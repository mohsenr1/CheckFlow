# Checkflow — design and roadmap

Checkflow turns WooCommerce's cart → checkout → thank-you flow into a designable,
measurable customer journey. This document is the architecture reference and the
build roadmap.

## 1. Product principles

1. **Never fight WooCommerce.** Orders, taxes, coupons, gateways, shipping and
   extensions keep running in WooCommerce. Checkflow controls *which page*, *in
   what order*, *with what content/rules*, and records what happened.
2. **Pages belong to the merchant.** Any step can point at any WordPress page
   built with any builder (Elementor, Divi, Bricks, Gutenberg, Oxygen, Beaver).
   When no page is assigned, Checkflow renders the step itself.
3. **Everything is a workflow node.** Steps, visibility conditions, bumps,
   offers, field rules, gateway rules and shipping rules all use one rule
   grammar and one editor mental model.
4. **Identity is pluggable.** Email is never required. Phone OTP, password,
   signed JWT and SSO/API verification are interchangeable providers.

## 2. Runtime architecture

```
Browser
  │
  ├── /checkflow/{funnel}/{step}/        (rewrite, virtual steps)
  ├── any page assigned to a step        ([checkflow_step] shortcode)
  └── native /cart/ and /checkout/       (302 into the funnel when override is on)

WordPress request
  │
  ├── Checkflow_Resolver   → which funnel + step is this request?
  │     ├─ query vars / pretty rewrite
  │     ├─ page → step assignment (post lookup)
  │     ├─ funnel cookie (7 days)
  │     └─ forces is_checkout() + checkout URL for funnel checkout steps
  │
  ├── Checkflow_Router     → renders virtual steps, redirects native pages
  ├── Checkflow_Steps      → shell, progress, gate, default commerce component
  ├── Checkflow_Variants   → sticky weighted A/B assignment
  ├── Checkflow_Auth       → login wall + providers (OTP / password / JWT / SSO)
  ├── Checkflow_Commerce   → order stamping, thank-you redirect, email policy
  ├── Checkflow_Bumps      → bump UI + cart synchronisation + price override
  ├── Checkflow_Fields     → conditional/required/hidden/custom checkout fields
  ├── Checkflow_Rules      → conditional payment gateways + shipping rates
  ├── Checkflow_Offers     → pre- and post-purchase accept/decline
  ├── Checkflow_Capture    → data passed between steps + field prefill
  ├── Checkflow_Forms      → step forms, buttons, data-passing navigation
  ├── Checkflow_Branches   → conditional redirects + outbound webhooks
  └── Checkflow_Events     → analytics events (views, orders, offers)
```

### Why the classic checkout is the override surface

The funnel checkout renders the WooCommerce checkout form (`[woocommerce_checkout]`)
inside the funnel shell. That means:

* every payment gateway, shipping method and checkout extension works unchanged;
* `woocommerce_is_checkout()` is forced true, so WooCommerce enqueues its
  checkout scripts and gateways print their own fields;
* `woocommerce_get_checkout_url()` is filtered to the funnel step;
* the funnel that replaces checkout keeps WooCommerce's own `/checkout/` URL:
  the native page renders the funnel checkout in place (GET only, so a non-JS
  POST still reaches WooCommerce), the funnel's own slug for that step forwards
  there with a 301, and unticking the switch restores the native page.
* Only one funnel can hold the checkout override. Saving it clears the flag on
  every other funnel, so "which funnel owns checkout" is never ambiguous.

The Checkout **Block** is a client-side React app and cannot be "wrapped" the
same way. Checkflow currently supports block checkout through server-side hooks
(payment/shipping conditions, bumps via the Store API update callback) and will
add a native block integration in phase 3.

## 3. Data model

`{prefix}checkflow_funnels`

| column | purpose |
| --- | --- |
| id, slug (unique), name | identity |
| status (`active`/`draft`/`archived`) | only active funnels resolve |
| priority | which funnel wins when several match |
| settings (JSON) | override flags, entry step, progress, auth config |

`{prefix}checkflow_steps`

| column | purpose |
| --- | --- |
| funnel_id, step_key (unique per funnel) | identity |
| type (`cart`, `checkout`, `thankyou`, `offer`, `login`, `custom`) | behaviour |
| page_id | 0 = plugin-rendered, otherwise the builder page |
| position | journey order |
| settings (JSON) | body, next_step, bumps, offers, field/payment/shipping rules, conditions, field_map, button, form_fields, prefill, branches, custom_css, custom_js |

`{prefix}checkflow_variants`

| column | purpose |
| --- | --- |
| step_id, label, weight | A/B split |
| settings (JSON) | recursive override of the step settings (body, bumps, rules…) |

`{prefix}checkflow_visitors` — `session_id` (first-party cookie, 32 hex),
`assignments` JSON `{step_id: variant_id}`, user id, funnel id, timestamps.

`{prefix}checkflow_events` — funnel/step/variant ids, session id, event name,
value, order id, ref, created_at.

Events: `view`, `checkout_started`, `order_created`, `offer_accepted`,
`offer_declined`, `offer_shown`, `bump_added` (reserved).

## 4. Journey resolution rules

1. `?cf_funnel=&cf_step=` (also the pretty rewrite target) wins.
2. A singular page that is assigned to a step resolves that step.
3. Otherwise the funnel cookie keeps context across steps and AJAX requests.
4. A funnel with `override_checkout` renders its checkout step on the native
   `/checkout/` URL (one funnel at a time); `override_cart` redirects the native
   cart page into its cart step.
5. `step.next_step` controls forward navigation; offers can override it with
   accept/decline targets. Without a target, order in the journey is used.

## 5. A/B testing

* Assignment is per step, weighted, random, and stored for the visitor session
  (`checkflow_visitors`) so the same person always sees the same variant.
* Admins can force a variant with `?cf_preview=1&cf_variant={id}` (capability
  checked), which also makes variant preview links in the stats screen work.
* A variant overrides step settings recursively: `{"body": "…"}` changes only
  the copy; `{"bumps": [...]}` changes only the offers; `{"field_rules": {...}}`
  changes only the form rules.
* Statistics compare each variant against the first variant (control) with a
  two-proportion z-test; the UI shows views, orders, CVR, uplift and confidence.

## 6. Login wall and identity

Funnel auth config: `mode` = `guest` | `optional` | `required`,
`providers[]`, `require_verified_phone`, `email_policy`.

| provider | flow | storage |
| --- | --- | --- |
| `phone_otp` | 4–8 digit code, hashed with `wp_hash_password`, 10 min TTL, 5 attempts, IP + phone throttling | user meta `checkflow_phone`, `checkflow_phone_verified` |
| `password` | native `wp_signon`; phone can be used as the login identifier | WordPress |
| `jwt` | HS256/384/512 with `hash_equals`, exp/nbf/iss/aud checks, subject claim maps to user id, email or phone | settings secret |
| `sso` | `checkflow_verify_sso` filter returns a `WP_User` | integrator |

`email_policy = discouraged` hides the email field and synthesizes
`{phone}@{guest_email_domain}` so WooCommerce remains happy while the customer
never types an email. SMS delivery is gateway-agnostic: a generic HTTP gateway
with `{{phone}}`, `{{message}}`, `{{code}}` tokens, or the `checkflow_sms_send`
filter for an SDK. In `local` environment with the log gateway, the code is
returned in the API response to make development testable.

## 7. Order bumps

1. Bumps are configured per checkout step (or variant), each with product,
   title, description, price override or discount %, and conditions.
2. Rendered inside the order-review table before the place-order button.
3. On change the checkout refreshes; the selected ids are synced into the cart
   as real line items with `checkflow_bump` meta, so tax, shipping, coupons and
   totals stay correct.
4. `woocommerce_before_calculate_totals` applies the configured unit price.
5. Block checkout: `checkflow` Store API update callback accepts
   `{action:"bump"|"bumps"}` payloads (client block UI is phase 3).

## 8. Offers (upsell / downsell / cross-sell)

* `offer` step type renders one or more offers before checkout (adds to cart).
* `thankyou` step offers add the product to the existing order
  (`$order->add_product`, totals recalculated, `_checkflow_offers_taken` guard).
* Accept/decline are nonce-protected GET actions resolved on
  `template_redirect`, recorded as analytics events, then redirect to
  `accept_step` / `decline_step`.
* `do_action('checkflow_charge_upsell', false, $order, $offer)` — a gateway
  integration can charge the extra amount; default is "add to order, charge
  separately/in person".

## 9. Step data, forms, buttons and branches

Any step can run without a WooCommerce component (`custom` and `landing` types).
`landing` renders the built-in form builder, or a single button.

* **Form builder** — `settings.form_fields[]` of
  `{name,label,type,required,placeholder,options}`. Rendered on a landing step
  and by `[checkflow_form]`, submitted to the next step with the configured
  method. Types: text, email, tel, number, date, url, textarea, select, radio,
  checkbox, hidden.
* **Buttons** — a step can pick an existing button on a builder page by CSS
  selector (`settings.button.selector`), or render its own
  (`settings.button.label`, `[checkflow_button]`). A picked button is
  intercepted: the fields in its form (or in `settings.button.scope`) are
  collected and sent to the next step as GET or POST
  (`settings.button.method`).
* **Prefill** — `settings.prefill[]` of
  `{source: query|post|cookie|session, key, target}`, where target is a CSS
  selector or a field name. Values are resolved server-side, sanitized and
  capped, then typed into the field by the browser; they are never printed as
  HTML. `session` reads what was submitted on any earlier step.
* **Branches** — `settings.branches[]` of
  `{label, rules, redirect_step, webhook_url, webhook_method, payload}`. When a
  shopper arrives on a step with `cf_from`, the first branch whose rules match
  fires: the webhook receives `{event, funnel, step, branch, data,
  submitted_at}` plus the `payload` override, and the shopper is redirected to
  `redirect_step`. Rules use the standard grammar with `data.<field>` sources;
  `{{data.field}}`, `{{step}}` and `{{funnel}}` tokens work in payload strings.
  Webhooks use `wp_safe_remote_*` (SSRF-safe, non-blocking); the `local`
  environment lifts the private-host restriction for development.
* **Per-step CSS/JS** — `settings.custom_css` (tags, `@import`,
  `expression(` and `javascript:` stripped) and `settings.custom_js` (only
  saved by users who may publish unfiltered HTML).

## 10. Conditions engine

Rule grammar:

```json
{ "all": [ { "source": "cart.subtotal", "operator": "gte", "value": 100 } ] }
{ "any": [ … ] }
{ "none": [ … ] }
```

Sources include cart (subtotal, total, count, products, categories, coupons),
customer (logged in, role, phone verified, order count, email domain), geo
(country, state, postcode, city), request (device, UTM source, referrer), time
(hour, weekday), step, and order. Operators: `is`, `is_not`, `in`, `not_in`,
`contains`, `not_contains`, `starts_with`, `ends_with`, `gt/gte/lt/lte`,
`between`, `exists`, `empty`. Add-ons extend sources with
`checkflow_condition_sources` and the context with `checkflow_condition_context`.

Applied to:

| target | hook | format |
| --- | --- | --- |
| step visibility | `Checkflow_Funnel::next_step()` + `Checkflow_Branches::maybe_skip_step()` | `settings.conditions` (show when all match) and `settings.skip_conditions` (hide when any matches) |
| order bumps | per bump | `bump.rules` |
| offers | per offer | `offer.rules` |
| payment gateways | `woocommerce_available_payment_gateways` | `[{"rules":…,"hide":["cod"],"allow":[]}]` |
| shipping rates | `woocommerce_package_rates` | same, rate ids `flat_rate:3` |
| checkout fields | `woocommerce_checkout_fields` + client JS | `{"hide":[],"require":[],"optional":[],"defaults":{},"custom":[],"conditional":[],"smart_country":1}` |

Every value captured from a step (`Checkflow_Capture` session buckets, plus the
current request) is merged into the rule context as `data.<field>`, so a rule on
the checkout can react to an answer given on any earlier step. Step conditions
are enforced in two places: normal navigation skips a step whose conditions do
not match (`Funnel::next_step()` walks the configured chain), and a direct link
to such a step is redirected forward (`Branches::maybe_skip_step()`, GET only,
capped by `cf_skip`).

Checkout fields can be hidden without losing data: `field_rules.defaults` (and
`smart_country`, which resolves to the store's only selling country) are applied
through `woocommerce_checkout_get_value` and `woocommerce_checkout_posted_data`,
and the customer location is seeded on checkout load so shipping and taxes match.
Conditional visibility is evaluated server-side and mirrored client-side; hidden
fields are disabled so they are not submitted.

### Flow builder

The funnel editor draws the journey as an SVG graph (`assets/js/flow.js`). It
reads the step cards that are already in the form and writes back into the same
inputs: dragging a node stores `{x,y}` per step index in `settings.flow_layout`,
dragging from a node's port sets that step's `next_step`, double-clicking an edge
clears it, and branch edges come from the step's branch rows (double-click
removes the branch). Nothing is persisted through a second endpoint, so saving
the funnel save exactly what the diagram shows.

Edges leave and enter the nearest side of each node — top/bottom when the target
sits on another row, a loop underneath the row for a link that points backwards —
so a link never runs through the cards between its ends. A dropped link redraws
the diagram immediately, and branch labels ride their own curve.

## 11. Admin UX

**Checkflow → Funnels** — list with journey preview, status, priority.
**Editor** — funnel identity + override switches, login wall/provider matrix, a
flow diagram of the journey, then step cards: title, type, page assignment,
content (with shortcode chips), next step, a Conditions panel with separate
“skip this step when” and “show this step only when” lists, and collapsible
sections for bumps, offers, A/B variants and field/payment/shipping/coupon
rules. Every condition is a sentence built from dropdowns — source, operator,
value — and step targets are dropdowns instead of keys. The step key auto-fills
from the title. Advanced JSON is still available for custom fields and
hand-written rule sets. The diagram shows each conditional step's rule and
draws the dashed bypass a skip rule creates.
**Invoice** — Settings → Invoice designs the `[checkflow_invoice]` / 
`[checkflow_invoice_button]` output (heading, accent, logo, SKU, footer, note).
**Statistics** — KPI cards, per-step tables, per-variant traffic bars, CVR,
uplift and confidence.
**Settings** — SMS gateway (log/HTTP) with header+body templates, JWT config,
guest email domain, retention, data deletion.

## 12. Extension points

`checkflow_sms_send`, `checkflow_auth_providers`, `checkflow_condition_sources`,
`checkflow_condition_context`, `checkflow_verify_sso`,
`checkflow_require_email_on_signup`, `checkflow_charge_upsell` (action),
`checkflow_step_webhook` (action), `checkflow_webhook_payload` (filter),
`checkflow_daily_maintenance` (action).

REST: `POST /checkflow/v1/auth/otp`, `/auth/verify`, `/auth/logout`,
`/events`, `GET /stats`, `/funnels` (all nonce-protected; admin routes require
`manage_woocommerce`).

## 13. Compatibility notes

* **HPOS** declared compatible; only order CRUD APIs are used.
* **WPML / multilingual**: WooCommerce resolves its pages from single options,
  so `includes/class-wpml.php` maps shop/cart/checkout/account IDs through
  `wpml_object_id` when WooCommerce Multilingual is not installed. That keeps
  `wc_get_checkout_url()` and the native-checkout override in the active
  language (Persian cart → `/fa/checkout/`). Step titles and bodies are
  registered with String Translation under the “Checkflow funnels” domain (a
  variant that inherits the step copy shares the step string), and
  `wpml-config.xml` exposes the recovery message options. Cart, checkout and
  progress styles use logical properties so the coupon row, coupon toggle and
  payment panel mirror correctly in RTL; the Persian shopper strings ship in
  `languages/checkflow-fa_IR.{po,mo}`.
* **WPML / multi-currency**: prices go through WooCommerce APIs; offer and bump
  price overrides are stored per funnel. When a currency switcher changes the
  active currency, fixed overrides are converted with
  `checkflow_convert_amount()` (filterable, wired to the common switchers); if
  no rate is known the override falls back to the catalogue price rather than
  charging a base-currency amount. Percentage discounts need no conversion.
* **Page builders**: shortcodes are the contract: `[checkflow_step]`,
  `[checkflow_progress]`, `[checkflow_login]`, `[checkflow_offers]`,
  `[checkflow_continue]`, `[checkflow_link]`.
* **Caching**: funnel pages use the visitor cookie and cart session, so
  `Checkflow_Steps::cache_headers()` sends `nocache_headers()` plus
  `Vary: Cookie` on every funnel render. A site that intentionally serves
  these pages from its own edge cache can disable the headers with
  `checkflow_send_cache_headers` and exclude `/checkflow/*` and gated pages
  from the cache instead; the Health screen warns when a page cache is active.
* **Blocks**: server-side rules work; a native block UI for bumps and step
  content is planned.

## 14. Security checklist

* Capability checks (`manage_woocommerce`) on every admin action and screen.
* Nonces on every form, offer action, and REST request; REST mutations reject
  foreign origins through cookie nonce verification.
* OTP: bcrypt storage, attempt cap, TTL, per-IP and per-phone throttling.
* JWT: fixed algorithm allowlist, constant-time compare, expiry required by
  default, issuer/audience optional checks, no `alg: none`.
* All SQL through `$wpdb->prepare`/`dbDelta`; all output escaped; all input
  sanitized; offer order access validated by order key or ownership.
* Rule JSON is validated on save and evaluated with bounded recursion depth.
* Captured step data is sanitized, capped (60 keys, 1 KB per value, depth 2)
  and used only to prefill fields; it never reaches SQL or unescaped HTML.
* Selectors are sanitized at save; custom CSS is stripped of tags, `@import`
  and executable values; custom JS requires `unfiltered_html`.
* Webhooks go through WordPress' safe HTTP API and only accept http(s).

## 15. Roadmap

**Phase 1 (this build)** — funnel engine, override routing, builder-friendly
steps, A/B variants, bumps, offers, conditional fields/gateways/shipping,
OTP/password/JWT/SSO gate, analytics and stats.

**Phase 2 (started, 0.2.0)** — funnel builder UX:

* Drag-and-drop step ordering (HTML5 drag, keyboard/mouse move buttons,
  live renumbering). Order on save is the submitted order, so no schema
  change.
* Inline A/B variant editor: weight slider with live traffic split and
  per-variant share, content override textarea, hide-default toggle,
  duplicate and preview actions. UI fields are merged into the existing
  `variants.settings` JSON (`body`, `hide_default`, plus advanced override
  JSON), so the data model is unchanged.
* Page-builder field mapping: per-step `settings.field_map[]` of
  `{source: CSS selector, target: WooCommerce field key}`. Runtime JS
  (`initFieldMap`) copies values on input/change, once at load and again
  on checkout submit. Events are delegated from `document` and a single
  `MutationObserver` syncs sources rendered after load (Elementor popups,
  AJAX forms), so no per-element listeners are stacked; the load-time
  pass also covers pre-rendered hidden popups. A sync that would not
  change the target value dispatches nothing. Targets are filterable with
  `checkflow_field_map_targets`. Since 0.4.1 the observer also watches
  `style`/`class`/`hidden` changes and a delegated `focusin` counts as a
  trigger, so a source that was prefilled while hidden (popup or modal)
  maps the moment it is revealed or focused, without a keystroke. Reveal
  records are queued and resolved once per task against the source elements
  already tracked, so a class change anywhere on the checkout costs one
  `contains` check per known source rather than a page scan. A reveal (and
  the submit pass) only fills a target that is empty or already holds the
  source's value, and a source that *is* the target is ignored, so the
  watcher can never overwrite the field it maps into; typing in the source
  still maps, because that is an explicit action. Verified against a real Elementor
  page: popup hidden at load, three open/close cycles, one target event per
  keystroke.

* Data-carrying steps (0.3.0): landing/form steps, picked builder buttons,
  GET/POST data passing, per-step prefill, branches with webhooks, and
  per-step CSS/JS. The checkout override moved to the native checkout slug
  and is exclusive to one funnel.
* Conditional journey (0.4.0): field table with hide/required/label/
  placeholder/default, smart single-country default, per-field conditions,
  row-based payment/shipping rules over `data.*`, enforced step conditions,
  and a drag-and-drop flow diagram.

Phase 2 is complete as of 0.5.3. The remaining items shipped in 0.5.x:
import/export with starter templates, abandoned-checkout recovery, SMS provider
presets and converted multi-currency overrides (0.5.0), conditional coupons,
per-variant scheduling, cache headers and step-content blocks (0.5.3). 0.5.4
fixed the diagram builder's link routing (nearest-side anchors, back links that
loop under their row, and an immediate redraw after a drop).

**Phase 3** — native Checkout Block integration (React bump UI and custom
fields through the Additional Fields API), server-side experiment auto-stop
(Bayesian winner detection), audience segments, revenue attribution by traffic
source (shipped in 0.6.0), apps for branches (CRM/email integrations), and a
public PHP API for add-ons to register step types and condition sources.

**Phase 4** — funnel templates marketplace, AI copy variants, post-purchase
one-click upsell charging per gateway, mobile app-less Apple/Google Pay
optimised layouts.

## 15a. 0.5.3 — phase 2 completion

**Conditional coupons.** A step carries `settings.coupon_rules`, one row per
condition plus a coupon code. `Checkflow_Coupons::maybe_apply()` runs on
`template_redirect` (priority 15, once the cart session is loaded), evaluates
each row with the standard rule grammar and calls
`WC()->cart->apply_coupon()` for the codes that match and are not already in
the cart. Coupons are never removed automatically: WooCommerce's restrictions,
usage limits and expiry remain the authority. Rows are stored flat, in the same
shape the editor renders, so repeated saves cannot duplicate them.

**Scheduled variants.** A variant's settings may hold `schedule_start` and
`schedule_end` (UTC datetimes, written from the editor's datetime-local inputs).
`Checkflow_Variants::is_scheduled_in()` gates both a stored assignment and the
weighted pick, so a closed variant takes no new visitors; preview links ignore
the window. When every variant is closed the step renders its default content.

**Cache headers.** `Checkflow_Steps::cache_headers()` runs on
`template_redirect` for any funnel request: `nocache_headers()` plus
`Vary: Cookie`, because the visitor cookie selects the variant, the gate and
the restored cart. Sites that intentionally run their own edge cache can turn
the headers off with the `checkflow_send_cache_headers` filter and exclude
funnel URLs instead.

**Step blocks.** `Checkflow_Blocks::register_blocks()` registers
`checkflow/step`, `checkflow/progress`, `checkflow/login`, `checkflow/offers`
and `checkflow/form` as dynamic blocks whose render callbacks run the existing
shortcodes. A step page can therefore be composed in the block editor without
duplicating any routing, gating or variant logic.

## 15b. 0.6.0 — phase 3: traffic-source attribution

First touch wins. `Checkflow_Attribution::capture()` runs on the first front-end
request and writes a 30-day `checkflow_source` cookie built from `utm_source`
(plus `utm_medium`) or the external referrer host; internal referrers and a
visit with no signal are `direct`. Every analytics event stores the source in
`events.source` (schema 1.3.0), including `order_created`, so attribution does
not depend on which request finally creates the order.

`Checkflow_Stats::sources()` groups visitors, orders, CVR and revenue per
source and the Statistics screen renders the table; `visitor.source` exposes
the same value to the rule builder so a campaign can change fields, gateways,
shipping, coupons or branches for the rest of the visit. Rows written before
0.6.0 keep an empty source and are reported as “Unknown” rather than being
folded into direct traffic.

## 15c. 0.7.0 — phase 4: builder UX (research, design, implementation)

### What the audit found

The builder exposed the condition engine's schema instead of the author's job.
Five problems accounted for most of the friction:

1. **Typing machine keys.** “When” was a free-text field with a datalist of
   source ids (`data.plan`, `cart.subtotal`). Authors had to know that an
   answer on step 1 is stored as `data.<field>`, and the field-condition hint
   named the bare checkout key (`billing_company`) even though rules read
   `data.billing_company`, so a correct-looking rule silently never matched.
2. **Only positive rules.** Step conditions meant “show when”, so the common
   mental model (“skip the upsell for free plans”) required inverting the
   operator and hoping. There was no way to read a rule as its author thinks.
3. **Rules were buried.** Step conditions lived inside a panel named “Fields,
   payment, shipping & step conditions”, below a 22-row field table, three
   other rule lists and an advanced JSON block.
4. **The diagram was decorative.** A conditional step showed “◆ 2”; the rule,
   and the bypass it creates, were invisible.
5. **Typing where a choice exists.** Next step, branch target, offer target,
   entry step, gateways and shipping rates were free-text inputs that accepted
   typos; step keys had to be invented; invoice/receipt copy had to be built
   by hand.

### Design decisions

* **One sentence per rule.** A row reads left to right:
  `If [source ▾] [operator ▾] [value ▾]`. Sources are grouped by where the
  answer comes from: each step's collected fields first (“Answers ·
  Survey”), then checkout fields, cart, customer, location, request, traffic,
  time, current step and order. The value control is a dropdown built from
  the selected source's own options (field options, countries, Yes/No) and
  falls back to text for free values, comma-separated for “is one of”.
  A summary line restates the rule in words and feeds the diagram.
* **Show and skip are siblings.** “Skip this step when…” is stored as
  `settings.skip_conditions` and evaluated before `conditions` in
  `Checkflow_Conditions::step_matches()`: any match removes the step; show
  rules keep the “all must match” semantics. Both accept `data.<field>` from
  any earlier step, so a field on any step can decide a later step. Field
  conditions stay field-local (“Show [field] when …”).
* **Pick, don't type.** Step targets are dropdowns of the funnel's steps,
  with a “(missing step)” marker for stale keys. Payment and shipping targets
  are multi-selects of the store's gateways and zone rates. The step key
  auto-slugs from the title until edited. Advanced JSON stays available for
  rule shapes the rows cannot express, and both editors remain disjoint on
  save.
* **The diagram shows the rules.** Conditional nodes carry the first rule as
  a badge (full rule on hover, and in the accessible name), and skip rules
  draw a dashed bypass from the step before to the step after, labelled with
  the rule.
* **Invoices are content, not code.** `[checkflow_invoice]` renders the order
  with the design configured under Settings → Invoice (heading, accent,
  logo, SKU, footer, note); `[checkflow_invoice_button]` adds the print /
  save-as-PDF action alone. Both work on any builder page and appear as
  one-click chips in the step content editor. Access requires the order key,
  the order's customer or a manager.

### Not done yet (next UX pass)

* Evaluate a rule against a real session from the editor (“test this rule”).
* Drag-to-connect on the diagram writing `skip_conditions` directly.
* Named, reusable rule sets shared across steps.
* Server-side PDF generation (print / save-as-PDF is the current path).

## 16. File map

```
checkflow.php                 bootstrap, constants, WooCommerce dependency
includes/helpers.php          settings/JSON/cookies/phone helpers
includes/class-settings.php   global options
includes/class-schema.php     tables, activation, demo seeder
includes/class-models.php     Funnel / Step / Variant
includes/class-repository.php persistence + hydration
includes/class-conditions.php rule engine and sources
includes/class-attribution.php first-touch traffic source
includes/class-variants.php   A/B assignment
includes/class-auth.php       gate + OTP/JWT/SSO/password
includes/class-sms.php        SMS gateway abstraction
includes/class-bumps.php      order bumps
includes/class-fields.php     conditional/custom checkout fields
includes/class-capture.php    step-to-step data, session memory, prefill
includes/class-forms.php      step forms, buttons, GET/POST navigation
includes/class-branches.php   branches, outbound webhooks, incoming data
includes/class-rules.php      payment/shipping conditions
includes/class-coupons.php    conditional coupon rules
includes/class-offers.php     upsell/downsell/cross-sell
includes/class-commerce.php   order stamping, redirects, email policy
includes/class-events.php     analytics writes + retention
includes/class-stats.php      KPIs, per-variant stats, z-test
includes/class-resolver.php   current funnel/step + WooCommerce conditionals
includes/class-steps.php      shell/content/progress/gate rendering
includes/class-invoice.php    printable invoice shortcodes
includes/class-router.php     rewrites + native page redirects
includes/class-shortcodes.php builder shortcodes
includes/class-rest.php       REST endpoints
includes/class-assets.php     front-end assets
includes/class-admin.php      screens + form handlers
includes/class-plugin.php     boot sequence
templates/                    shell, standalone page, progress, login
assets/                       front + admin CSS/JS (flow.js = diagram builder)
```

## 17. 0.5.0 — measurement, recovery and operations

### Reporting clock

`checkflow_events.created_at` is written with `gmdate()` and compared with
`gmdate()` in `Stats::since()` and `Events::cleanup()`. Earlier versions wrote
site-local time and compared it against UTC, which shifted every window by the
store's offset. `Schema::migrate_events_to_utc()` converts existing rows once,
guarded by the `checkflow_events_utc` option; new installs are already correct.
The events table gained `funnel_created (funnel_id, created_at)` and
`order_id` indexes, and reports are cached for 60 seconds under an epoch key
(`checkflow_stats_epoch`) so an admin reload burst cannot scan the table per
request.

### Fixed prices on multi-currency stores

Bump and offer overrides are authored in the store base currency.
`checkflow_convert_amount()` resolves the shopper's currency through
`checkflow_convert_amount`, WooCommerce Multilingual's
`wcml_raw_price_amount` or the Aelia switcher. When the active currency
differs and no conversion is known, the catalogue price is charged instead of
the base-currency override, and the health screen explains why. Discount
percentages need no conversion because they are relative.

### Abandoned checkout recovery

`{prefix}checkflow_recoveries` holds one row per visitor session: funnel/step,
billing name/email/phone as typed, a cart snapshot, total, status
(`open`/`reminded`/`resumed`/`converted`), attempts, channel and timestamps.
`Capture` runs when a checkout step renders and again from the checkout
AJAX (`woocommerce_checkout_update_order_review`), which is where contact
details first exist. `scan()` runs on the 15-minute
`checkflow_recovery_scan` event and messages carts idle past the configured
delay, up to the configured attempt count. The message carries
`?cf_resume={id}&t={token}`, where the token is an HMAC of the session id. The
resume handler validates it, refuses a link whose reminder was sent more than
seven days ago (`checkflow_resume_link_ttl`), restores the cart, re-sets the
visitor cookie so the A/B assignment is unchanged, and redirects to the
checkout step. Order processing marks the row
converted; a later abandonment for the same session reopens it. Recovery never
runs for carts whose shopper already ordered.

### Portability

`Checkflow_Portability::export_funnel()` returns a versioned document (funnel,
steps, variants, settings). Import always creates a **draft** funnel with a
unique slug, drops page ids that do not exist in the target store, keeps step
keys so `next_step` links stay valid, sanitizes CSS and only accepts custom JS
from a user allowed to publish unfiltered HTML, and clears
`override_checkout` so an import can never take checkout from the live funnel.
Three starter templates (single-product, phone-gated, checkout with upsell)
are built from the same document shape.

### Health screen and field-map debug

`Checkflow_Health::checks()` reports tables, rewrite version, override
ownership, assigned pages, block vs classic checkout, detected page cache,
multi-currency pricing, SMS configuration, analytics volume and recovery
state. `field_maps()` lists every configured mapping with a link to the step
carrying `?cf_debug=1`; the front-end overlay then shows each mapping's source
elements, current target value, last copied value and pass count.

### Checkout Block

`Checkflow_Blocks` enqueues `assets/js/checkflow-blocks.js` on block checkout
when bumps exist. It mounts into `wc.blocksCheckout.ExperimentalOrderMeta`
when that slot is exposed and calls `extensionCartUpdate` with the selected
bump ids; the PHP Store API callback and cart price filter remain the
contract, so the feature degrades to server-side behaviour on versions that
hide the slot.

### Privacy and translation

`Checkflow_Privacy` registers suggested policy text, an exporter and an eraser
(phone meta, visitor history, captured carts). `bin/make-pot.php` generates
`languages/checkflow.pot`; `checkflow.php` loads the textdomain explicitly for
installs that do not come from WordPress.org.

### Tests

`tests/harness.php` runs inside a real WordPress request through a temporary
token-gated mu-plugin (`bin/run-tests.sh`) because the CLI PHP build on this
machine has no mysqli. It covers the UTC clock and reporting windows, the
rule engine, currency-safe pricing, export/import round trips and templates,
recovery capture/reminder/erasure and the health check contract.

New files: `class-health.php`, `class-recovery.php`, `class-portability.php`,
`class-privacy.php`, `class-blocks.php`, `assets/js/checkflow-blocks.js`,
`bin/make-pot.php`, `bin/run-tests.sh`, `tests/harness.php`,
`languages/checkflow.pot`.

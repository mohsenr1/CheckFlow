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
  └── native /cart/ and /checkout/       (renders the funnel step in place when override is on)

WordPress request
  │
  ├── Checkflow_Resolver   → which funnel + step is this request?
  │     ├─ query vars / pretty rewrite
  │     ├─ page → step assignment (post lookup)
  │     ├─ funnel cookie (7 days)
  │     └─ forces is_checkout() + checkout URL for funnel checkout steps
  │
  ├── Checkflow_Router     → renders virtual steps, forwards overridden funnel URLs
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
  POST still reaches WooCommerce), links to that step point at the native URL,
  the funnel's own slug for the step forwards there with a 301, and unticking
  the switch restores the native page.
* Only one funnel can hold the checkout override, and only one can hold the
  cart override. Saving it clears the flag on every other funnel, so "which
  funnel owns checkout" and "which owns cart" are never ambiguous.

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
| settings (JSON) | recursive override of the step settings (body, bumps, rules…) and `page_id`, the variant's own builder page |

`{prefix}checkflow_visitors` — `session_id` (first-party cookie, 32 hex),
`assignments` JSON `{step_id: variant_id}`, user id, funnel id, timestamps.

`{prefix}checkflow_events` — funnel/step/variant ids, session id, event name,
value, currency, order id, ref, created_at.

Events: `view`, `checkout_started`, `order_created`, `offer_accepted`,
`offer_declined`, `offer_shown`, `bump_added` (reserved).

## 4. Journey resolution rules

1. `?cf_funnel=&cf_step=` (also the pretty rewrite target) wins.
2. A singular page that is assigned to a step resolves that step, either as
the step page or as a variant's page. Step pages win over variant pages.
3. Otherwise the funnel cookie keeps context across steps and AJAX requests.
4. A funnel with `override_checkout` renders its checkout step on the native
   `/checkout/` URL (one funnel at a time); `override_cart` renders its cart
   step on the native `/cart/` URL the same way (also one funnel at a time). The native URL serves the
   funnel step directly, links to that step point to the native URL, and the
   funnel's own slug for that step forwards to the native URL with a 301.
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
* A variant can pick its own builder page in `settings.page_id`. The visitor
  is sent to the page that designs the assigned variant (302, preserving
  preview/variant query args); the step page stays the fallback when the
  variant has no page or its page was deleted. A variant page resolves to its
  step and renders through `[checkflow_step]`.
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
* `do_action('checkflow_charge_upsell', $charge, $order, $offer)` — the offer’s
  “Charge the saved payment method after purchase” switch passes `true`. The
  bundled `Checkflow_Stripe_Charging` and `Checkflow_WooPayments_Charging`
  listeners charge a Stripe or WooPayments order off-session for the offer
  amount and record the result; any other gateway keeps the item on the order
  to be charged by the store, and can replace the listeners with its own. A
  declined charge rolls the item back.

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
guest email domain, retention, data deletion, template catalogue URL.

## 12. Extension points

`checkflow_sms_send`, `checkflow_auth_providers`, `checkflow_condition_sources`,
`checkflow_funnel_templates`, `checkflow_catalogue_ttl`,
`checkflow_condition_context`, `checkflow_step_types` (filter) and
`checkflow_register_step_type()` (function), `checkflow_verify_sso`,
`checkflow_require_email_on_signup`, `checkflow_charge_upsell` (action),
`checkflow_step_webhook` (action), `checkflow_webhook_payload` (filter),
`checkflow_daily_maintenance` (action), `checkflow_page_builder_url` (filter),
`checkflow_new_step_page_content` (filter).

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
  `[checkflow_continue]`, `[checkflow_link]`. A step page and each variant's
  own page can be built with any builder; the variant's page is used when it
  exists and the step page is the fallback.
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
* Captured step data is sanitized, capped (60 keys, 1 KB per value, depth 2),
  expires after two days (filter `checkflow_capture_ttl`) and is used only to
  prefill fields; it never reaches SQL or unescaped HTML.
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
  save-as-PDF action alone. 0.10.8 adds a server-generated PDF download
  beside the print action. Both work on any builder page and appear as
  one-click chips in the step content editor. Access requires the order key,
  the order's customer or a manager.

### Not done yet (next UX pass)

* Evaluate a rule against a real session from the editor (“test this rule”).
* ~~Drag-to-connect on the diagram writing `skip_conditions` directly~~ — shipped in 0.10.30 (§29).
* Named, reusable rule sets shared across steps.

## 16. File map

```
checkflow.php                 bootstrap, constants, WooCommerce dependency
includes/helpers.php          settings/JSON/cookies/phone helpers
includes/class-settings.php   global options
includes/class-schema.php     tables, activation, demo seeder
includes/class-models.php     Funnel / Step / Variant
includes/class-repository.php persistence + hydration
includes/class-conditions.php rule engine and sources
includes/class-segments.php   named rule sets reused by every rule set
includes/class-attribution.php first-touch traffic source
includes/class-variants.php   A/B assignment
includes/class-step-types.php step-type registry (add-on API)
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
includes/class-router.php     rewrites + in-place native page rendering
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
from a user allowed to publish unfiltered HTML, and clears `override_checkout`
and `override_cart` so an import can never take checkout or the cart from the
live funnel.
Three starter templates (single-product, phone-gated, checkout with upsell)
are built from the same document shape.

### Health screen and field-map debug

`Checkflow_Health::checks()` reports tables, rewrite version, checkout and cart
override ownership, assigned pages, block vs classic checkout, detected page cache,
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

`Checkflow_Fields::register_block_fields()` registers the fields this step
adds with `woocommerce_register_additional_checkout_field()` on
`woocommerce_init`, so the block renders them under Order information. The
step is read from the session or from the funnel that replaces checkout,
because registration runs before the request is resolved. A value saved by the
API is mirrored onto `_checkflow_<key>` on
`woocommerce_set_additional_field_value`, so the emails, the invoice and the
export read the same meta in both checkouts (§26).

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

## 18. 0.9.0 — phase 3: add-on step types and self-stopping tests

### Step types as a public API

`Checkflow_Step_Types` owns the seven built-in types and whatever an add-on
adds with `checkflow_register_step_type( $key, $args )` or the
`checkflow_step_types` filter. `$args` is `label` and `render` (a callback
receiving `$step, $funnel, $settings, $order`; without one the step is
content-only like a landing step). Only the built-in cart, checkout, thank-you,
offer and login types lead with a WooCommerce component, so `hide_default`
applies to those alone; an add-on type renders its own content.

The registry is read by the editor's type picker and lead sections, the
runtime renderer, the importer (a type whose add-on is missing imports as
`custom` instead of producing a step nothing can render) and the step-name
fallbacks. Routing, conditions, variants, branches and analytics are unchanged:
a registered type is a first-class journey node.

### Experiments that stop themselves

`Checkflow_Stats::probability_to_be_best()` compares two arms with a flat
Beta(1 + orders, 1 + views − orders) posterior and a normal approximation of
the difference. `Stats::variants()` reports views, orders, chance (the product
of its chances to beat each other arm, so the best number is the best overall
rather than only better than the control), `enough` and a `leader` only when
one variant is strictly ahead. `Stats::auto_stop()` returns that leader only
when every variant has `AUTOSTOP_VIEWS` (100) views and it reaches
`AUTOSTOP_CONFIDENCE` (95%).

The step switch “Send the rest of the traffic to the winning variant” stores
`settings.variant_autostop`. `Checkflow_Variants::for_step()` checks the
visitor's stored assignment first, so a shopper who already saw a variant
keeps it and the test cannot flip anyone mid-session. The winner is only
served to a visitor with no assignment yet, and is stored like any other
pick, so the visitors it is served to keep it when they return. The weighted
pick still runs when the winner's own schedule closed or the visitor's
assigned variant left its window; preview links still open any variant.

The Statistics screen reads the same report: `Stats::variant_report()` builds
it from the views and orders the screen already loaded, so every variant row
shows its chance to be best (a “Leading” pill only when one variant is
strictly ahead) and the step header says
whether auto-stop is serving a variant, waiting for a winner, or missing a
second variant. Because the screen and the runtime share that function, the
traffic a manager sees explained is the traffic shoppers actually got.

## 19. What is left from phases 2–4

### Phase 2 — complete

0.5.3 closed it (import/export, templates, recovery, SMS presets, currency
conversion, conditional coupons, scheduled variants, cache headers, blocks);
0.5.4 fixed diagram link routing.

### Phase 3 — complete

0.9.9 closed it: the plugin’s own checkout fields, and the conditional
rules that show them, are registered with the Checkout block through the
Additional Fields API, so they render and validate there under Order
information. Hiding or requiring WooCommerce’s own fields stays with the
classic checkout, because that API only adds fields (§26).

### Phase 4 — remaining

* A hosted funnel templates marketplace. The template library (0.10.0)
  ships the gallery, three more starters and the `checkflow_funnel_templates`
  filter a pack registers through; 0.10.1 adds the remote catalogue, where a
  configurable pack URL is fetched, validated and cached and its templates
  join the gallery; 0.10.107 adds the plugin-side Templates browser with
  search, category and source filters (§72); 0.10.111 adds the public
  catalogue pack, the pack-level category labels and the pack format
  documentation (§76). The hosted service itself is still to come.
* ~~AI copy variants~~ — shipped in 0.10.33 (§31), with the merchant bringing an OpenAI-compatible endpoint and key.
* One-click post-purchase charging for gateways other than Stripe,
  WooPayments, PayPal, Square and Mollie. 0.10.9 charges a Stripe order
  off-session against the card it was paid with, rolls a declined offer back
  off the order and shows the shopper a notice; 0.10.108 adds WooPayments with
  the same rollback, order notes and pending-charge sweep; 0.10.109 adds PayPal
  with the same flow; 0.10.110 adds Square and marks any gateway with no
  listener as unavailable with an order note instead of leaving the charge
  requested forever; 0.10.112 adds Mollie with the same flow. Other gateways
  still need their own `checkflow_charge_upsell` listener.
* ~~Apple/Google Pay optimised layouts~~ — shipped in 0.10.32 (§30).
* ~~Drag-to-connect on the diagram writing `skip_conditions` directly~~ — shipped in 0.10.30 (§29).
* ~~Server-side PDF generation~~ — shipped in 0.10.8; Persian and Arabic addresses print shaped and right-to-left since 0.10.9, and since 0.10.10 invisible marks are dropped (tFPDF measured them 65535 units wide, which pushed a line off the page), unprintable glyphs print as `?` and are logged, and pre-shaped input is shaped again.

Shipped from this list: one-click Stripe charging and Persian/Arabic invoice PDFs in 0.10.9, server-side invoice PDFs in 0.10.8, add-on step types and self-stopping experiments
in 0.9.0, audience segments in 0.9.4, branch email destinations and the
editor rule tester in 0.9.5, store-wide audience segments in 0.9.6, the segment blast radius in 0.9.7, the segment review in 0.9.8, the custom
and conditional checkout fields in the Checkout block in 0.9.9, the template library in 0.10.0, the remote template catalogue in 0.10.1, the template marketplace browser in 0.10.107 (§72), WooPayments one-click charging in 0.10.108 (§73), and the public catalogue pack and pack format in 0.10.111 (§76).

Branch email destinations and the editor rule tester were re-verified after
the interrupted turn: `php -l` is clean on the touched PHP files,
`node --check` is clean on `admin.js`, the regression harness reports
145 passed and 0 failed, and `languages/checkflow.pot` was regenerated
with 754 strings. No code changes were needed.

## 20. 0.9.1 — diagram card layout

A card can now be taller than the base 88px. A step that carries both a
show/skip rule and a hook needs a line for the rule and one line per hook
(`nodeLine`, 18px): the hook lines start at y=80 under the rule instead of
the first one sitting at y=78 against the rounded bottom corner, and the
card grows until the last line keeps the base card's 26px baseline-to-bottom
space (106px with one hook, 124px with two). Every hook is printed now; the
`+N` count is gone, and the node's `<title>` and accessible name still list
them all for the pointer and the screen reader.

A hook without a rule, or a rule without a hook, still fits the base card.
Auto-placed rows use the tallest card's height, so a grown card cannot reach
into the row below.

Height is per node (`nodeHeight()`), and edges, ports, branch links, the
cross-row test and the canvas bounds all read it, so a grown card keeps its
arrowheads and dots on the right sides.

A back link (one that points left along a row) now starts at the port dot
on the right edge rather than the middle of the bottom edge: it leaves the
dot horizontally, dives to the loop floor and runs under the row to the
target's bottom edge, so the dot and the loop are visibly one connection.

## 21. 0.9.4 — phase 3: audience segments

A segment is a named rule set stored once for the store in
`checkflow_settings['segments']` (`id`, `name`, `rules`) and written in the
same grammar a step’s conditions, an offer, a bump, a coupon rule or a
branch already uses. It is store-wide rather than per funnel because the
same audience is tested from any journey: a per-funnel copy made merchants
recreate “VIP customers” in every funnel, the copies could drift apart
without anyone noticing, and an editor could only offer the segments of the
funnel being edited.
`Checkflow_Segments::all()` normalizes the list (ids are sanitized, the
first copy of an id wins, a missing name falls back to the id) and
`rules()` turns it into the `id => rules` map the condition context
carries.

A rule whose source is `segment.<id>` is resolved by
`Checkflow_Conditions::evaluate_rule()`: the segment’s rules are evaluated
with the same context an inline rule would get, `is_not` inverts the result,
and a segment that no longer exists matches no one, so deleting one cannot
quietly include everyone. A segment may name another segment; a cycle stops
at `Checkflow_Conditions::MAX_DEPTH` and evaluates false.

The editor shows the segments once in Settings → Audience segments and
offers them in every funnel’s rule picker as “Audience segments · Name”, so
one
definition drives step conditions, skip rules, coupon rules, offers, bumps
and branches. A new segment is added to the pickers as it is created, a
rename keeps its id so the rules that name it keep resolving, and a rule
that names a removed segment is kept and labelled rather than dropped.

The row editor only shows flat `all` rules, so each segment carries its own
advanced JSON box for grouped rules (`any`/`none`, a hand-written `all`);
`Checkflow_Admin::parse_segments()` merges the two halves with duplicates
removed, the way the step JSON box already does, and reports invalid JSON
instead of silently emptying the segment.

A funnel saved before this version keeps its old copy in
`settings.segments`; `Checkflow_Segments::maybe_migrate()` imports it into
the store-wide list once (gated by `checkflow_segments_migrated`). A
segment that only lived on a funnel is imported under the same id, so its
rules keep resolving. An identical copy is dropped. A funnel copy that
collides with a *different* store-wide definition is imported as `<id>-2`
(then `-3`, …) and that funnel’s rules are repointed through
`Checkflow_Segments::repoint()`, because replacing the definition would
silently change what the other funnels match, and dropping the copy would
silently change this one. The legacy copy is not read again and disappears
the next time the funnel is saved.

## 22. 0.9.5 — phase 3: branch email and the editor rule tester

A branch can now reach an inbox as well as a webhook. `branch()` stores
`notify_email`, `notify_subject` and `notify_body`; the address goes
through `sanitize_email()`, so a typo is dropped instead of silently kept,
and a branch that has only an email is no longer skipped.
`Checkflow_Branches::fire()` sends the email first and then the webhook,
and returns true when either was dispatched. `Checkflow_Branches::notify()`
fills `{{step}}`, `{{funnel}}` and `{{data.key}}` from the same
`replace_tokens()` the webhook payload uses (so both destinations read the
same tokens), falls back to a plain-text `summary()` of the submission when
the body is empty, runs the `checkflow_branch_email` filter and
`checkflow_step_email` action, and hands the message to `wp_mail()`.
Nothing is sent in the preview; a branch only runs on the storefront.

“Test show rules” and “Test skip rules” in a step’s Conditions evaluate
the rules in the editor against the request the manager is looking at,
before the funnel is saved. `Checkflow_Admin::test_rule()` is a `wp_ajax_`
action that requires `manage_woocommerce` and the `checkflow_test_rule`
nonce, validates the posted JSON with `Checkflow_Conditions::validate()`
and answers `matched`. The JS builds the same `{all:[…]}` rule set the save
would, so the answer comes from the runtime’s own
`Checkflow_Conditions::evaluate()`. The answer appears next to the button
in an `aria-live` span, and nothing is saved.

Verification of this work: `php -l` is clean on the touched PHP files,
`node --check` is clean on `admin.js`, the regression harness reports
145 passed and 0 failed, and `languages/checkflow.pot` was regenerated
with 754 strings.

## 23. 0.9.6 — phase 3: audience segments are store-wide

Segments moved from `funnel.settings.segments` to
`checkflow_settings['segments']`, so one definition is reused by every
funnel from a single editor on the Settings screen instead of being
recreated per funnel. `Checkflow_Segments::merge()` imports segments from a
funnel export (or a copied funnel): a free id is added, an identical copy
is dropped, and a colliding id with different rules becomes `<id>-2` with
the rules that came with it repointed by `repoint()`, so no rule silently
changes meaning. A funnel export (format 2) carries the store-wide segments
it may reference, and the import merges them the same way; a format 1
export is still read and its legacy `funnel.settings.segments` are merged
instead.

A store-wide segment still resolves only through the condition context, so
step conditions, skip rules, coupon rules, offers, bumps and branches keep
sharing it, and a deleted segment still matches no one (`is_not` inverts
that). The runtime, the AJAX rule tester and the storefront all read the
same global map, so the editor no longer needs the funnel to offer a
segment.

## 24. 0.9.7 — phase 3: the segment blast radius

`Checkflow_Segments::usage()` scans every funnel’s steps and variants for a
rule whose source is `segment.<id>` — step conditions, skip rules, coupon
rules, field visibility rules, offers, bumps and branches — and every
segment’s own rules, so a segment that names another segment is listed too.
`usage_for()` returns the readable references for one segment (`Funnel ·
Step`, plus the variant and the offer/bump/branch label), de-duplicated.

The Settings screen renders them under each segment and repeats the list in
the remove button’s confirmation, so the editor shows what would stop
matching before the funnel is saved instead of after. Renaming keeps the
id, so the list does not change and nothing is repointed; only deleting a
segment changes what a rule matches. The scan runs once per request (the
`usage()` static cache) and reads the same `Checkflow_Repository::all()`
the editor already loads.

## 25. 0.9.8 — review: fewer moving parts

The editor used to push a new segment into every open rule picker as its
name was typed. That only ever worked within one page, and the segment
editor now lives on Settings while the pickers live in a funnel editor, so
the sync could not run: `sourceSelects()`, `segmentGroup()`,
`segmentText()`, `segmentOption()`, `addSegmentOption()` and
`removeSegmentOption()` are gone, and the picker is rendered by PHP with
the current segments. Typing a name still refreshes the `segment.<id>`
label on the card.

`Checkflow_Admin::parse_segments()` now calls the same
`parse_condition_list()` a step’s conditions use — with the segment named
in the invalid-JSON message — so the row/JSON merge and de-duplication
live in one place instead of a copy.
`Checkflow_Segments::merge()` compares the name and rules arrays directly
instead of hashing them, so the definition the store holds and the one in
the file are compared as they are.

Kept deliberately: segments stay store-wide (an audience is a property of
the shop, and the condition context is already shop-wide), and each
segment keeps its advanced JSON box because the rows can only express
`all`: `any` (a VIP **or** a big spender) and `none` (everyone except)
have no row, so dropping the box would make a segment unable to say what
a step’s conditions can.

## 26. 0.9.9 — phase 3: fields in the Checkout block

The fields this plugin adds were classic-only: `filter_fields()` adds them
to the billing group, and the block checkout never reads that array. They
are now also registered with `woocommerce_register_additional_checkout_field()`
on `woocommerce_init`, so `Checkflow_Fields::block_fields()` maps each row
to the API shape: id `checkflow/<key>` (the `checkflow_` prefix is kept in
the field key, so the order meta and the condition sources do not move),
location `order` (the field is stored on the order, not the customer’s saved
address, which matches the classic meta), type `text`/`select`/`checkbox`
with `textarea`, `number`, `tel`, `email` and `date` folding into `text`,
the select’s options and placeholder, and the required flag. The API has no
hidden-by-default field, so the step comes from the session or from the
funnel that replaces checkout, because registration runs before the URL is
resolved.

The same row can now be named by “show this field when”: the picker lists
the step’s added fields after WooCommerce’s own, `parse_field_rules()`
accepts those keys (and normalizes a bare key to `checkflow_<key>`), and
both checkouts evaluate the rule. The classic JavaScript resolves a geo source
from the shipping fields when the cart needs shipping (falling back to billing
for an empty field), hides the row and disables its inputs, and the server
evaluates the posted address; the block gets a JSON Schema: a single
condition on `geo.country`, `geo.state`, `geo.postcode` or `geo.city`
reads the address the order is placed with, the same address the server
context reads: the shipping address when `cart.needs_shipping` is true,
the billing address otherwise, and the billing address while a shipping
field is still empty (the shopper ships to the same address). A field in
Order information renders before the address exists, so the block carries
no `customer.address`, and the schema branches on `cart.needs_shipping`
instead; one on `data.<key>` becomes
`checkout.additional_fields.<field-id>`, and the cart is carried too:
`cart.items_count` becomes `cart.items_count` and `cart.total` becomes
`cart.totals.total_price` in minor units (`cart.total` is written in the
base currency, `cart.totals.total_price` in the shopper’s, and the threshold
is converted and rounded like the Store API does). Hiding inverts the
operator (`is`/`is_not`, `in`/`not_in`, `gt`/`lte`, `gte`/`lt`, `lt`/`gte`,
`lte`/`gt`) so the block gets one plain schema instead of a top-level
`not`. A grouped rule set, `between` (which has no inverse), or a source
the schema does not carry (customer, segment, time) leaves the field in
place and never required: the Additional Fields API has no validator for
it, and it skips an empty value even when a field is required, so such a
rule cannot be enforced on the server.

`mirror_block_value()` copies the API’s saved value onto
`_checkflow_<key>` on the order, so the emails, invoice, admin screens and
exports keep reading one meta key. Hiding or requiring WooCommerce’s own
fields is untouched: the API can only add fields, so those rules keep
their classic-only note.

## 27. 0.10.0 — phase 4: the template library

Phase 4 starts with the first item on §19's list: templates beyond the three
checkout starters. The template library lists every starter as a card (label,
description, step chain and a “Use this template” button) above the JSON/file
import, so a template creates a draft funnel without the merchant picking a
funnel name or building steps by hand.

`Checkflow_Portability::templates()` now ends with
`apply_filters( 'checkflow_funnel_templates', $templates )`: a template pack
(a marketplace source, an add-on or a site's own code) returns the same map
of id → `label`, `description`, `funnel` and `steps`, and
`create_from_template()` resolves the filtered map before importing. The
gallery and the import handler both read that one function, so a template
appears and imports from the same list. A malformed entry returns the same
`checkflow_template` error as an unknown id instead of a PHP warning.

Three starters join the three checkout templates:

* **Lead-capture landing page** — a landing step with an email field, then a
  confirmation; no cart or checkout.
* **Webinar registration** — name and email on a landing step, then the
  confirmation.
* **Waitlist** — email and a multiple-choice question, then the confirmation.

They use only the plugin's own landing forms and thank-you steps, so a store
that sells nothing (or sells elsewhere) can still run a funnel, and a checkout
template is not the only starting point. The remote marketplace catalogue
followed in 0.10.1 (§28); a pack's templates import through `import_funnel()`.

The harness proves the library shape (every template has a label, description,
funnel and keyed/typed steps), that lead-capture imports a landing step with
an email field and a thank-you step, and that the filter can add a template
that then imports.

## 28. 0.10.1 — phase 4: the remote catalogue

The Funnels gallery can now read a template pack from a URL set under
Checkflow → Settings → Template catalogue. The pack is one JSON document:

```json
{
  "format": 1,
  "templates": {
    "remote-lead": {
      "label": "Remote lead",
      "description": "A starter served by a catalogue.",
      "funnel": { "name": "Remote lead", "slug": "remote-lead", "settings": {} },
      "steps": [
        { "key": "landing", "type": "landing", "title": "Landing", "settings": {} }
      ]
    }
  }
}
```

`Checkflow_Portability::templates()` merges the pack after its bundled and
filtered map, so an id that already exists keeps the existing template and a
remote pack cannot shadow a starter or an add-on. Every entry is checked for a
string label and description, a non-empty funnel, and unique lower-case step
keys with a type; malformed entries are skipped rather than shown or imported.
Labels are sanitized, and the import path sanitizes settings as before.

A successful fetch is cached in a transient for 12 hours (filter
`checkflow_catalogue_ttl` changes that), while a failed or invalid pack is
cached empty for 15 minutes so a broken URL does not delay every Funnels load.
Changing the URL clears the old and new caches. The settings field only accepts
HTTP(S) URLs; an empty value turns the catalogue off. Catalogue cards carry a
“Catalogue” badge, and `create_from_template()` imports them through the same
draft-funnel path as the bundled starters.

The harness mocks the HTTP request and proves that a valid pack joins the
gallery, a malformed entry is skipped, a bundled id wins, the result is cached
between reads, a catalogue template imports as a draft, an invalid pack leaves
the library intact, its failure is cached, and an empty URL turns the
catalogue off.

## 29. 0.10.30 — phase 4: links that skip a step

The last editor item on §15's list. A link dropped on a step further down the
journey used to overwrite the source step's `next_step` and leave every step
between unreachable, with nothing on screen to say so. The drop now asks what
the merchant means, and one answer writes `skip_conditions` from the diagram.

The steps between the two ends are found by walking the chain the runtime
walks: `next_step` when it is set, the next step in the list when it is not,
stopping at the drop target. A target that the chain never reaches is a plain
re-link, so the old behaviour stays for it.

When steps sit in between, the drop opens a small dialog on the canvas:

* **Make it the next step** — the old behaviour, now a deliberate choice: the
  source's `next_step` becomes the target, and the steps it jumps over are
  bypassed.
* **Skip “X” when a rule matches** — X is the first step the link would bypass.
  Its Conditions section opens, a new skip row is added, the card is scrolled
  into view and highlighted, and the cursor lands on the new row's source
  picker. The rule is the merchant's to write; the diagram only writes the
  hook it already knew how to draw.

The dialog is a `role="dialog"` box inside the canvas, positioned at the drop
point, with the first answer focused. Escape or a click outside closes it.
`render()` closes it too, so a redraw never leaves a stale menu on the diagram.
Its strings are localized with the rest of the diagram's copy, and the help
text above the canvas names both answers.

0.10.31 gives the keyboard path the same choice. Pressing Enter on a step and
Enter on a later one used to call `setNext()` straight away, so a keyboard user
could still orphan the steps between. The keyboard link now runs the same
`chainBetween()` test and opens the same dialog, placed at the target step and
with the first answer focused; Escape puts focus back on the target step, and
“Make it the next step” returns focus there after the redraw. A target with
nothing in between still links at once, so the quick path stays quick.

## 30. 0.10.32 — phase 4: Apple Pay / Google Pay layouts

Wallet buttons are drawn by the payment plugin, in whatever place it hooks and
at whatever width it picks. On a phone that often put Apple Pay or Google Pay
low in the payment box, in a row that squeezed a long label. The funnel
checkout now moves the first wallet block to the top of the step.

`Checkflow_Assets` still owns the front-end script; `initExpressLayout()` in
`assets/js/checkflow.js` runs only when `CheckflowData.isCheckout` is true, so
cart, landing and custom steps are untouched. It looks for the containers the
gateways use — Stripe's payment-request and express-checkout elements,
WooPayments' express wrapper, PayPal Payments' button container and Amazon
Pay (`#pay_with_amazon`) — and adopts the first one that has children.

The block moves into `.checkflow-express`, inserted before the checkout form,
with an “Express checkout” heading above it and “Or enter your details below.”
under it. The gateway's element itself is moved, not copied, so its button,
its iframe and its handlers stay the same; only the place changes. The heading
and the note are translated, and the gateway's own “OR” divider is hidden
because the note says the same thing.

CSS gives the block one column, `min-width: 0` and `max-width: 100%` so nothing
spills off a phone, a 44px minimum touch target on any button inside it (48px
under 600px), and a 12px gap (10px on a phone). Iframes are capped at the
column width.

WooCommerce rebuilds the payment box after every checkout update, which can
bring a second wallet block. A `MutationObserver` on the checkout runs the same
adoption again; the fresh block replaces the one in the slot, because the fresh
one carries the current totals. An empty container is left alone, so the
heading never appears above nothing.

A store whose gateway misbehaves with the moved block can put it back
(0.10.46): `checkflow_express_layout` filters the value `Checkflow_Assets`
passes to the script as `CheckflowData.express`, and `initExpressLayout()`
returns before it looks for a block when that value is false. The block then
stays where the gateway put it, with no heading and no observer. Use
`add_filter( 'checkflow_express_layout', '__return_false' );`.

## 31. 0.10.33 — phase 4: AI copy variants

The merchant brings the model. `Checkflow_Copy` posts to an OpenAI-compatible
chat-completions endpoint set under Checkflow → Settings → AI copy (endpoint,
model, key), so the plugin needs no vendor account and no key of its own. An
empty endpoint or key turns the feature off, and the editor button stays
disabled with a line that says where to set it up.

The request is one system message plus a user message built from the step's
title, type and current copy: keep the facts, change the wording, 15–60 words,
plain text, `N` versions, JSON array only. `checkflow_ai_prompt`,
`checkflow_ai_payload` and `checkflow_ai_answer` let an add-on change the
prompt, the request body or how the answer is read.

The answer is accepted as a JSON array, a fenced JSON array, an array of
objects with `body`/`text`/`copy`/`content`, or a plain numbered or bulleted
list, because a model that ignores the format should not cost the request. At
most three versions come back, each stripped of tags, whitespace-collapsed and
cut to 1200 characters.

Failures are answers, not fatals: a missing key, empty input, an unreachable
endpoint, an HTTP error (with the service's own message when it gives one) and
unreadable copy each return a `WP_Error` whose message the editor shows next to
the button. The key travels as a bearer token and is never printed back.

The editor sends the copy that is on screen, so unsaved edits are the input.
Each returned version becomes a variant row through the same `add variant`
path the mouse uses, named “AI variant N”, and the normal save keeps it. The
harness mocks the HTTP request and proves the request shape, the bearer token,
the model, all three answer shapes, the three-version cap, the HTTP error, the
unreachable endpoint, the empty input and the missing key.

## 32. 0.10.34 — a flow diagram that says what it means

The old diagram drew the step list, in list order, and left every rule of the
drawing to the reader: which arrow was real, which only followed the list, why
a box sat where it did, and whether a shopper ever reached it. It could not be
read without knowing the runtime.

Four changes make it a map of the journey.

* **It follows the journey.** `readModel()` starts at the entry step (the
  funnel's `entry_step`, else the first step) and walks `next_step`, falling
  back to the list, exactly as `Checkflow_Funnel::next_step()` does. Boxes are
  numbered and placed in that order, and the start box carries a “Start” mark.
* **Each box says its route.** The second line reads “Next: Thank you” for a
  set next step, “Next in list: …” when the list decides, “End of the journey”
  at the end, and “Next: missing step “x”” when the key no longer exists. So
  the sentence and the line agree, and the old `type · key` line (developer
  data) is gone. A rule line shows the first rule and “+N” for the rest; a
  branch line counts branches.
* **Unreached steps are named, not hidden.** A step the walk never visits is
  drawn apart with a dashed amber outline, its route line says “Not reached
  from the start step.”, its outgoing line is not drawn (it never runs), and
  a line under the diagram names it. A link that points at a missing step is
  named there too.
* **The key and the summary.** Above the canvas, a line counts steps, rules,
  branches and skip rules, and a legend defines every line: solid = the step
  you set, dotted = the next step in the list, amber dashed = a step a rule
  can skip, purple dashed = a branch. The badge and the legend use the same
  colours, and the old hooks-per-line card text is gone (the branch label and
  its hook line already say it).

The mouse, the keyboard and the drop choice work as before; the entry marker
is read-only. A link that points back to an earlier step is drawn below the
row with “Back to …” under it (0.10.35): the curve alone could be read in the
wrong direction, or as a link with no relation behind it.

A step with an empty “Then go to” carries a notice in its panel (0.10.37):
`routing_state()` says in the journey list that the order decides, and the
step card adds the sentence a shopper cares about — the name of the step it
falls through to, and, for a thank-you page, that most funnels end there.
`syncPanel()` refreshes it when the select or the step type changes, so the
notice is right before a save, not only after it. The submit handler asks
once more (0.10.42): it collects every step whose route is `auto` and shows a
confirm that names them, with a separate sentence when the step is a
tankyou. Cancel stops the save and opens the first such step, where the
notice and the badge are. The paragraph that used to
sit under the routing box said the same thing, so it is gone (0.10.38) and
the notice is the one place that explains the list-order route.

## 33. 0.10.40 — a journey can end before the last step

An empty “next step” meant “follow the list”, so a thank-you page in the middle
of a funnel always sent the shopper on. The only way to end a journey was to
be last, which forced authors to reorder steps around the routing.

`Checkflow_Funnel::END_ROUTE` (`'end-here'`) is a stored `next_step` value
that ends the journey on the spot. `configured_next_step()` looks up a real
step first, so a step whose key happens to be that string still wins, and the
missing-key fallback to list order is unchanged. The editor offers “End of
journey here” in “Then go to”, `routing_state()` reports state `end` (no
list-order notice), the flow diagram prints “End of the journey” and draws no
line, and the panel's routing line reads “End of journey”. The harness covers
the end value, the step before it, the normal list fallback and the last step.

The journey list marks the same steps with a “List order” badge (0.10.39),
using the `warning` field `routing_state()` returns, so a step that a reorder
would move is visible without opening it. The badge title carries the full
sentence and names the step the route falls through to.

A card is 216 wide instead of 200 (0.10.36), and `wrapText()` splits a route
or a rule onto a second line at a word break, because the rule text is a
sentence and an ellipsis hid the part that matters. The card grows by one
line for each extra line (`readModel()` sets `routeLines`, `ruleLines` and
`height`), so the rows stay clear of each other. The limits follow the font
sizes (0.10.44): 32 route characters, 34 rule characters at 10 px, and up to
five rule lines, so a real rule no longer ends in an ellipsis. The card gap
is 48 px, and `autoPosition()` takes off one gutter instead of two (0.10.45),
so four cards sit in one row at desktop width again.

## 34. 0.10.50 — the diagram with rules, a branch and an orphan

Checked against a funnel with a show rule, two more show rules on one step, a
skip rule, a branch and a step the walk never reaches. Three things read badly.

A branch drew its label on the curve, cut at 20 characters, and the gap between
two cards is 48 px, so “Small order goes st…” sat on top of the next card. The
curve now carries a small numbered badge and the card names each number and its
target (“Branch 1 → Thank you”, one line per branch). The label, the target and
any webhook stay in the link's tooltip, so nothing is lost, and a branch with a
missing target still gets its number. The marker is white with a purple ring,
so it reads on the canvas and in the tooltip, and the number is a plain digit at
10 px in the middle of an 8 px circle.

Three more steps came from the same check. Two cards in one column now always
connect top-to-bottom: the old test only compared the distance between their
centres, so a short card under a tall one sent the link out of its right port
and back into the left side of the target, across the whole canvas. A link that
must pass a card now bows around it — the skip line leaves and arrives on the
right side and bulges out there, and a branch that goes where the step already
goes bows the same way, so the two lines stay apart and off the cards.

The drawing also stopped using a fixed 600 × 520 sheet. A wide viewBox scaled
the whole diagram down on a phone: 13 px titles came out at 6.5 px. The viewBox
now fits the cards (`padX + nodeW + padX`, grown by the cards' own positions),
the SVG caps at that width instead of stretching, and the height is the drawing
itself, not a 520 px cap. A phone renders the cards at their real size and the
page scrolls, which is worth a scroll for text you can read.

## 35. 0.10.55 — an end marker on the diagram

A journey that stops at its last card looked like missing information: the
route line said “End of the journey”, but the drawing itself just stopped. The
last step the walk reaches, and any step whose route is `end-here`, now gets an
“End” box, joined to the card by a short line with an arrowhead.

The mark goes under the card, 26 px below it, centered. Under reads the same at
every width and never widens the drawing, which on a phone would shrink the
whole diagram. `markFree()` tests the mark against every card's box plus an
8 px margin, and the mark moves beside the card only when something already
sits underneath. The canvas grows to hold the mark (`maxX` and `maxY` include
it), so the viewBox never clips it.

An unreached step gets no mark: it is not where the journey ends. A step whose
route points at a missing key gets no mark either; the note under the canvas
already names the broken link.

## 36. 0.10.55 — the save question only for a real change

The confirm added in 0.10.43 fired for every step that follows the list, and
that is the normal setup, so a store was asked on every save. It now asks in
two cases only.

A thank-you page with an empty “Then go to” still asks, because it continues to
another step and most funnels end after the order. Cancel opens that step,
where the notice and the badge are.

The other case is a list-order route that changed since the page loaded.
`listOrderRoutes()` maps each auto step's key to the key of the step its route
follows, and the editor keeps that map from the moment the funnel loads. The
submit handler compares the two maps; only the keys that differ are named in
the question, and only those steps must exist, so a new step that follows the
last one, or a thank-you page set to end, does not raise it. A reorder that
changes nothing (or moves a step whose own route is fixed) stays quiet; the
notice in the panel and the “List order” badge already mark the steps.

Moving a card changes the map too, because the flow writes the list order into
the form, so a drag and a rail move are treated the same way.

The skip line took its start from any step whose `next_step` pointed at the
skipped step — including an unreached step, which drew an amber bypass from a
place no shopper stands. It now looks only at the walked journey, and falls
back to the step before it in that walk. Its label is gone: it repeated the
card's rule, cut short, and landed on a card. The card already prints the rule
and the key already says what an amber dashed line means.

The card title was cut at 26 characters with an ellipsis, so “Summer promotion
landing page” lost its last word. `readModel()` now wraps the title over two
lines at 26 characters and the card grows by a line, the same way the route and
the rule grow.

The last item was a false alarm: a step whose route is `end-here` printed “End
of the journey” on the card and, in the notes, “points at a step that no longer
exists (“end-here”)”. The note now skips the end value.

## 37. 0.10.56 — UX audit of the list, editor, settings, health and statistics

An audit of the admin screens as a product manager and UX designer. The goal
was that every screen answers three questions at a glance: where am I, what
state is it in, and what can I do next. No behaviour of the runtime changed;
this release is admin markup, copy and CSS only.

### Findings and decisions

* **Funnels list.** The step chain printed every step and pushed the row to
  several lines. It now shows the first four steps and “+N more steps”. Status
  reads Live / Draft / Archived (the stored keys stay `active` / `draft` /
  `archived`). Delete moved from its own column into the row actions next to
  Edit and Statistics, and keeps the confirm. The slug sits on its own line.
* **Funnel editor.** The header pill said “Active” while the list said “Live”;
  both now use `Checkflow_Admin::status_label()`. Each General field has a
  one-line `.checkflow-hint`. The long email-strategy paragraph became one
  sentence plus a `<details class="checkflow-more">` that keeps the full text.
  The two Save buttons are deliberate: the header is not sticky, so the lower
  one saves a long form without scrolling back.
* **Settings.** A one-line intro says every section is optional, and a
  `.checkflow-jump` bar links to the four sections (`checkflow-set-signin`,
  `-recovery`, `-content`, `-data`). Secrets (`sms_api_key`, `sms_secret`,
  `jwt_secret`, `ai_api_key`) are still shown and saved as posted; masking them
  needs `save_settings()` to keep the old value when the field is posted
  empty, so it is a follow-up and not done yet.
* **Health.** A summary line (problems / to check / OK) sits above the table.
  The pill colour for a health status comes from
  `Checkflow_Admin::health_pill_class()`, so the table and the summary cannot
  drift.
* **Statistics.** Maintenance actions live in a collapsed “Maintenance”
  section away from the filter. With no events the per-step tables are not
  printed and the empty state offers “Widen to last year”, “Open the funnel”
  (the editor, not the list) and “Run health checks”.

### Rules for the next change

1. One sentence of help per control; longer text goes in a `<details>`.
2. Show a human label, store a machine key. Use `status_label()`; do not
   `ucfirst()` a stored value.
3. Prefer a choice (select, switch) to free text.
4. Every list and report needs an empty state with a next action.
5. Maintenance and destructive actions are not placed beside filters; a
   destructive action asks for confirmation.
6. No inline styles for static styling. CSS uses logical properties
   (`margin-inline-start`) so RTL works; only a computed value that changes per
   row, like a bar width, stays inline.
7. Every string goes through `__()` with a translators comment where it has a
   placeholder. Do not edit the `.pot` by hand; `bin/make-pot.php` builds it.
8. Record a UX change here and in `readme.txt`, and bump the version.

## 38. 0.10.57 — conversion is counted per session, never per order row

Found while checking the Statistics screen: a variant showed 4 views and 7
orders and printed 175.00%. Conversion divided order rows by distinct viewing
sessions, so a visitor with two orders counted twice. A rate that can pass 100%
is a bug, not a result.

### What changed

* `Checkflow_Stats::totals()`, `sources()`, `steps()` and `variants()` now also
  return `buyers`: `COUNT(DISTINCT session_id)` over `order_created` events.
  `orders` is still the number of order rows and is still what revenue and the
  orders column use.
* Conversion is `min( 100, buyers / visitors * 100 )` in `totals()` and
  `sources()`. The per-variant figures in `screen_stats` and the control
  baseline use buyers in the same way.
* `variant_report()` accepts `buyers` and falls back to `orders` when a caller
  does not pass it. `probability_to_be_best()` and `p_value()` are fed buyers, so
  Confidence and Chance to be best no longer count a repeat buyer twice.

### Known follow-ups, not fixed here

* The checkout step can show far more views than its variants add up to (68
  against 9 on the test site). Most `view` events carry no `variant_id`, so
  per-variant traffic is under-reported and per-variant rates are measured on
  a smaller base than the step. Find where `view` is recorded and attach the
  assigned variant.
* `save_settings()` stores secrets as posted: an empty field wipes the saved
  value and keys are echoed into the inputs (see §37).

### Rule for the next change

9. A rate is sessions that did the thing divided by sessions that could have.
   Count `DISTINCT session_id`, never rows, and cap a displayed percentage at
   100. If a number can exceed 100%, fix the unit, not the display.

## 39. 0.10.70 — rule and branch labels wrap inside the card

Reported on a funnel with four steps, one show rule, one skip rule and one
branch: the branch name ran over the next card, a skip rule that held an email
address ran past the card edge, the show rule was not printed at all, and a
label could land on a card.

### What changed

* `readModel()` prints both rule summaries, show rule first then skip rule,
  each wrapped on its own. Before, the card showed `skipText || conditionText`,
  so a step with both rules lost the show rule and said “+1”.
* `wrapText()` breaks a word that is longer than the card (an email address, a
  URL) at the card edge instead of letting it run over the next card.
* Branch names wrap at 34 characters over up to six lines, so “Branch 1 →”
  and its target stay inside the card.
* Each rule may use up to 14 lines before an ellipsis, because a rule built
  from a long checkout value is longer than a card. The title may use four
  lines and the route three, so a long step name no longer ends in “…”.
* `edgeSpot()` puts a branch number and a “Back to …” label on a point of the
  curve that clears every card, and the viewBox grows to hold that label.
* A branch link that would run behind a card between its ends travels under
  the row (`branchRoute()`), so the line and its number stay visible.
* `underRoute()` runs a bypass straight down, along a floor below every card
  (a tall card with rules would otherwise sit on the line) and up into the
  target's left edge. The skip bypass uses it too.
* A forward link to a card in the next row points left (a row starts at the left
  edge) and must not be taken for a back link: it runs down into the top of its
  target, and a link whose curve is not clear (a tall card with rules sits under
  it) travels under every card instead.
* `curveClear()` samples 24 points, so a wide curve that clips a card between two
  loose samples is caught.
* `underRoute()` picks a free vertical corridor beside the source and beside the
  target, so its descent does not cut a card of the next row, and enters the
  target on the side the line comes from.
* `autoPosition()` keeps four cards on one row when the canvas is at least
  860 px wide, so a four-step journey reads left to right at desktop width.
* The drawing sets its own width in pixels instead of `max-width`, so a pane
  narrower than the drawing scrolls sideways rather than shrinking the text to
  6 px on a phone. `.checkflow-flow__svg` allows touch panning for that.
* Dragging a card used to store a free position and change no step. A drop now
  reads the card's place in the reading order, drops the stored positions and
  asks the editor to move the step (`checkflow:move-step` → `placePanel()`),
  so a route that follows the list moves with the step. A blocked move keeps
  the cart → checkout → thank you order and shows the reorder notice.
* The save question compares `listOrderRoutes()` at submit with the map taken
  when the page opened, so only a list-order route that really changed asks.
  A drop that keeps the order, or one that only moved an explicit route's
  step, saves without a question.

### Rule for the next change

10. Text drawn on the diagram is measured against the card and the other
    cards, not against the canvas. If a label can be longer than its box,
    wrap it and keep the box clear.

## 40. 0.10.71 — a saved layout is dropped when it no longer fits

A card that holds rules is taller than a plain card. Saved positions were used
as they were, so a layout saved while that card was short left the card under it
inside the tall card: the taller card drew over it and the lower step vanished.

### What changed

* `layoutClashes()` compares every pair of placed cards, using the real height
  of each card, and asks for one `gapY` of air between them.
* When the saved layout fails that test, `render()` drops it, writes `{}` to the
  layout field (so saving stores the fixed layout) and places every card with
  `autoPosition()`. A row therefore starts below the tallest card above it.
* A layout that still fits is kept as it is.

## 41. 0.10.72 — one spot per branch number

At 390 px a step with two branches drew both links down the same line, and the
two numbers landed on the same point, so “1” and “2” hid each other.

### What changed

* `underRoute()` takes a `push` distance, and `branchRoute()` passes
  `16 × branch index`, so a second branch from the same step runs beside the
  first instead of on top of it.
* `labelSpots` records every branch number and “Back to …” label. `freeSpot()`
  moves a label along its line until it clears the cards and the other labels,
  and `edgeSpot()` uses the same test.

## 42. 0.10.73 — a finger drags a card, the canvas still pans

`.checkflow-flow__svg` sets `touch-action: pan-x pan-y` so a phone can slide the
drawing sideways. A card and its port inherited `auto`, and the browser takes
the stricter of the touched element and its parents, so a finger on a card
scrolled the pane and the browser cancelled the drag: a card could not be moved
or relinked on a touch screen.

### What changed

* `.checkflow-flow__node`, `.checkflow-flow__node *` and `.checkflow-flow__port`
  set `touch-action: none`, so a finger that starts on a card or a port drags
  it. The canvas keeps `pan-x pan-y`, so a finger on the background still pans.
* A `pointercancel` listener drops a half-made drag or link: it removes the
  ghost line and re-renders, instead of leaving the card under the finger.

Checked with a touch `PointerEvent`: the port drag opened the “This link would
skip” choice, the card followed the finger, and a cancel put the card back with
no ghost line.

## 43. 0.10.74 — a new order drops the saved positions

A saved diagram position is keyed by the step's index. Only a card dropped on
the diagram cleared it, so after the arrow buttons or a row drag each card kept
a position that now belonged to another step: a card sat under an unrelated
step, and the saved layout was written back on the next save.

### What changed

* `clearFlowLayout()` in the journey editor writes `{}` to the layout field,
  and `placePanel()` calls it. Every reorder goes through `placePanel()`: the
  arrow buttons, a row dragged in the list, and the `checkflow:move-step` event
  the diagram sends.
* The older HTML5 drop handler for the step list clears the field too, and so
  does the remove button, because deleting a step renumbers the rest.
* The diagram re-reads the field on `checkflow:steps-changed` instead of keeping
  the layout it read at load.

## 44. 0.10.75 — a drop that cuts a step from the journey is refused

A card dropped in front of the start step took every step after it out of the
walk, and the diagram then flagged them as not reached. The list order decides
the routes that follow it, so the drop had no other result.

### What changed

* `reachedIn( order )` walks the same chain the diagram draws, from the entry
  step: a step with a route of its own goes there, a step with none goes to the
  next step in the list, and an end value stops the walk.
* `wouldOrphan( panel, target )` compares that walk before and after the move
  and returns the steps the move would drop out. A step that was already
  unreached is not counted, so a funnel that already holds one can still be
  reordered.
* `placePanel()` refuses such a move, keeps the list as it was and shows the
  existing reorder notice: it names the lost step, or says how many steps would
  be lost. Every reorder path uses it, so the arrow buttons and a dragged row
  are refused too.
* The `checkflow:move-step` listener asks the diagram to redraw after a refused
  drop, so the card snaps back to its step instead of staying where it landed.

Checked on the test site with two funnels: dragging a custom step in front of
the start step showed “That move would leave 2 steps out of the journey …”, the
order stayed as it was and the summary showed no unreached step; a drop that
would lose one step named it (“Thank you”).

## 45. 0.10.77 — a link into the next row takes the short way

A funnel with a tall card (a two-line title) in the first row pushed the link
from “Email offer” to “Short survey” onto the fallback route, which runs down
beside the cards, along the floor below the whole drawing and up the far side:
the line wrapped around the drawing edge for one short hop into the next row.

### What changed

* `gapRoute( from, to )` drops out of the source into the free band between the
  two rows, runs along it and comes down into the top of the target. The band
  starts below every card of the upper row and stops above the lower row.
* Three lines in the band are tried, from just above the target up to halfway;
  `horizontalFree()` and `verticalFree()` check the run and both legs, with a
  22 px inset so the two cards it joins do not read as blocks.
* `edgePath()` uses the gap line when the plain curve is blocked, and keeps
  `underRoute()` as the last fallback. A link that the gap cannot clear is
  unchanged.

Checked at 1440 px: the link ran down from “Email offer” to the gap, left along
it and into “Short survey” (`M928,104 L928,168 L136,168 L136,186`), with no line
under the drawing. At 390 px every link became a straight line into the card
below, and the diagram still scrolled sideways.
## 46. 0.10.79 — a link along a row stays inside the row

Checked a dragged card in a two-row diagram (7 steps, one card with a two-line
title) at 1440 px and at 390 px, with a checker that samples every edge path and
the boxes of cards, branch numbers, labels and the end mark. No card overlapped
another card, no line crossed a card, and no label sat on one, before or after
six drops (a legal move into the next row, a legal move along a row, and four
refused moves).

The check did show one broken drawing: a link between two cards of one row, when
a taller card in that row blocked the plain curve, still fell back to the route
below the whole drawing. Its descent and its rise used the same vertical
corridor, so the line ran down past the second row and back up the same line.

### What changed

* `edgePath()` tries `detourGeo( from, to, 1, 40, 32 )` for a forward link whose
  two cards sit on one row: the line dips under the two cards it joins, inside
  the row, and rises into the bottom of its target.
* `curveClear( geo, ends )` and `boxFree( x, y, w, h, skip )` leave those two
  cards out of the test. A curve starts and ends on their edges by design, so
  the 6 px margin around a card rejected every short path at its own ends.
* A link with no clear dip, a back link, and a link into a lower row keep the
  routes they had.
## 47. 0.10.79 — a Node check for card placement

The last two layout fixes lived only in the browser. `tests/flow-layout.js`
reads `assets/js/flow.js` and runs `autoPosition()`, `layoutClashes()` and
`nodeHeight()` with a plain card list, the way `render()` uses them, so a
regression fails in `bin/run-tests.sh` without a browser.

* It places cards from 1 to 9 steps at 390, 600, 720, 860, 1024 and 1440 px,
  every third card made taller than a plain card, and checks every pair for a
  gap.
* It replays a saved layout saved while the cards were short, then makes one
  card taller: the layout must be seen as broken, it must be dropped, and the
  cards must land on the journey layout (below the tall card).
* It keeps a saved layout that still fits, and it checks the clearance rule
  itself: one full gap is clear, one pixel less is a clash.

Run against a copy of `flow.js` with the row pitch or the overlap test broken,
the check fails (4 and 5 tests) as it should.
## 48. 0.10.84 — a short link between two cards is a short line

A fresh funnel without a saved layout drew every link as a U-shaped line under
the row, while a funnel with a saved layout and wider gaps drew straight lines.
The port dot on each card then looked like a line attached to nothing.

### Cause

`edgePath()` tested the plain curve with `curveClear( geo )` and no `ends`.
The test walks the curve and rejects a point when a card is within 6 px of the
sample box. The first and last samples sit a few pixels from the source and
target edges, so they always hit the two cards the link joins. A short link was
therefore always blocked and fell back to `detourGeo()`, which bows under the
row. A saved layout with a gap wider than about 310 px passed the test, so the
same funnel looked different after cards were moved.

### What changed

* `edgePath()` tests the plain curve with `curveClear( geo, [ from, to ] )`, so
  the two cards the link joins are left out of the test, as §46 already did for
  the dip.
* `branchRoute()` and `skipPath()` pass the same two cards to `curveClear()`,
  so a branch or skip that starts and ends on two cards is judged on the cards
  between them.
* Every other card stays in the test, so a curve that would cross a card in
  between still takes the detour.
## 49. 0.10.85 — old card positions no longer change a funnel

The links were fixed, but two funnels with the same steps still looked unlike
each other: one kept card positions saved before the fix, where the cards were
dragged wide apart to make the U-shaped links readable. Those gaps drew long
straight links, a fresh funnel drew short ones, and the drawing grew wide
enough to scroll on desktop.

Dragging a card already reorders the steps and clears the stored positions
(§45 and the 0.10.80 notes), so nothing in the current version writes a
position. Every stored position is a leftover.

### What changed

* `placeCards()` places every card from the journey order, and `flow.js` no
  longer reads or writes the layout field. A funnel with stored positions and a
  fresh funnel now draw the same diagram.
* `readLayout()`, `writeLayout()`, `legacyLayout()` and `layoutClashes()` are
  gone with the stored positions they served. A drop still reorders the steps,
  and Auto-arrange still redraws the journey layout.
* The editor sends the layout field empty, so the next save of a funnel clears
  the positions stored in it. An older funnel that is never opened keeps its
  stored positions, and the diagram ignores them.
* `tests/flow-layout.js` now checks `autoPosition()` alone: 1 to 9 cards at six
  widths, every third card tall, with no overlap and no negative position, plus
  the row pitch, four cards on a desktop row and one card per phone row.
## 50. 0.10.86 — a Node check for the short link

§48 fixed the short link in the browser and checked it by hand. Nothing in
`bin/run-tests.sh` ran `edgePath()`, so the same fallback could come back
without a failing test.

`tests/flow-links.js` reads `assets/js/flow.js` and runs the real link functions
(`edgePath()`, `edgeGeometry()`, `pathFrom()`, `curveClear()` and the routes
they use) with a plain card list:

* Two cards one row apart and two cards one column apart must each draw one
  curve between the cards: four points, one shared axis, and no `L` step. The
  old bug drew the U-shaped path under the row instead.
* The same short curve must pass `curveClear( geo, [ from, to ] )` and fail
  `curveClear( geo )`. That is the rule the bug broke, checked on its own.
* A taller card between the two ends must still put the link under that card,
  below its bottom edge, so the fix cannot hide a line behind a card.
* A wide gap between two cards is checked too, so the rule stays about the two
  cards the link joins and not about how near they sit.

Run against a copy of `flow.js` with the `[ from, to ]` argument removed from
`edgePath()`, the check fails 3 of 5 tests and prints the old U-shaped path, so
the bug cannot return quietly.
## 51. 0.10.87 — the diagram position field is gone

§49 stopped `flow.js` from reading or writing card positions, but the editor
still printed a hidden `flow_layout` field, `save_funnel()` still parsed and
stored it, and `admin.js` still wrote `{}` into it after a reorder or a removed
step. Nothing used any of it.

### What changed

* The hidden `flow_layout` input is removed from `screen_editor()`.
* `save_funnel()` no longer writes `settings['flow_layout']`, and
  `parse_flow_layout()` is removed. `save_funnel()` still starts from the stored
  settings and overwrites only the keys the screen renders, so a funnel that
  already holds positions keeps them as an unused setting and the diagram
  ignores them. No save drops them, and no save writes them either.
* `admin.js` no longer clears the field after a reorder or a removed step, and
  `clearFlowLayout()` is removed with it. The diagram already lays itself out
  from the order, so there is nothing to clear.
* `tests/harness.php` keeps its check that a stored setting the editor does not
  render survives a save. That test still passes, now through the general
  merge rule rather than a field-specific branch.
## 52. 0.10.88 — the link rule lives in the function signatures

A review of the §48 fix found the rule in comments and in an optional argument
rather than in the code. Three edits make it harder to break and shorter to
read, with the same drawing.

### What changed

* `curveClear( geo, from, to )` takes the two cards a link joins. The optional
  `ends` array is gone, so no caller can test a link against its own two cards
  by leaving an argument out. `boxFree( x, y, w, h, from, to )` takes the same
  two cards instead of an array to scan.
* `edgePath()` tests the same-row case once (`! geo.back` and one row), instead
  of the same condition twice, and its comment now states the whole order: the
  plain curve, a dip, a line under the cards between, the band between two
  rows, then under everything.
* `underPath( from, to, floor, push )` builds the down-along-up route once.
  `underRoute()` picks the floor under every card and `shortUnderRoute()` picks
  the floor under the cards between the ends and checks the corridors before it
  returns the route.
* `tests/flow-links.js` proves the endpoint rule with `boxFree()`: a point near
  the start card is blocked on its own and clear once the two joined cards are
  left out.

Checked at 1440 px on the main checkout and the branch funnel: every path is
byte-identical to §48 (`M244,67 C268,67 268,67 286,67` and the branch's
`M136,164 C136,204 664,204 664,110`), and at 390 px the cards still stack with
straight links.

### The wider link rule

`tests/flow-links.js` now draws every link of 14 layouts — rows, columns, a
wrap to the next row, tall cards, an unreached card, two branches from one
step, a branch down a column, a skip, a back link and a wide gap — and samples
each path about every 6 px. It fails when a line starts more than 26 px from
the card it leaves, ends more than 9 px from the card it points to, or passes
over another card. The two cards a link joins are left out of the crossing
test: the line starts and ends on them and the cards are painted over it, so
nothing shows there. A control line drawn through a card proves the test can
fail, and with the clearance test removed from `edgePath()` the sweep fails on
the tall-card layout.

### Still worth changing

* `edgePath()` returns only the path text, so `render()` computes
  `edgeGeometry()` a second time for the `is-back` class and the “Back to …”
  label. When the path falls back to the band or the route under the drawing,
  neither was drawn, so the label can sit on an invisible curve. Returning the
  geometry that was drawn would fix it and halve the work.
* Clearance is one named number now; the four sizes this section used to
  list are replaced in §53.

## 53. 0.10.89 — one clearance rule for every link

The link code held four clearance numbers: a 6 px margin in `boxFree()`, a
14 px box in `curveClear()`, an 18 px box in `lineFree()` and a 22 px inset in
`gapRoute()`. Each was the same idea folded together with a different size, so
a change to one left the others behind and no reader could say how close a
link may pass.

### What changed

* `CLEARANCE = 14` is the space a link keeps from every card. `pointClear(
  x, y, from, to )` is the one test: a point is blocked when it lies within
  `CLEARANCE` of a card other than the two the link joins, which are handed in
  and always left out.
* `curveClear()` and `lineFree()` sample their line through `pointClear()`, so
  a curve and a straight run use the same rule. `lineFree()` takes the same two
  cards, and `gapRoute()` passes them, which replaces the 22 px inset: a band
  run may start and stop on the edges of the two cards it joins.
* `boxFree()` becomes `labelFree( x, y, w, h )` and serves labels only, with
  `LABEL_GAP = 6`. `ARROW_GAP = 6` names the stop before the target card and is
  used by `edgeEnd()` and the band route.
* `tests/flow-links.js` reads `CLEARANCE` from the source and proves that a
  point just inside it is blocked and a point just outside it is free.

### Checked at both widths

The drawing did not move. At 1440 px funnel 1 draws `M244,67 C268,67 268,67
286,67` and `M508,67 C532,67 532,67 550,67`, funnel 1986 draws the same five
lines including its branch `M136,164 C136,204 664,204 664,110`, and funnel
1985 draws `M244,67 C268,67 268,67 286,67`. On a 390 px screen the cards stack
and the links run straight down. On all six checks every line starts on the
edge of its own card, and the nearest other card is 48 px away or more.

### Still worth changing

* `edgePath()` returned only the path text, so `render()` worked the plain
  curve out a second time. §54 returns the drawn line instead.

## 54. 0.10.90 — the back-link label sits on the line that was drawn

`edgePath()` returned only the path text, so `render()` asked `edgeGeometry()`
for the plain curve a second time. That curve is not always the one drawn: a
back link whose bow is blocked falls back to the band between two rows or the
route under the drawing. The `is-back` class and the “Back to …” label then
described a curve that was never drawn, and the label could sit on an empty
spot.

### What changed

* `edgePath()` returns `{ d, back, geo, mid }`. `geo` is the curve that was
  drawn, or null when the line runs down and along; `mid` is a point on the
  drawn line either way; `back` says the target sits behind the source.
  `drawnCurve()` builds that record for a curve.
* `gapRoute()` returns the same shape, so the band line carries its own middle.
  `shortUnderRoute()` and `underRoute()` already carry one.
* `render()` takes `drawn = edgePath( node, target )` once. The class comes from
  `drawn.back` and the label from `edgeSpot( drawn.geo, … )` when a curve was
  drawn, or `freeSpot( drawn.mid, … )` when it was not. The second
  `edgeGeometry()` call is gone.
* `tests/flow-links.js` adds a layout with a tall card between a back link's
  ends, so the bow is refused and the link runs under the row, and proves the
  reported point lies on the drawn path. A clear link must still report its
  curve.

### Checked

At 1440 px the branch funnel draws the same lines as §53 — four links plus its
end link — including the branch `M136,164 C136,204 664,204 664,110`, so the
wider return value changed no drawing.

No funnel on the test site had a back link, so a temporary draft funnel was
built with three steps on one row and no card positions of its own. Its tall
middle card blocks the back link's bow, so the link is drawn by the route under
the drawing: `M796,104 L796,208 L268,208 L268,87 L248,87`, with `is-back` on
the line. The “Back to Your cart” label sat at 532,208 — 0 px from that line,
on its long run. The funnel was deleted after the check.

The band route can never serve a back link: it needs the target's top to be
below the source's bottom, and a back link is only drawn between two cards
whose rows overlap. The route under the drawing is the fallback that matters,
and `shortUnderRoute()` is only reached for a forward link on one row.

## 55. 0.10.90 — one reader for the flow tests

`tests/flow-links.js`, `tests/flow-layout.js` and `tests/flow-text.js` each
held their own copy of the code that finds a function in `assets/js/flow.js`.
The copy in the link check skipped comments; the other two did not, so a
comment with an apostrophe (“the card's edge”) opened a string that never
closed and the check failed with “has no closing brace”.

### What changed

* `tests/flow-source.js` is the one reader. It exposes `functionSource( name,
  body )` and `constantValue( name )`, reads the file named by
  `CHECKFLOW_FLOW`, and skips comments and strings while it counts braces.
* The three checks require it, and their own copies are gone. The two that
  could not read an apostrophe now use the same code as the one that could.
* `tests/flow-links.js` checks the reader itself with a small function that
  holds an apostrophe in a comment and a brace inside a string, so a later
  change that loses the skip is caught.

## 56. 0.10.91 — the flow diagram says how the steps connect

The drawing keeps its routing in shapes: lines, branch-number badges and
“Back to …” labels. A screen reader announced the cards and nothing else, so a
merchant using one heard the steps but not their order, their branches or the
step a line runs back to.

### What changed

* `render()` collects one spoken line per drawn connection as it draws it, from
  the model it already has: “Step 1 ‘Your cart’ goes to Step 2 ‘Checkout’.” for
  a saved next step, “… is followed by …” for a step with no saved next step,
  “… goes back to …” when the line is drawn back, “Branch 1: … goes to …” for
  each branch number, and “… skips to … when its skip rule matches.” for a
  skip line. `say()` fills numbered placeholders and `spokenStep()` names a
  step the same way its card is announced.
* The lines sit in a hidden list after the canvas, under the heading “How the
  steps connect”. It uses WordPress' `screen-reader-text` class, so it is
  clipped to 1 px on screen and read in full by a screen reader.
* Seven strings join `CheckflowFlow.i18n` in `screen_editor()`, each with a
  translators comment for its placeholders.

### Checked

On the main checkout funnel at 1440 px the hidden list reads “Step 1 “Your
cart” goes to Step 2 “Checkout”.” and “Step 2 “Checkout” goes to Step 3 “Thank
you”.” On the branch funnel it adds “Branch 1: Step 1 “Your cart” goes to Step
3 “An email offer”.” and the two “is followed by” lines. The box computes to
`position: absolute`, 1 px square and clipped, so it stays out of sight while
remaining in the page for a screen reader. No funnel on the test site had a
back link or a skip line, so a temporary draft funnel was made with both: four
steps on one row, a tall second card that blocks the back link's bow, and a
skip rule on the third step. The hidden list read “Step 2 “Checkout with a long
title that wraps over several lines so this card grows tall” skips to Step 4
“Thank you” when its skip rule matches.” and “Step 4 “Thank you” goes back to
Step 1 “Your cart”.” The funnel was deleted after the check.

## 57. 0.10.92 — a back link is a back link at every width

The back-link flag came from `edgeGeometry()`, which sets it only for two cards
on one row with the target to the left. That is a desktop shape. On a phone the
cards stack, so the same link is a straight rise up the column, the flag was
false, and three things disappeared together: the “Back to …” label, the
`is-back` class and the “goes back to” line in the hidden list. The journey
still moved backwards; only the shape had changed.

### What changed

* `edgePath()` sets `back` from the step order: the target stands earlier in
  the journey. It falls back to the same-row flag only when a card carries no
  order, as in the Node checks. The same-row flag still decides the bow,
  because that is about the shape of the line.
* The label, the class and the spoken line keep reading `drawn.back`, so all
  three now follow the journey at every width.
* `tests/flow-links.js` gives each test card an `order` and adds a check that a
  link up a column is still reported as a back link.

### Checked

Funnel 1984 (“Flow review check”) now has its last step point back to the
“Newsletter signup” step; before this change that step ended the journey
(`end-here`). At 1440 px the back line is `M772,229 C816,310 400,310 400,272`
with `is-back`, and the “Back to Newsletter signup” label sits 0.8 px from it.
On a 390 px screen the same link is `M136,1002 C136,958 136,958 136,920`, and
the label sits 0.2 px from it at 136,958, in the gap between the two stacked
cards. Both widths read “Step 7 “One-time upsell” goes back to Step 6
“Newsletter signup”.” in the hidden list.

## 58. Clearing the leftover flow_layout setting

`flow_layout` stored flow-diagram card positions. The diagram ignores it now
and lays its cards out from the journey order, so a funnel that still holds one
carries dead data. Two small scripts remove it.

* `bin/clear-flow-layout.php` does the work. It lists each funnel whose
  settings still hold a `flow_layout` key, with the funnel id, name, status and
  the value itself as JSON, so a cleared run can be undone from the output. It
  prints every value before the first write. With `--apply` it removes that one
  key through `Checkflow_Repository::update_settings()`; every other setting is
  kept, and a second run changes nothing. It reads `apply` or `--apply` from the
  arguments WP-CLI hands the file.
* `bin/clear-flow-layout.sh` runs the PHP file on a Local site, where the PHP
  CLI cannot start WordPress. It installs a temporary token-gated mu-plugin,
  calls it once over HTTP and deletes the plugin on exit.

On this Local site the shell runner needs no arguments:

```
bash bin/clear-flow-layout.sh            # list only, writes nothing
bash bin/clear-flow-layout.sh --apply    # list, then clear
```

With WP-CLI, on any host that has it:

```
wp eval-file bin/clear-flow-layout.php             # list only
wp eval-file bin/clear-flow-layout.php apply        # list, then clear
wp eval-file bin/clear-flow-layout.php -- --apply  # the same, on WP-CLI 3.x
```

`apply` is a plain positional argument, which `eval-file` puts in `$args`. The
`-- --apply` form needs a WP-CLI that reads `--` as “end of options”; 2.x treats
`--apply` as an unknown parameter and stops. Both were run on WP-CLI 3.0.1.

The shell runner takes the site URL first and reads `CHECKFLOW_WP_ROOT` for the
site's `wp-content`, which defaults to
`/c/Users/Mohsen/Local Sites/test-84/app/public`:
`bash bin/clear-flow-layout.sh http://site.local --apply`.

## 59. 0.10.93 — a branch stays inside the sheet

A branch that leaves a column bows out to the right of the cards. On a phone
the bow was 96 px, its number sat 16 px outside that, and the box then added 8 px
for the number's edge and a full `padX` (28 px) of canvas, so the drawing came
out at 378 px in a 305 px pane and the pane scrolled sideways.

### What changed

* A branch bow in a column is capped by the room the canvas has. The number sits
  16 px beside the arc and the box ends 30 px past the number, so the cap is
  `( limit − card right edge − 46 ) / 0.75`. A bow that cannot clear the cards at
  that width falls back to the under route, which runs beside them.
* The box stops growing at the canvas edge, but never below one card's width, so
  a narrow pane gets a smaller sheet instead of a scrollbar.
* A label now adds 12 px of canvas, not another full card gutter. The old double
  gutter was what pushed the number's edge past the pane.

### Checked

Funnel 1986 at 375 px: the pane is 305 px, the drawing is now 305 px and the
pane no longer scrolls. The branch is `M244,97 C264,97 264,431 250,431` with its
number at 275,264, inside the sheet and clear of the cards. At 1440 px nothing
moved: the branch is still `M136,164 C136,204 664,204 664,110`, the number at
400,186.5, and the pane has room to spare. Funnels 1984 and 1985 also report no
sideways scroll at 375 px.

## 60. 0.10.94 — a skip bypass stays inside the sheet

A skip line that bows out of a column kept its fixed 56 px bow at every pane
width. On a phone the drawing is as wide as the pane, so the arc ran past the
sheet edge and was cut off. A skip bypass is the last link type that ignored
the room the canvas has.

### What changed

* `bowRoom()` holds the cap that a branch had inline: the widest arc that fits
  between a card's right edge and the canvas limit. A branch asks for 46 px of
  room (its number sits 16 px beside the arc and the box ends 30 px past it); a
  skip line asks for 8 px.
* `skipPath()` takes the canvas limit and caps its bow there, then keeps the
  usual fallbacks: under just the cards between the ends, and under the whole
  drawing.
* A column skip is now clearance-tested like every other line. Before, a bow in
  a column was drawn without the test because it always sat well outside the
  cards. With a capped bow that is no longer certain, so the test runs and a bow
that cannot clear the cards falls back to the under route.

### Checked

A temporary draft funnel (id 2270, four steps, a skip rule on the third) was
measured and then deleted. At 390 px the pane is 305 px: the skip is
`M244,209 C300,209 300,493 250,493`, its widest point is 286 px, the drawing is
305 px and the pane does not scroll. At 360 px the pane is 275 px: the cap is
`( 275 − 244 − 8 ) / 0.75 = 30.7`, the skip is
`M244,209 C274.67,209 274.67,493 250,493`, the drawing is 275 px and the pane
still does not scroll; without the cap the same line would have reached 300 px
on its control point, 25 px outside the sheet. At 1440 px the four cards sit on
one row, so the skip is the under route `M532,104 L532,156 L796,156 L796,67
L816,67` and nothing moved: the pane is 1175 px and the drawing is 1104 px.

The preview window did not deliver its own `resize` event to the page, so the
checked widths used a dispatched one. A render that runs while the flow tab is
closed still sees `clientWidth` 0 and lays out at the 900 px fallback; opening
the tab re-renders at the real width, so the drawing corrects itself.

## 61. 0.10.96 — one room value for the drawing's width

Three margins set the right edge of the sheet: a 40 px margin added after the
cards, a floor at the cards' own width, and a separate 46 px reserve inside the
branch bow cap. The 40 and the 46 described the same space from two places, and
neither stopped a branch number near the edge from widening the box: at a
275 px pane the badge alone added 8 px, so the pane scrolled sideways.

### What changed

* `BOW_ROOM` (46) is the only room value. The sheet ends `padX + BOW_ROOM` past
the last card, and the branch bow cap subtracts the same 46 px from the room it
has. `BOW_SPREAD` (0.75) names how far a cubic reaches in from its control
points, and `EDGE_GAP` (8) keeps a skip arc off the edge.
* The box is one expression: `cardRight + padX + BOW_ROOM`, clamped to the pane
with the cards' own width as the floor. The old `maxX += 40` step and the
`cardX` copy are gone.
* A label or branch number stays inside the sheet. `noteSpot()` moves the spot
left when its margins, `LABEL_EDGE` (20 px), would pass the right edge, so the
box can no longer grow past the pane through a label.

### Checked

Funnel 1986 at 375 px: the pane is 290 px and the drawing is 290 px, so the pane
no longer scrolls. Before this change the badge sat at 268,682 and pushed the
box to 298 px, 8 px past the pane; it now sits at 260,682. The branch is the
under route `M268,164 L268,682 L268,682 L268,431 L248,431`, because a 290 px
pane leaves no room for the smallest bow and a 16 px bow would pass through the
cards. That shape did not change here: the old cap also fell back at this
width.

At 1440 px the pane is 1175 px and the drawing is 1110 px, so the pane does not
scroll. The drawing is 6 px wider than in 0.10.93 (1104 px): that is the one
room value, blank space after the last card. The branch is unchanged, `M136,164
C136,204 664,204 664,110`, and its number stays at 400,186.5.

The preview window again needed a dispatched `resize` before it reported the
new width.

## 62. 0.10.97 — one shape for every link

`edgePath()` returned `{ d, geo, mid, back }`, `skipPath()` returned only a path
string, and `branchRoute()` returned `{ geo }` or `{ d, mid }`. The branch call
site had to test `geo` before it could pick the path, and the link test had to
repeat that test for branches and skips.

### What changed

* `drawnCurve( geo, back )` and `drawnLine( route, back )` are the only two
  builders. All three functions return their shape: the path, the curve that
  was drawn (`null` for a line that runs down and along), a point on that line
  for a label, and the back flag.
* `edgePath()` uses the builders for its three fallbacks as well, so no route
  result is written by hand anywhere.
* The branch call site draws `branchRun.d` and reads `branchRun.geo`; the
  `geo ? pathFrom( geo ) : route.d` test is gone.
* `tests/flow-links.js` reads `.d` from every route, and `drawnLine` joins the
  list of functions the test builds.

### Checked

No visible change. Funnel 1986 at 375 px: pane 290 px, drawing 290 px, no
sideways scroll, branch `M268,164 L268,682 L268,682 L268,431 L248,431`, number
at 260,682. At 1440 px: pane 1175 px, drawing 1110 px, no sideways scroll,
branch `M136,164 C136,204 664,204 664,110`, number at 400,186.5. Both match
0.10.96.

## 63. 0.10.98 — the drawing waits for the real pane width

`render()` ran at page load while the flow tab was still closed. The pane had
no width, so `autoPosition()` fell back to 900 px. Funnel 1986 at 375 px was
built as 4 cards on one row, 1110 px wide, before the tab ever opened. Opening
the tab re-rendered at 290 px, but the drawing started wider than the pane.

### What changed

* `render()` returns when `flow.clientWidth` is 0. Nothing is drawn while the
  pane is closed. The flow tab already sends `checkflow:flow-refresh` from
  `showPane()` after it unhides the pane, and that render measures the real
  width. Resize and form changes while the tab is closed also do nothing.
* `autoPosition()` lost the `|| 900` fallback, so no guessed width can return.

### Checked

Funnel 1986 at 375 px: after load the flow box is empty, with no SVG. Clicking
“View flow” draws at once at the real width: pane 290 px, drawing 290 px,
pane scroll 290 px, branch `M268,164 L268,682 L268,682 L268,431 L248,431`,
number at 260,682.

Funnel 1986 at 1440 px: closed at load and after a resize to 1440 px, the flow
box is still empty. Opening the tab draws at once: pane 1175 px, drawing
1110 px, pane scroll 1175 px, branch `M136,164 C136,204 664,204 664,110`,
number at 400,186.5. Both views match 0.10.97 after the tab opens.

## 64. 0.10.99 — a branch bow uses the room the sheet leaves

`maxX` ends `padX + BOW_ROOM` past the last card, but `branchRoute()` called
`bowRoom( from, limit, BOW_ROOM )`, which took `BOW_ROOM` off that limit again.
The bow room was reserved twice: at a 290 px pane the room left was 0 px, so
the bow was refused and the branch fell back to the under route.

### What changed

* `bowRoom( from, limit )` no longer takes a reserve. It uses the room the
  sheet leaves past the card, less `EDGE_GAP` so the arc stays off the edge.
* A branch number does not need room in the cap: `noteSpot()` already moves a
  label left when it would pass the sheet edge, so the cap cannot make the
  sheet grow.
* Skip lines call the same `bowRoom()` and keep the same 8 px edge gap they
  had.

### Checked

Funnel 1986 at 375 px: pane 290 px, drawing 290 px, pane scroll 290 px, so the
pane still does not scroll. The branch bows out again, `M244,97
C294.67,97 294.67,431 250,431`, with the arc 38 px past the card and 8 px
inside the sheet; the number sits at 260,264. In 0.10.98 this branch fell back
to the under route at this width.

At 1440 px the branch is in a row, not a column, so nothing moved: pane
1175 px, drawing 1110 px, pane scroll 1175 px, branch `M136,164 C136,204
664,204 664,110`, number at 400,186.5.

## 65. 0.10.100 — a moved label is tested again

`noteSpot()` moved a label left when it would pass the right edge, and that
was the last step before the label was recorded. The moved spot was never
tested against the cards or the labels already placed, so a long label could
land on a card or on another label. `freeSpot()` also gave up with the raw
point when every try was blocked.

### What changed

* `fitX( x, w )` gives the rightmost spot a label of width `w` may take inside
  the sheet. `edgeSpot()` and `freeSpot()` apply it to each candidate before
  they test it.
* `spotFree( x, y, w, h )` is the one test: clear of every card and clear of
  every label already placed. Every candidate passes it.
* `noteSpot()` only records a place and returns the spot.
* `freeSpot()` keeps looking: it steps across 0, -26, -52, -78 and -104 px and
  along its list of vertical steps before it falls back to the fitted point.

### Checked

Funnel 1986 at 375 px: pane 290 px, drawing 290 px, pane scroll 290 px, so the
pane still does not scroll. The branch is `M244,97 C294.67,97 294.67,431
250,431`. Its number was moved in from 298 to 260,264, tested there and found
free, so it stays at 260,264.

Funnel 1984 at 375 px: the “Back to Newsletter signup” label is 126 px wide and
sits at x 73 to 199, inside the 290 px sheet and clear of every card.

## 66. 0.10.101 — the link choice wraps a long title

On a desktop pane, a drop from a step dot onto a later step opens
`.checkflow-flow__choice` with the skipped step's title in its buttons.
WordPress admin buttons keep `white-space: nowrap`, so a long title such as
“Checkout with a very long title that wraps to two lines” made the “Skip …”
button 499 px wide inside a 280 px box. The text ran past the box edge: the
box was 306 px wide and its scroll width was 512 px.

### What changed

* `.checkflow-flow__choice .button` sets `white-space: normal`,
  `overflow-wrap: anywhere`, `min-width: 0` and `height: auto`, so the title
  wraps inside the button and the button grows taller.
* `.checkflow-flow__choice p` sets `overflow-wrap: anywhere` for the same
  reason: a title with no spaces must not run out of the box either.

### Checked

Funnel 1986 at 1440 px, step 1 “Your cart” dot dropped on step 3 “An email
offer”, which skips step 2 with the long title: the “Skip …” button is now
280 px wide and 78 px tall (it was 499 px wide on one line), its scroll width
is 278 px, and the box is 306 px wide with scroll width 304 px. Nothing runs
past the box. The phone width was not re-checked for this popup.

## 67. 0.10.102 — a branch number keeps clear of its card

At 375 px on funnel 1986 the branch bows right again, and the number was
clamped to 260,264. That point passed the card check, but the check measures
the card box, not its stroke: the card edge ends at 251 and so does the port
dot, while the number's circle (r 8) started at 252. The number sat 1 px from
card 2's port dot and read as part of the card.

### What changed

* `BADGE_R` (8) and `BADGE_PAD` (4) size the branch number and the clear space
  its place must have. The spot is tested with a box of
  `( BADGE_R + BADGE_PAD ) * 2` = 24 px, 4 px larger than the circle on every
  side, so a place that touches a card or a port dot is refused.
* `edgeSpot()` and `freeSpot()` then refuse the middle of the arc and pick the
  gap between cards 1 and 2.

### Checked

Funnel 1986 at 375 px: pane 290 px, drawing 290 px, pane scroll 290 px, so the
pane still does not scroll. The branch is still `M244,97 C294.67,97 294.67,431
250,431`. The number now sits at 258,186.6: 15.6 px from the nearest card,
12.2 px from the arc and 68.6 px from the nearest port dot (before: 1 px from
the port dot at 260,264). I looked at the diagram: the number sits in the gap
between cards 1 and 2, left of the arc, clear and easy to read.

At 1440 px nothing moved: pane 1175 px, drawing 1110 px, no scroll, number at
400,186.5.

## 68. 0.10.103 — the link choice stays inside the pane

At 375 px the choice box wrapped the long title, but it was placed at a fixed
offset below the drop point with no check on the pane edge. A drop on the last
step put the box 46 px past the bottom of the pane, which added a vertical
scroll bar; the bar took 15 px of width, and the 290 px drawing then got a
horizontal scroll bar too. `offerChoice()` also used `rect.width - 280` for its
right limit while the box can be 306 px wide (padding and border), and it
ignored the pane's own scroll offset.

### What changed

* `offerChoice()` appends the box first, so its real size is known, then sets
  `left` inside `flow.clientWidth` with an 8 px margin. A box near the right
  edge shrinks to the room it has instead of passing it.
* `top` goes below the pointer when it fits inside the visible pane
  (`scrollTop` to `scrollTop + clientHeight`). When it does not, the box opens
  above the pointer, and its top is clamped so the whole box stays visible.
* Both positions add `flow.scrollLeft` and `flow.scrollTop`, so a pan on a
  phone no longer shifts the box away from the pointer.

### Checked

Funnel 1986 at 375 px, flow tab open, choice opened by dropping the step 1 dot
on step 3 and then on step 4 (the skipped step is the long checkout title):

* The title wraps: the “Skip …” button is 256 px wide and 116 px tall, its
  scroll width is 254 px, and the box scroll width is 280 px in a 282 px box.
  Nothing runs past the box.
* Both drops keep the box inside the pane: 282 × 242 px at left 42, the first
  at top 504 and the second flipped above the pointer at top 420.
* The pane stays at 290 px wide and 806 px high with scroll width 290 and
  scroll height 806: no scroll bar in either direction.

At 1440 px, dropping the step 1 dot on step 4: the box is 306 px wide, sits at
left 1052 to 1358 inside the 1175 px pane and 480 to 676 inside its 264 px
height, and the pane does not scroll.

## 69. 0.10.104 — the choice box keeps a margin on both sides

`.checkflow-flow__choice` is a content-box with 12 px padding and a 1 px
border, and its `max-width: 280px` limited only the content. Its outer width
could reach 306 px, and in a phone pane shrink-to-fit made it fill all the room
left of its 8 px left offset. The right edge sat on the pane edge with a 0 px
gap.

### What changed

* `.checkflow-flow__choice` uses `max-width: min( 280px, calc( 100% - 42px ) )`.
  The 42 px is its own 26 px of padding and border plus 8 px of margin on each
  side. On a wide pane the `min()` picks 280 px, so the desktop box is the same
  306 px as before; in a phone pane it picks 248 px of content, a 274 px box.

### Checked

Funnel 1986 at 375 px, drops on step 3 and step 4: the box is 274 × 242 px
with 8 px on the left and 8 px on the right (pane 290 px wide). The buttons
are 248 px wide with scroll width 246, the title wraps to two lines and the
“Skip …” button to three, so nothing runs past the box. The pane stays 290 ×
806 px with scroll 290 × 806 px: no scroll.

At 1440 px, drops 1 → 3, 1 → 4 and 2 → 4: the boxes are 306 px wide (196, 196
and 178 px tall), inside the 1175 × 264 px pane with right margins of 169, 23
and 23 px and the top clamped to 8 px. Parts do not overflow and the pane
scroll size is 1175 × 264, so no scroll.

## 70. 0.10.105 — cart and checkout overrides replace the native pages in place

The cart override redirected `/cart/` to the funnel's cart step URL, and the
redirect looked up the funnel from `Checkflow_Resolver::funnel()`. That funnel
comes from the URL, an assigned page or the visitor cookie, so a shopper who
opened `/cart/` first, before any funnel step set the cookie, got the native
WooCommerce cart. A redirect on the native page is also not what the takeover
switch promises: replacing a page means the page itself runs the funnel step.

Like the checkout override, the cart override now replaces the WooCommerce cart
page in place at `/cart/`. The native page returns 200 and renders the funnel's
cart step. Going the other way, the funnel's own cart and checkout step URLs
forward to the native pages with a 301, so each overridden page has one
address and a funnel step view is never counted on the funnel slug. Funnel
links to those steps already return the native URL through
`Checkflow_Step::url()`, so a shopper follows the links, not the redirect.

### What changed

* `Checkflow_Repository::cart_override_funnel()` returns the first active
  funnel, in priority order, that has `override_cart` on and a cart step.
* `Checkflow_Resolver::resolve()` resolves the overriding funnel's cart step on
  the native cart page and marks the request as a native cart override, so
  `Checkflow_Router::maybe_render()` renders the standalone cart step in place.
  Native cart POSTs (quantity update, coupon) stay in the funnel cart step.
* `Checkflow_Step::url()` returns the native `/cart/` URL for a cart step of a
  funnel with `override_cart` on, as it already did for checkout.
* `Checkflow_Router::maybe_redirect_funnel_steps()` forwards the funnel's own
  cart and checkout step URLs to the native pages with a 301 when that funnel
  overrides the step type. It skips POST requests, previews and `cf_variant`.
  `/cart/` is never redirected.

### Checked

With a fresh cookie jar and with a cart line, `GET /cart/` returns 200 with the
funnel's standalone cart step in place. With a cart line, `GET /checkout/`
returns 200 with the funnel's standalone checkout. `GET /checkflow/main/cart/`
returns a 301 to `/cart/` and `GET /checkflow/main/checkout/` returns a 301 to
`/checkout/`. Updating the quantity and applying a coupon by POST to `/cart/`
each return 200 with the Checkflow cart step; the quantity changes and the
coupon notice shows inside the step.

## 71. 0.10.106 — the cart override has one owner

The checkout override was single-owner: saving a funnel with the takeover on
cleared the flag on every other funnel, and the editor asked for confirmation
before taking it from the current owner. The cart override was not: several
active funnels could keep `override_cart` on, and `cart_override_funnel()`
simply returned the first one in priority order, so which funnel served
`/cart/` depended on priority and on which funnels were active. The cart
override now works the same way as the checkout override.

### What changed

* `Checkflow_Repository::set_cart_override()` clears `override_cart` on every
  other funnel, matching `set_checkout_override()`. Both now share
  `set_override_flag()`.
* `Checkflow_Admin::save_funnel()` refuses a cart takeover from another funnel
  unless the save posts `settings[confirm_cart_takeover]`, and refuses an
  `override_cart` request from a funnel with no Cart step. A successful save
  with the takeover on calls `set_cart_override()` after the steps are saved.
* The WooCommerce cart card in Funnel settings now shows the takeover state,
  names the funnel that currently replaces the cart, and shows the
  confirmation switch "Take the cart takeover away from …", like the checkout
  card. `admin.js` validates the matching confirmation and the missing Cart
  step before submit.
* Health has a new `Cart override` check that fails on more than one active
  cart owner or on a flag with no Cart step, warns when no funnel replaces the
  cart, and passes with the owning funnel's name.
* Import clears `override_cart` as well as `override_checkout`, so an import
  can never take the cart from the live funnel.

### Checked

`php -l` is clean on the changed PHP files and `node --check` is clean on
`admin.js`. The harness proves that taking the cart over without the
confirmation is refused and keeps the flag off, that the confirmation saves
and clears the flag on the previous owner, that an import clears the cart
override, and that the editor renders the cart takeover state and confirmation
markup.
## 72. 0.10.107 — the template marketplace browser

The phase 4 marketplace had a catalogue loader but no front end to browse it:
the Funnels screen printed every template as one flat grid, with no search, no
categories and no way to tell a built-in starter from an add-on or a hosted
pack beyond a small “Catalogue” badge. The plugin now has Checkflow →
Templates, the plugin-side front end of the marketplace item. The hosted
service itself is still owned outside the plugin; a hosted pack is read through
the existing catalogue URL.

### What changed

* `Checkflow_Portability::templates()` marks each template with its source:
  `bundled`, `pack` (added by the `checkflow_funnel_templates` filter) or
  `catalogue`. Bundled starters carry a category (`checkout` or
  `lead-capture`). Catalogue entries may add an optional `category` string and
  `tags` list, which are sanitized and capped on import.
* `Checkflow_Portability::categories()`, `category_label()`, `source_label()`,
  `template_category()` and `filter_templates()` build the category list and
  narrow templates by search text, category and source. Search reads labels,
  descriptions, tags, funnel names and step titles, keys and types; every word
  must match. The filtering lives in the portability class so the screen and
  the harness use the same logic.
* Checkflow → Templates shows a search box, category and source selects, a
  result count, template cards with category and source pills, and an empty
  state with a clear-filters link. A catalogue status line points to Settings
  when the catalogue URL is missing or its last fetch failed.
* The Funnels screen no longer prints the whole grid. It links to the new
  browser through “Browse templates”, so there is one place to browse and
  import templates.

### Checked

`php -l` is clean on the changed PHP files. The harness proves that catalogue
categories and tags survive validation, that bundled/add-on/catalogue sources
are labelled, that search, category, source and combined filters return the
right templates, and that the Templates screen renders the filters and only
the matching cards.

## 73. 0.10.108 — WooPayments one-click charging

Post-purchase offers with “Charge the saved payment method after purchase”
were only charged automatically for Stripe orders; every WooPayments order
kept the extra item for the store to charge by hand. WooPayments orders now
get the same one-click flow as Stripe.

### What changed

* New `Checkflow_WooPayments_Charging` listener hooks
  `checkflow_charge_upsell` and `checkflow_reconcile_offer_charges`. It reads
  the saved payment method from `_payment_method_id` (or the customer's
  WooPayments token) and the customer from `_stripe_customer_id`, creates an
  off-session PaymentIntent through WooPayments's own server request classes
  with the same per-order/offer idempotency key, and stores the outcome in the
  shared `_checkflow_offer_charge` / `_checkflow_offer_charges` meta.
* The WooPayments listener uses the same rollback and order-note behaviour as
  Stripe: a definite decline or failed intent removes the offer, restores the
  order total and puts the offer back for another try; an ambiguous timeout is
  recorded as `unknown` and kept until the sweep replays it with the stored
  key or reads the PaymentIntent back. A processing intent is settled by the
  fifteen-minute sweep and by Health's manual button.
* Each charge record now names its `gateway`. The Stripe listener leaves
  WooPayments orders to the WooPayments listener, and its reconciliation skips
  WooPayments records; the WooPayments sweep handles its own records.
* The offer editor help text, Health's pending-charge card and the
  `docs/PLAN.md` offers note now mention both gateways. The filters
  `checkflow_woopayments_charge_enabled`, `checkflow_woopayments_gateway_ids`,
  `checkflow_woopayments_customer_id`, `checkflow_woopayments_create_intent`
  and `checkflow_woopayments_retrieve_intent` let a store configure or replace
  the WooPayments transport.

### Checked

`php -l` is clean on the changed PHP files and the harness proves a WooPayments
charge succeeds and records its note, a decline rolls the offer back and the
shopper can retry with a fresh idempotency key, a missing card fails without a
request, a processing charge settles as charged or rolls back when canceled,
and a timed-out charge stays unknown until the sweep replays it with the same
key.


## 74. 0.10.109 — PayPal one-click charging

Post-purchase offers with "Charge the saved payment method after purchase"
were charged automatically for Stripe and WooPayments orders only. PayPal
Payments orders now get the same one-click flow through the PayPal Orders v2
API.

### What changed

* New `Checkflow_PayPal_Charging` listener hooks `checkflow_charge_upsell`
  and `checkflow_reconcile_offer_charges`. It reads the saved vault id from
  `_payment_method_id` or the customer's PayPal payment token, gets an OAuth
  token from the store's PayPal client id and secret, creates and captures a
  PayPal order off-session, and stores the outcome in the shared
  `_checkflow_offer_charge` / `_checkflow_offer_charges` meta with
  `gateway => 'paypal'`.
* The listener uses the same rollback, order notes and pending-charge sweep as
  Stripe and WooPayments. A declined or failed charge removes the offer,
  restores the order total and puts the offer back for another try; an
  ambiguous timeout is recorded as `unknown` and kept until the sweep replays
  it with the stored idempotency key or reads the order back. A processing
  charge is settled by the fifteen-minute sweep and by Health's manual button.
* The Stripe listener leaves PayPal orders to the PayPal listener, its
  reconciliation skips PayPal records, and the offer editor, Health and PLAN
  notes mention all three gateways. Filters `checkflow_paypal_charge_enabled`,
  `checkflow_paypal_gateway_ids`, `checkflow_paypal_credentials`,
  `checkflow_paypal_payment_token`,   `checkflow_paypal_create_order` and
  `checkflow_paypal_retrieve_order` let a store configure or replace the
  transport.


## 75. 0.10.110 — Square one-click charging and the no-listener fallback

Post-purchase offers with "Charge the saved payment method after purchase"
now charge Square for WooCommerce orders too, and an order paid with a gateway
that has no listener is marked as unavailable with a clear note instead of
being left in the requested state.

### What changed

* New `Checkflow_Square_Charging` listener hooks `checkflow_charge_upsell` and
  `checkflow_reconcile_offer_charges`. It reads the Square customer id and card
  on file from `_wc_square_credit_card_customer_id` and
  `_wc_square_credit_card_payment_token` (or the customer's Square payment
  token), takes the access token from the Square plugin settings (or
  `checkflow_square_credentials`), and creates a Square payment with the card
  as `source_id` and `autocomplete` on. It stores the outcome in the shared
  `_checkflow_offer_charge` / `_checkflow_offer_charges` meta with
  `gateway => 'square'`.
* Square uses the same rollback, order notes and pending-charge sweep as
  Stripe, WooPayments and PayPal: a failed payment removes the offer and
  restores the order total, a pending or approved payment stays on the order
  until the sweep reads it back, and an ambiguous timeout is recorded as
  `unknown` and replayed with the stored idempotency key. Filters
  `checkflow_square_charge_enabled`, `checkflow_square_gateway_ids`,
  `checkflow_square_credentials`, `checkflow_square_payment_token`,
  `checkflow_square_create_payment` and `checkflow_square_retrieve_payment`
  let a store configure or replace the transport.
* New `Checkflow_Charging` runs last on `checkflow_charge_upsell` (priority
  99). If the order is still `requested` after every listener, it records the
  offer as `unavailable` with the payment method id, keeps the line item and
  adds an order note that names the gateway and says to charge the extra
  amount by hand. `Checkflow_Charging::listeners()` and `has_listener()` are
  the one registry used by the fallback and by Health.
* Health adds an “Offer one-click charging” check: an enabled online gateway
  with no listener is a warning that names it, while offline methods (`cod`,
  `cheque`, `bacs`, filterable through `checkflow_charge_offline_gateways`)
  need no listener. The pending-charge card and the manual settle button cover
  Square too, and the offer editor help text names all four gateways and the
  manual fallback.
* The Stripe listener no longer writes the unsupported-gateway record itself;
  it returns for non-Stripe orders and leaves that to the shared fallback.

### Checked

`php -l` is clean on the changed PHP files, `node --check` is clean on
`admin.js`, the translation template is regenerated, and the harness proves a
Square charge succeeds, a decline rolls the offer back and the shopper can
retry with a fresh idempotency key, a missing card fails without a request, a
pending Square payment settles as charged or rolls back when it fails, a
timed-out Square charge stays unknown until the sweep replays it with the same
key, and an order paid with a gateway that has no listener is marked
unavailable with an order note that names the gateway.

## 76. 0.10.111 — hosted catalogue pack and pack format

Phase 4's hosted template marketplace needed a public pack and a documented
format. The plugin now ships the public catalogue pack and reads pack-level
category labels, so the Templates source and category filters show remote
templates with readable categories.

### What changed

* New `catalogue/checkflow-templates.json` is the public version 1 catalogue
  pack: four remote starters (holiday gift checkout, subscription trial,
  wholesale order form and booking request) with categories and tags under
  the pack categories “Holiday sales”, “Subscriptions”, “Wholesale” and
  “Bookings”. It can be hosted as a static file and entered under Checkflow →
  Settings → Template catalogue.
* Version 1 of the pack format now accepts an optional top-level `categories`
  map (category key → readable label, up to 50 entries).
  `Checkflow_Portability::parse_catalogue()` sanitizes it and stores the
  matching label on each remote template as `category_label`. Built-in keys
  (`checkout`, `lead-capture`, `other`) keep their translated labels.
* New `Checkflow_Portability::template_category_label()` is used by the
  Templates category counts, filter search and template cards, so a remote
  template shows its pack category label in the category filter and on its
  card. Remote templates keep the `catalogue` source, so the source filter
  shows them.
* The full pack format is documented in `docs/template-pack-format.md`, and
  the Settings → Template catalogue help text mentions the `categories` map.

### Checked

`php -l` is clean on the changed PHP files, `node --check` is clean on
`admin.js`, `languages/checkflow.pot` is regenerated, and the harness proves
the shipped pack is valid, adds remote templates with the `catalogue` source,
shows its pack category labels in category counts, search and cards, filters
by category and source, renders the matching remote template on the Templates
screen and imports one as a draft.

## 77. 0.10.112 — Mollie one-click charging

Post-purchase offers with "Charge the saved payment method after purchase"
now charge Mollie orders too, through a recurring payment against the saved
Mollie customer and mandate.

### What changed

* New `Checkflow_Mollie_Charging` listener hooks `checkflow_charge_upsell` and
  `checkflow_reconcile_offer_charges`. It reads the Mollie customer id from
  the order (`_mollie_customer_id` / `mollie_customer_id`) or the customer’s
  `mollie_customer_id` user meta, the optional mandate id from
  `_mollie_mandate_id` / `mollie_mandate_id`, and the API key from the Mollie
  Payments for WooCommerce settings options
  (`mollie-payments-for-woocommerce_live_api_key` or
  `mollie-payments-for-woocommerce_test_api_key`, with the test-mode toggle).
  It creates a `POST https://api.mollie.com/v2/payments` payment with
  `sequenceType: recurring`, the saved `customerId`, the optional `mandateId`,
  the amount as a decimal string, and an `Idempotency-Key` header. The outcome
  is stored in the shared `_checkflow_offer_charge` / `_checkflow_offer_charges`
  meta with `gateway => 'mollie'`.
* Mollie uses the same rollback, order notes and pending-charge sweep as
  Stripe, WooPayments, PayPal and Square: a failed, canceled or expired payment
  removes the offer and restores the order total, a pending or open payment is
  settled by the fifteen-minute sweep or Health’s manual button, and an
  ambiguous timeout is recorded as `unknown` and replayed with the stored
  idempotency key. Filters `checkflow_mollie_charge_enabled`,
  `checkflow_mollie_gateway_ids`, `checkflow_mollie_credentials`,
  `checkflow_mollie_payment_token`, `checkflow_mollie_create_payment` and
  `checkflow_mollie_retrieve_payment` let a store configure or replace the
  transport. The default gateway id `mollie_wc_gateway` matches every
  `mollie_wc_gateway_*` gateway.
* `Checkflow_Charging::listeners()`, the fallback docblock, Health’s pending
  charge card and the offer editor help text name Mollie too. Health’s manual
  settle button covers Mollie charges.

### Checked

`php -l` is clean on the changed PHP files, `node --check` is clean on
`admin.js`, `languages/checkflow.pot` is regenerated, and the harness proves a
Mollie charge succeeds and records its payment id and order note, a decline
rolls the offer back and the shopper can retry with a fresh idempotency key, a
missing customer fails without a request, a pending payment settles as charged
or rolls back when canceled, a timed-out charge stays unknown until the sweep
replays it with the same key, and a gateway with no listener still gets the
unavailable fallback state.

## 78. 0.10.113 — P0 audit: privacy cleanup, uninstall and the SMS log

The audit plan in `docs/AUDIT-PLAN.md` starts with a clean baseline and a
static pass over privacy, uninstall and sign-in. Four real defects came out of
that pass; this release fixes them.

### What changed

* `Checkflow_Privacy::erase()` deletes the pending one-time code for the
  customer's phone. The code is a transient keyed by `md5( phone )`, so the
  eraser used to delete a user meta key (`checkflow_otp`) that no code writes
  and left the transient alone. It also sets `items_removed` only when a phone
  number or verification flag was actually stored, so an empty account no
  longer reports a removal.
* `uninstall.php`, with “Delete all Checkflow data” on, deletes the
  `checkflow_phone`, `checkflow_phone_verified` and legacy `checkflow_otp`
  user meta, and every `_transient_checkflow_*` / `_site_transient_checkflow_*`
  row. Pending codes, request throttles, the catalogue cache and the charge
  reconcile locks were left behind before.
* `Checkflow_Sms::send()` masks the one-time code in the `log` gateway outside
  `wp_get_environment_type() === 'local'`. The default gateway is `log`, so a
  store that had not configured SMS wrote every sign-in code to the
  WooCommerce log in clear text.
* `Checkflow_Auth::verify_otp()` writes `billing_phone` only when the customer
  has no billing phone yet, instead of overwriting one entered at checkout on
  every phone sign-in.

### Checked

`php -l` is clean on the changed PHP files. The harness reports 626 passed,
0 failed: the new cases prove that erasing a customer removes the phone meta,
the verification flag and the pending code, and that an empty account reports
nothing removed; every earlier case still passes. The flow checks pass (9 text,
5 layout, 15 links, 3 touch). `languages/checkflow.pot` is regenerated. The
remaining audit defects are listed in `docs/AUDIT-PLAN.md`.

## 79. 0.10.114 — UI/UX pass: unsaved-state tracking, translated confirm and editor labels

The browser pass over the five Checkflow screens (Funnels, Templates,
Statistics, Settings, Health) and the funnel editor found four real defects.
This release fixes them.

### What changed

* Adding a step, removing a step or repeating row, duplicating a variant,
  adding a segment rule and dragging a step to reorder it did not set the
  editor's “Saved” badge to “Unsaved changes” and did not arm the
  `beforeunload` guard. Those actions live in a different script block from
  the save state, so they now send a `checkflow:dirty` event that the journey
  workspace listens for.
* The confirm text for removing a step in the editor was a hardcoded English
  string. It now reads a translated `removeStep` string from `CheckflowAdmin`.
* The A/B variant name, traffic-weight number field and the “More overrides
  (JSON)” field had no programmatic label. They now have `aria-label`
  attributes.
* Icon-only remove buttons for bumps, offers, field mappings, form fields,
  prefill rules and branches had no accessible name. Each now has a
  `screen-reader-text` label (“Remove bump”, “Remove offer”, and so on).

### Checked

`node --check assets/js/admin.js` is clean, `php -l` is clean on
`includes/class-admin.php`, and the harness and flow checks pass.
`languages/checkflow.pot` is regenerated. Screenshots of all five screens
at desktop and 390 px width showed no horizontal overflow or clipped controls.

## 80. 0.10.115 — P4.9 secret fields are not printed back

The Settings screen printed the saved SMS API key, SMS secret, JWT shared
secret and AI API key into the input `value` attribute, although the AI copy
help text promised the key “is never printed back”. This release fixes D5
from `docs/AUDIT-PLAN.md`.

### What changed

* `Checkflow_Admin::screen_settings()` renders the four secret fields with an
  empty `value`. When a secret is stored the field shows the placeholder
  “Saved — leave empty to keep” and a “Remove the saved key” checkbox
  (`settings[remove_<key>]`). The account SID stays a text field; the other
  three stay password fields.
* `Checkflow_Admin::save_settings()` keeps the stored value for each secret
  when the posted field is empty and its remove checkbox is off. A new
  non-empty value is sanitized and saved as before; a ticked remove checkbox
  clears that secret only.
* `assets/css/admin.css` keeps the remove checkbox on one line inside a
  `.checkflow-grid` (`.checkflow-grid label.checkflow-check`).

### Checked

`php -l` is clean on `includes/class-admin.php` and `tests/harness.php`. The
harness adds section 79: the rendered Settings HTML contains none of the four
saved secret values, each field renders empty with a remove checkbox, an
empty field keeps the stored value, a new value replaces only its own key,
and a ticked remove checkbox clears only its own key. The pot template is
regenerated.

## 81. 0.10.118 — P3 close-out: keyboard drag paths, RTL and 360 px layouts

This release closes the last open UI/UX checks in `docs/AUDIT-PLAN.md`:
P3.4 (keyboard path for every drag action), P3.8 (RTL) and P3.9 (360, 768
and 1440 px on all five screens).

### What changed

* `assets/js/flow.js`: Alt+↑ / Alt+↓ on a focused flow box moves that step in
  the journey list through `checkflow:move-step`; a refused move reports the
  order rule and returns focus to the same box. After a link or Delete the
  focus returns to the box that was acted on, so several edits need no Tab
  trip. The keyboard help text in `Checkflow_Admin::screen_editor()` now names
  all three keys.
* `assets/js/admin.js`: moving a step with Alt+↑ / Alt+↓ in the journey list
  keeps focus on the same rail button and does not switch to the step view;
  the drag handle in a step card (already a focusable button) now answers
  ↑ and ↓ with the same move and keeps focus on the handle.
* `includes/class-admin.php`: the Funnels table and both Statistics tables
  are wrapped in `.checkflow-table-wrap` so a narrow screen scrolls the table
  inside its card. New flow strings `moved` and `blocked` are translated, and
  the drag handle label mentions the arrow keys.
* `assets/css/admin.css`: margins, borders and insets that were physical
  `left`/`right` are now logical (`margin-inline-start`, `margin-inline-end`,
  `margin-inline`, `inset-inline`, `border-inline-start`). The Statistics
  filters wrap and are allowed to shrink (`flex: 1 1 180px; min-width: 0`),
  `.checkflow-step__head` wraps, and `.checkflow-flow svg { direction: ltr }
  keeps the diagram's own left-to-right coordinates so card labels stay inside
  their boxes in an RTL locale.

### Checked

* Keyboard, in the browser: Alt+↑ on the last rail item moves the step and
  keeps focus on the rail button; ↑/↓ on the drag handle moves the step and
  keeps focus; a refused move shows the order rule. In the flow diagram:
  Alt+↑ moves the step and focuses its new box, a refused move keeps focus on
  the box and shows the rule, Enter then Enter links (`next_step` set) and
  keeps focus, Delete clears it and keeps focus, and the skip-choice dialog
  focuses its first button, closes with Escape and returns focus to the box.
* RTL: the five screens and the editor were loaded with the plugin container
  in right-to-left direction at 1280 px; no horizontal overflow or clipped
  label was measured. Screenshots of the editor step view, flow diagram,
  Statistics and Settings showed a mirrored layout. The first RTL screenshot
  showed the flow card labels drawn backwards and outside their boxes; the
  SVG direction rule fixed it and a bounding-box check confirmed every text
  sits inside its 216 px card.
* Width sweep: 360, 768 and 1440 px on Funnels, Templates, Statistics,
  Settings, Health and the editor. At 360 px the Funnels table scrolled
  inside its wrapper (no page scroll), and Statistics no longer scrolled the
  page (document width 345 px at a 360 px viewport). All other screens were
  clean at all three widths.

## 82. 0.10.119 — P1 runtime audit, part 1: schema, repository, resolver

First three P1 microtasks from `docs/AUDIT-PLAN.md`, each with harness
coverage in `tests/harness.php` §80–§82.

### P1.1 `Checkflow_Schema` (§80)

* `required_tables()` and `missing_tables()` list the six plugin tables.
  `maybe_upgrade()` now runs `install()` when the stored version is behind
  **or** any table is missing, so a dropped table is repaired at the current
  version. One `SHOW TABLES LIKE` query runs per request.
* Tests: upgrade from 1.0, 1.1 and 1.2 to 1.3.0, a real dropped-table repair
  (the recoveries table is renamed aside, recreated and restored), calling
  `activate()` twice (no second seeded funnel, no duplicate cron), and a
  file check that `uninstall.php` drops every required table behind the
  `delete_data` opt-in and clears options and crons.

### P1.2 `Checkflow_Models` / `Checkflow_Repository` (§81)

* **Defect fixed:** `save()` returned `null` for `status` when the caller did
  not send one, and the insert failed with “Column 'status' cannot be null”.
  It now defaults to `active`; an unknown status also becomes `active`.
* `update_settings()` now merges with the stored settings. Keyed arrays merge
  recursively and lists replace as a whole, so unknown keys are kept.
* `save_steps()` keeps unknown settings keys on every save (not only the
  auto-stop winner key), and accepts a step `id`. When the editor renames a
  step key, the row keeps its id and variants, so the unknown settings and
  variant ids survive. A key that collides with another step or another row
  in the same save gets a suffix. The editor renders a hidden `steps[i][id]`
  and sends it with the save.
* Tests: hydrate by id and slug, slug uniqueness, update keeps own slug,
  settings merge (nested keys kept, list replaced), unknown step settings
  kept, key rename keeps id/settings/variants, duplicate keys, delete clears
  steps and variants from cache, and checkout/cart overrides stay single
  owner without touching the other flag or other settings.

### P1.3 `Checkflow_Resolver` (§82)

* **Defect fixed:** a draft or archived funnel resolved by slug for any
  visitor, and a remembered cookie could resolve it too. `is_visible()` now
  requires `status === 'active'`, or a manager with preview on.
* Tests: entry step from settings, step by key, missing step leaves no step,
  step by page id through a singular query, draft hidden for a visitor and
  visible with `cf_preview=1`, native checkout and cart override steps, and
  priority tie-break (lower number wins, then lower id).

## 83. 0.10.120 — D6–D9 decisions and fixes

Harness §83 covers all four.

### D6 — Recovery rows with no email are matched by captured phone

`Checkflow_Privacy::recovery_phones()` collects the customer account phone
(`checkflow_phone`) and every phone captured on recovery rows with the
customer's email. Export now includes `email = ''` recovery rows whose phone
matches one of those numbers (and shows the captured email, phone and name
in the export item). Erasure deletes those rows too, before the account meta
and email rows are removed so the phone list is still available. A row with
a different phone is never matched.

### D7 — Order meta is kept on uninstall

Decision: `uninstall.php` deletes `_checkflow_step` post meta (page
assignments belong to the funnel editor), but keeps the order meta
`_checkflow_offer_charge` and `_checkflow_offer_charges`. Past orders must
stay readable after the plugin is removed. A comment in `uninstall.php` and
a harness check now lock this in; no data is deleted.

### D8 — `manage_checkflow` capability removed

Every Checkflow screen and handler already checks `manage_woocommerce`, and
a shop manager with that capability already has access, so the separate
capability was unused. `Checkflow_Schema::activate()` no longer adds it;
`remove_unused_capability()` removes it from the administrator role once
(option `checkflow_capability_cleanup`, run from `maybe_upgrade()` and
activation), and uninstall deletes that option. Administrators keep
`manage_woocommerce`.

### D9 — Settings save keeps unknown keys

No code change was needed: `save_settings()` builds the known keys and
`Checkflow_Settings::update()` merges them over `all()`. Harness §83 writes a
`future_setting_*` key into the option, saves the screen's fields and checks
the key is still stored.

## 84. 0.10.121 — P1.4 `Checkflow_Router` audit

Harness §84 covers the router's normal and failure paths.

### What changed

* `Checkflow_Router::maybe_flush_rewrites()` now owns the one-time rewrite
  flush after a plugin version change. It runs on `init` priority 99, after
  the funnel rules register, returns `true` when it flushed and `false` when
  the stored version already matches. The inline closure in
  `Checkflow_Plugin::boot()` is removed.
* `Checkflow_Router::is_bypassed_request()` covers `is_admin()`,
  `wp_doing_ajax()`, `wp_doing_cron()` and `REST_REQUEST`. Both the 301
  forward and the render decision use it.
* `Checkflow_Router::should_render()` holds the in-place takeover decision
  (a virtual step, or the native cart/checkout override on a GET or a step
  handoff, never on a WooCommerce order POST) so the paths are testable.
  `maybe_render()` calls it.
* `canonical()` also blocks the canonical redirect when only `cf_step` is
  present, so a funnel query var is not stripped.

### Checked

`php -l` is clean on the changed PHP files, `languages/checkflow.pot` is
regenerated, and the harness proves the query vars and pretty rules are
registered, the rewrite rules flush once per version, canonical redirects
stop for `cf_funnel` and `cf_step`, an override funnel's cart and checkout
steps forward with a 301 to the native URLs, and no forward happens without
the override flag or on preview, POST, AJAX or cron requests. It also proves
the render decision accepts a virtual step and the native checkout override,
refuses a missing step, a page-assigned step on its own page and a native
checkout order POST, renders a step handoff POST, blocks the Store API
checkout POST while previewing, and leaves plain requests and non-preview
requests alone.

## 85. 0.10.122 — P1.5 `Checkflow_Conditions` audit

Harness §85 covers every source, every operator, nested groups, the depth
guard, missing data, type coercion, invalid JSON, deleted segments and the
parity between the editor rule tester and the runtime.

### Defects fixed

* **D20 — customer rules read a missing path.** In `context()` the local
  `$customer` array was overwritten by `WC()->customer`, an object, so every
  `customer.*` source (`logged_in`, `role`, `phone_verified`, `orders_count`,
  `email_domain`) resolved to null whenever WooCommerce had loaded a
  customer. The WooCommerce customer is now read through its own
  `$wc_customer` variable for the geo values.
* **D21 — the editor rule tester always said the page expired.**
  `admin.js` sends the nonce in the `nonce` field, but `test_rule()` called
  `check_ajax_referer( 'checkflow_test_rule', false, false )`, which reads
  `_ajax_nonce` or `_wpnonce` only. The handler now reads `nonce`.
* **D22 — `between` from the builder compared single characters.** A
  builder row stored the value string (`100, 200`), and `compare()` read
  `$expected[0]` and `$expected[1]` (the characters `1` and `0`). The builder
  parser now stores both bounds as a list, `compare()` also accepts a comma
  string for stored rules, the classic checkout JS mirrors this, and the
  value placeholder reads “Min, Max” for `between`.
* **D23 — malformed and combined rule sets.** An `all`/`any`/`none` group
  whose value was not a list, a scalar rule in a group, or a non-empty
  string rule all matched everyone instead of failing. Only the first group
  present was evaluated, so `all` plus `any` silently ignored `any`. Every
  group present must now pass, and malformed shapes evaluate false; `null`,
  `''` and `[]` still mean “no rules”.
* **D24 — validation gaps.** `validate()` now rejects a non-list group, a
  scalar rule, a list item that is not an object, an unknown operator, and
  a `between` rule that does not give two values (a comma string or a two
  item list).

### Checked

`php -l` is clean on the changed PHP files, `node --check` is clean on
`admin.js` and `checkflow.js`, `languages/checkflow.pot` is regenerated, and
the harness proves each static source resolves in the runtime context (with
`customer.logged_in` matching the session), every operator matches and
rejects its case, zero/`"0"`/empty-string coercion, nested `all`/`any`/`none`
and combined groups, malformed rules and invalid JSON, the six-level depth
guard, missing paths and dotted-key precedence, deleted segment behavior
(`is` false, `is_not` true and flagged), builder `between` parsing, and the
rule tester's permission, nonce, empty, invalid JSON, unknown operator,
between, match, non-match and value responses with the runtime evaluator
returning the same answer.

## 86. 0.10.123 — P1.6 `Checkflow_Capture` audit

Harness §86 covers sanitization, GET/POST carry-over, session buckets, expiry,
prefill rules and values, tokens and the prefill cap.

### Defects fixed

* **D25 — prefill removed a literal backslash.** `lookup()` unslashed a raw
  GET/POST/cookie value, then `clean_value()` unslashed it again, and a
  session value was unslashed even though it was already clean. WordPress
  slashes are now removed once in `sanitize()` at depth 0 and raw request
  values in `lookup()`; `clean_value()` only sanitizes. Stored session
  values keep their backslashes.
* **D26 — a revisited step stayed in its old session position.** PHP keeps
  an existing array key in place when it is overwritten, so re-submitting an
  earlier step left an older step bucket as the newest source for rules and
  prefill. `remember()` now removes the key before setting it, so update
  order is the bucket order and the last 12 buckets stay the most recent.

### Checked

`php -l` is clean on the changed PHP file, `languages/checkflow.pot` is
regenerated, and the harness proves HTML tags are stripped, newlines and
booleans are handled, keys are cleaned, nesting and value length and key
count are capped, WordPress slashes are removed once, `request_data()` reads
GET on GET and POST on POST and drops control parameters, `remember()`
ignores empty keys and data, 13 buckets trim to 12 and a revisited bucket
becomes the newest, `session_data()` skips a non-array bucket, prefill
resolves query, POST, cookie and current-step and older-step session values
with the newest bucket winning, duplicate targets fill once, empty and
missing values are skipped, an unknown source falls back to query, an HTML
value never reaches prefill with tags, arrays are joined and cleaned, the
40-row cap holds, `value_for()` matches all selector shapes, and
`string_for_token()` reads dot paths, literal dotted keys, arrays, missing
and object values.

## 87. 0.10.124 — P1.7 `Checkflow_Forms` audit

Harness §87 covers form rendering, required controls, handoff tokens and
nonces, prefill and defaults, server-side show_if visibility, button
navigation, validation and error states, spam and duplicate guards.

### Defects fixed

* **D27 — required controls did not enforce a choice.** A required checkbox
  had no `required` attribute, and a required select showed no empty choice,
  so the browser submitted its first option. Both controls now enforce the
  requirement.
* **D28 — GET and explicit-target buttons lost their source step.** The
  browser navigation helper added `cf_from` only for POST, so a GET button
  handoff captured nothing and ran no branch. A GET form also replaces the
  action URL's query string, which lost `cf_funnel`/`cf_step` on plain
  permalinks; the form now repeats the route args as hidden inputs. An
  explicit-target `[checkflow_button step="…"]` now marks the current step
  as the data source instead of the target.
* **D29 — handoffs had no nonce, spam, duplicate or server validation.**
  Every rendered form and button now carries a fresh token and nonce; the
  receiving step verifies them, drops a filled honeypot silently, ignores
  the same token and data within 60 seconds, and validates required fields,
  email, URL, number, date and option values. An invalid submission returns
to the source step with a one-time flash, escaped values and per-field
  messages (with `aria-invalid`).
* **D30 — server-side show_if rules did not see field values.** The renderer
  evaluated rules without `field.*`, `data.*` or plain field names mapped to
  submitted data, so a matching field could render hidden. The context now
  maps all three forms and the same data drives required-field skipping.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves field cleanup and caps, options cap of
40, show_if operator check, form action/step marker, hidden token and nonce
verification and rejection for another step or token, required attributes,
select placeholder, escaping, sanitized query prefill, defaults, visible and
hidden show_if rows, GET route args, button config and GET/POST button
markup, explicit-target source, control fields excluded from captured data,
a valid handoff redirect and single branch email, capture without control
fields, duplicate rejection, honeypot rejection, bad-nonce error redirect
and flash, required/type messages, hidden required field skip, visible
required field error, changed data with the same token running again, and
the error flash shown once.

## 88. 0.10.125 — P1.4 `Checkflow_Router` follow-up

Harness §84 is extended with the remaining normal and failure paths for the
router: rewrite pattern matching, zero query vars, non-commerce steps, variant
URLs, page-assigned override steps, REST/admin bypass, native cart takeover,
self-redirect prevention and WooCommerce checkout POST markers.

### Defect fixed

* **D31 — canonical redirect guard ignored a `0` query var.**
  `Checkflow_Router::canonical()` tested the query vars for truthiness, so a
  funnel slug or step key of `0` was treated as absent and a canonical
  redirect could strip it. The guard now compares scalar values with the
  empty string, so `cf_funnel=0` and `cf_step=0` keep the request URL.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves existing query vars are kept while the
funnel and step vars are added, both pretty rule patterns match their paths
and reject a deeper path, canonical redirects stop for `cf_funnel`/`cf_step`
including `0`, the cart forward is a 301, non-commerce steps and variant URLs
do not forward, a page-assigned override step does not forward, an admin,
AJAX, cron or REST context is bypassed while a shopper request is not, the
native cart page renders in place and keeps a cart update POST, the native
checkout does not forward to itself, `wc-ajax` checkout POSTs and unknown
step handoffs stay on their page, and the preview guards and plain request
paths still pass.

## 89. 0.10.126 — P1.5 `Checkflow_Conditions` follow-up

Harness §85 is extended with every static source evaluated against its own
value, list and bounds operator edges, malformed nested groups, segment
cycles, more deleted-segment operators, missing-source validation and rule
tester parity for nested groups and oversized input.

### Defects fixed

* **D32 — `empty` ignored `false` and a float zero.** `compare()` treated an
  integer `0` as empty but not `false` or `0.0`, even though `is` coercing
  booleans and numeric values treats them alike. An empty cart subtotal or
  total, stored as float `0.0`, did not match “is empty”. Both values now
  count as empty; the string `"0"` still does not.
* **D33 — validation accepted a rule without a source.** A rule with an
  `operator` or `value` key but no `source` was accepted by `validate()` and
  then evaluated false. It is now rejected with “A rule needs a source.”

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves every operator matches and rejects,
list sources work with `is_not`, `in`, `not_in` and `not_contains`,
empty-needle `starts_with`/`ends_with`, inclusive and reversed `between`
bounds, empty array and null text coercion, `false`/`0.0` as empty while
true is not, malformed `any`/`none` children fail, six levels pass and a
seventh fails, a segment cycle stops at the guard, deleted segment behavior
for `is`, `is_not`, `not_in` and `contains`, missing/empty segment ids,
missing-source validation, oversized rule tester input, and nested `any`/
`none` parity between the editor tester and the runtime.

## 90. 0.10.127 — P1.6 `Checkflow_Capture` follow-up

Harness §86 is extended with bucket expiry, timestamp trimming, malformed
prefill rows, more control parameters, backslash values from every source,
duplicate-target fallthrough, current-step empty override, selector shapes
and token edge values.

### Defects fixed

* **D34 — captured step buckets had no expiry.** Data stayed in the
  WooCommerce session until the session ended, even across a long active
  session, so old answers could remain available to rules and prefill for a
  long time. `remember()` now records a timestamp for each bucket, and
  `session_data()` drops a bucket older than two days. The TTL is filterable
  with `checkflow_capture_ttl`; `remember()` also removes expired buckets and
  keeps the timestamp map aligned when the 12-bucket limit trims old rows.
  A bucket stored by an older version without a timestamp stays readable.
* **D35 — control parameters entered captured data.** `request_data()`
  dropped only five `cf_*` names, so `cf_skip`, `cf_debug`, `cf_variant`,
  `cf_notice`, `cf_offer`, `cf_do`, `cf_order`, `cf_resume` and
  `cf_refresh` could be stored as shopper data and appear in rules or
  tokens. These plugin control parameters are now skipped. A custom field
  that starts with `cf_` but is not a known control name is still kept.
* **D36 — malformed prefill rows could raise a PHP error.** `rules()` passed
  an array source, key or target to string functions. A non-scalar source
  row is now skipped and a non-scalar key or target is ignored, so valid
  rows beside it still resolve.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves every operator path and prior capture
check still passes, `remembered()` cleans the step key, the timestamp map
trims with the 12-bucket limit, an expired bucket is hidden from
`session_data()`, `remembered()` and prefill while a fresh bucket is read,
`remember()` removes expired rows and their timestamps, a legacy bucket
without a timestamp stays readable, malformed prefill source/key/target
rows are skipped without an error, extra control parameters are dropped on
GET and POST while a custom `cf_` field stays, backslashes survive query,
POST, cookie and session values, a duplicate target falls through when its
first rule is empty, an empty current-step answer overrides an older step
value, `value_for()` matches all selector shapes and skips a malformed row,
and `string_for_token()` handles zero, false and an empty string.

## 91. 0.10.128 — Browser check of the form handoff and option round-trip

A live funnel step with a form and button was opened in the browser to check
the form handoff end to end. Query prefill filled the email field. A POST
handoff accepted the token and nonce, captured the values and moved to the
next step. A GET handoff (after switching the step method in the editor)
submitted the fields, token and nonce in the URL and moved to the next step.
An empty submit was blocked by native validation and focused the email field
with the button still enabled. A tampered nonce returned to the source step
with the error summary, kept the entered values and issued a fresh token and
nonce; the error cleared on reload. A filled honeypot with a matching branch
rule stayed on the next step instead of firing the branch redirect.

While switching the step to GET in the editor, saving the step wiped the
radio field options because the stored options were an array rather than the
admin string shape. The step was restored to POST with its original choices.

### Defect fixed

* **D37 — editing a step could wipe array form options.** `form_field_row()`
  printed only string options, so a select or radio field whose options were
  stored as an array showed blank and was saved with no choices. The row now
  converts array options to `Label|value` lines, and `Checkflow_Forms::options()`
  parses `Label|value` items in a comma or newline list. Plain option labels
  behave as before and keep their label as the value.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves `Label|value` and plain options parse to
the expected values and labels, the admin field row renders stored array
options as editable `Label|value` lines, and all prior form and capture
checks still pass.

## 92. 0.10.129 — P1.8 `Checkflow_Branches`

Harness §88 is added with branch selection order and first match wins,
malformed rows, POST and GET webhook payloads and query encoding, payload
filter and action arguments, email tokens and default subject, email filter
arguments and non-array return, preview/admin/AJAX handoff suppression,
invalid handoff paths, resend fallback and invalid recipient, limit clamps,
and the Health screen forget action.

### Defects fixed

* **D38 — malformed branch fields and `cf_from` arrays could raise PHP
  errors.** Branch rows with array values for their URL, redirect, email,
  subject, body, label or method now skip the bad field or row. The admin
  branch parser applies the same scalar guards. An incoming `cf_from` array
  is ignored instead of passing an array to `sanitize_key()`.
* **D39 — a branch with an unsafe webhook scheme blocked later branches.**
  A row with only an `ftp://` or other non-http(s) URL was kept, matched,
  and then did nothing, so a later valid fallback branch never ran. The
  unsafe URL is now cleared before the empty-row check, and a row with no
  remaining destination is skipped.
* **D40 — `fire()` read a missing webhook method key.** A branch array without
  `webhook_method` raised an undefined array key warning. The method now
  defaults to POST.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves the branch order, first-match and
step-context rules, malformed branch row and admin parser guards, webhook
POST payload fields and custom payload merge, GET payload query encoding and
preserved query args, payload filter and action hooks, webhook failure
returns, email filter arguments and field changes, non-array filter failure,
step/funnel/data tokens and default subject/body, preview/admin/AJAX
suppression with no send or redirect, unknown source, malformed `cf_from`
and bad nonce failures, normal handoff send and redirect, forget action
capability, nonce, success and missing row, invalid resend recipient,
resend fallback summary and limit clamps, and all prior checks still pass.
Gate: 1045 passed, 0 failed; flow 9/5/15/3.

## 93. 0.10.130 — D37 follow-up: comma-separated editor options

`form_field_row()` rendered array options as newline-separated `Label|value`
lines in a single-line input. The browser removes newlines from a single-line
input value, so saving would merge adjacent choices. Array options now render
with `, ` between items, and the existing `Checkflow_Forms::options()` parser
still accepts both commas and newlines as before.

### Defect fixed

* **D41 — D37 follow-up: array options could merge on save.** The editor
  rendered array options with newlines in a single-line input. They now use a
  comma-separated line. The live editor for Harness forms 900 showed
  `Alpha|a, Beta|b` in the radio options field.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves the rendered options input has the exact
value `Alpha|a, Beta|b`, that value parses back to the same labels and values,
plain labels and `Label|value` pairs still parse in a comma list, all prior
checks still pass, and the live editor shows the comma-separated value.
Gate: 1047 passed, 0 failed; flow 9/5/15/3.

## 94. 0.10.131 — P1.9 `Checkflow_Step_Types`

Harness §89 is added for built-in and add-on type registration, duplicate
keys, malformed arguments, the `checkflow_step_types` filter, render
callback arguments and failures, and shared routing, conditions, variants
and view analytics for an add-on step.

### Defects fixed

* **D42 — malformed step type keys and labels could raise PHP errors.**
  `register()`, `exists()`, `uses_commerce()` and `renderer()` cast raw keys
to strings, so an array key warned or failed. Labels were cast the same way.
  Keys and labels now require scalar values. A `checkflow_step_types` filter
  that returns a non-array is ignored instead of adding a bogus type.
* **D43 — a duplicate add-on key replaced the first type.** Registering the
  same add-on key again silently took over the label and render callback.
  The second registration now returns false and keeps the first type.
* **D44 — a bad render callback could break the step.** A callback that threw
  an exception stopped the page, and a callback returning an array warned
  when cast to a string. Callback errors are caught and logged, and a
  non-scalar result becomes empty content.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean, the `.pot` is
regenerated, and the harness proves the built-in list and commerce flags,
key cleaning, registration and label stripping, empty/built-in/duplicate key
refusal, malformed label and render arguments, the types filter, invalid
filter return, non-callable callbacks, render callback arguments, merged
variant settings, `hide_default` and footer behavior, preview variants,
throwing and non-scalar callbacks, shared resolver and next-step routing,
show and skip conditions, variant assignment and view analytics, and all
prior checks still pass. Gate: 1071 passed, 0 failed; flow 9/5/15/3.

## 95. 0.10.132 — P1.10 `Checkflow_Variants`

Harness §90 is added for sticky assignments across requests and weight
changes, weight 0 and negative weights, weights that do not sum to 100,
UTC schedule parsing, malformed schedules, expired or future assignments,
preview ignoring schedules, auto-stop for new visitors only, and a closed
winner schedule falling back to open variants.

### Defects fixed

* **D45 — an empty or non-scalar schedule value returned the current time.**
  `schedule_timestamp('')` ran `strtotime(' UTC')`, which is now, so an empty
  boundary became the current moment instead of no boundary; non-scalar
  values raised an array-to-string warning. Empty text, non-scalars and
  unreadable text now return 0 without warnings.
* **D46 — malformed preview query values could select a variant.** An array
  `cf_variant` cast to 1 and an array `cf_preview` raised a warning. Both
  now require scalar values; a malformed preview flag or variant ID is
  ignored and the normal schedule applies.
* **D47 — a stored auto-stop winner was ignored for seven days.**
  `Checkflow_Stats::auto_stop()` only served a stored winner when its
  declared time was at least seven days old, so a fresh declaration was
  recomputed and a later traffic swing could replace the winner. A valid
  stored winner now serves immediately while its variant exists and its
  schedule is open; when its schedule closes, the open weighted variants
  run instead.

### Checked

`php -l` is clean on changed PHP, the `.pot` is regenerated, and the
harness proves sticky assignments, the weight rules, UTC schedule parsing
and boundaries, preview ignoring schedules and storing nothing, auto-stop
serving only new visitors, the stored winner staying authoritative after
a traffic swing, a closed winner falling back to open variants, and all
prior checks still pass. Gate: 1104 passed, 0 failed; flow 9/5/15/3.

## 96. 0.10.133 — P1.11 `Checkflow_Auth`

Harness §91 is added for password login, phone OTP send, attempts, expiry,
replay and rate limits, REST nonce checks, JWT verification, claims and
account mapping, SSO filters, login gate modes, verified-phone bypasses,
guest access, login screen rendering, redirect back and the REST verify
endpoint.

### Defects fixed

* **D48 — malformed auth inputs and JWT claims could raise PHP warnings.**
  Non-scalar phones, codes, tokens, login credentials and redirect targets,
  a non-array provider filter, nested provider values, non-string JWT
  algorithm headers and non-scalar subject claims are now rejected or
  ignored. A non-numeric JWT `nbf` or `exp` claim is rejected.
* **D49 — an OTP could stay valid past its time limit.** Attempts refreshed
  the transient with at least 60 seconds and `verify_otp()` trusted the
  cache instead of its stored start time. The stored time limit is now
  checked on every verify, expired codes are deleted, and the transient is
  never extended past the limit.
* **D50 — a failed SMS send left a pending OTP stored.** The transient was
  written before delivery. It is now written only after the SMS succeeds,
  so a delivery error stores no code.
* **D51 — password login did not set the current user in the same request.**
  `password_login()` called `wp_signon()` and returned, so current user data
  stayed stale until the next request. It now calls `wp_set_current_user()`
  after a correct password.

### Checked

`php -l` is clean on changed PHP, the `.pot` is regenerated, and the harness
proves the auth config modes, provider filtering, guest and optional access,
logged-in bypass, verified-phone gate and admin bypass, login screen
guest links, correct and wrong password login by username, phone and email,
OTP send and response, hashed storage, wrong-code attempts, lockout, expiry,
replay, SMS failure, phone and IP rate limits, REST nonce checks and OTP
callback, JWT format, algorithm, signature, expiry, `nbf`, issuer, audience,
subject and phone provisioning paths, SSO success, error and missing-provider
paths, login redirects and safe redirect rejects, the REST verify endpoint,
and all prior checks still pass. Gate: 1205 passed, 0 failed; flow 9/5/15/3.

## 97. Calendar-aware date fields (0.10.134, P1.12)

Date fields now accept a **calendar** (`gregorian`, `persian`, `hijri`,
`chinese`), a **picker library** (`native` or `checkflow`) and a Checkflow
picker **style** (`classic`, `compact`, `dark`). The new
`includes/class-calendar.php` engine also exposes the
`checkflow_date_pickers` filter so a plugin can add another picker library
and its styles.

### Storage vs. display

The stored value is always the standard ISO date (`YYYY-MM-DD`). Calendar
conversion happens only for display and for parsing a picked calendar date:

* `Checkflow_Calendar::format_iso()` converts a stored date to the chosen
  calendar for rendering (Chinese leap months show as `YYYY-MML-DD`).
* `Checkflow_Calendar::to_standard()` converts a picked calendar date back
  to standard ISO before validation or saving.
* Persian uses the Jalali algorithm, Hijri uses the civil tabular algorithm,
  and Chinese uses the 1900-2100 lunar table. No PHP extension is required.
* A non-Gregorian calendar forces the built-in Checkflow picker because a
  browser date input only offers the Gregorian calendar.

### Reflected in features

* Form builder rows (`Checkflow_Admin::form_field_row()` and
  `parse_form_fields()`) offer the three selects and store resolved values;
  `Checkflow_Forms` renders either a native date input or the calendar
  picker markup.
* Custom checkout date fields accept the same keys in `field_rules.custom`,
  pass `data-cf-date` / calendar / picker / style attributes to Classic
  checkout and the Checkout block, and `save_custom_fields()` normalizes a
  posted calendar date to ISO.
* `assets/js/date-picker.js` carries the same calendar conversions, builds
  the popup calendar grid (with Chinese leap-month toggle), writes the ISO
  value back to the field, and enhances standalone `data-cf-date` inputs.
* `assets/css/checkflow.css` styles the classic, compact and dark popups
  with logical properties for RTL.

### Defects fixed

* None from prior work; the new tests cover the conversion and rendering
  paths.

### Checked

`php -l` is clean on changed PHP, `node --check` is clean on the new script,
the `.pot` is regenerated (1119 strings), and harness section 92 covers
calendar conversion roundtrips and leap months, picker and style
resolution, the date picker filter, form field normalization, custom and
native date rendering, ISO validation, admin row and parser output, custom
checkout and block attributes, and standard-date saving.

## 98. Date picker browser check fixes (0.10.135)

Checked the date picker in a real browser on a form date field and a custom
checkout date field: opened the popup, picked dates, switched between the
Gregorian, Persian, Hijri and Chinese lunar calendars, and looked at the
classic, compact and dark styles at desktop and phone widths. Values stayed
standard ISO in the field and converted only for display and picking.

### Defects fixed

* Theme `button:hover` and `button:focus` rules (Hello Elementor's
  `button:hover { background: #c36 }` for example) outranked the
  single-class picker rules. The display button, month arrows, leap toggle
  and footer links turned the theme colour on hover or focus. Picker button
  rules are now scoped under `.checkflow-date`, the theme focus box-shadow
  is cleared, and the picker sets its own hover states in every style.
* Chinese lunar month navigation returned to the regular month from a leap
  month instead of moving forward, and skipped the leap month going forward.
  Navigation now moves regular month → leap month → next month and back,
  and stops at 1900–2100. The popup title and the chosen-date label mark the
  leap month (for example `1 Leap Month 6 2025`).
* Clicking a month arrow or the leap toggle re-rendered the popup, detached
  the clicked button, and the outside-click handler then closed the popup.
  Those handlers now stop the click from reaching the outside-click check.
* Date inputs rendered after page load (such as Checkout block fields) were
  never enhanced, and already-bound fields could be bound twice. A guarded
  observer now runs `init()` when new nodes appear.

### Checked

Browser check at 1280×900 and 390×844 on real form and classic-checkout
fields: popup opens, date picks write ISO (Persian `15 Dey 1405` stores
`2027-01-05`; Chinese leap `Leap Month 6 2025` stores `2025-07-25`), styles
render and no page overflow appears. `node --check assets/js/date-picker.js`
is clean, the `.pot` is regenerated, and the full gate passes.

## 99. Custom checkout field editor (0.10.136)

Custom checkout fields (`field_rules.custom`) could only be added or edited
in the advanced field rules JSON box, so changing a date field's calendar,
picker library or style needed a hand-written JSON edit.

### What changed

* The **Checkout fields** section now has a **Custom fields** repeater with
  rows for field key, label, type (text, long text, select, checkbox,
  number, phone, email, date), placeholder, options for select fields and
  required. Every row also has **Calendar**, **Picker library** and
  **Picker style** selects, prefilled from `Checkflow_Calendar::resolve()`,
  so date fields can use any calendar and picker style without the JSON
  box. The row notes that dates always save `YYYY-MM-DD` and that
  non-Gregorian calendars use the Checkflow picker.
* `parse_field_rules()` reads the rows through `parse_custom_field_row()`
  (keys get the `checkflow_` prefix, invalid types fall back to text,
  select options parse `Label|value` or plain items, date rows store
  resolved calendar/picker/style). A row wins over a JSON custom field
  with the same key; custom fields written only in JSON are kept as before
  and are offered to conditional field rules. `section_fields()` now passes
  the field rules (not the whole step settings) to
  `Checkflow_Fields::conditional_fields()`, so custom fields appear in the
  “Show or hide a field conditionally” picker.
* `section_json()` now prints only the part of `field_rules` the rows do
  not already show (`field_rules_remainder()`) so custom fields and the
  other row-managed keys are not duplicated in the JSON box.

### Defects fixed

* None from prior work; the new rows replace the JSON-only path.

### Checked

Harness section 93 covers the custom field row selects, the Checkout
fields section rows and add button, the advanced JSON remainder, and
saving rows: resolved Persian/dark date settings, select option parsing,
invalid type fallback, JSON extras kept, JSON duplicates overridden and a
conditional rule naming a row-defined custom field. The `.pot` is
regenerated and the full gate passes.

## 100. Calendar dates on the order: ISO storage and calendar display (0.10.137)

Checked the full save and display path for custom checkout date fields and
form date fields in the Persian, Hijri and Chinese lunar calendars. The
picked date is written to the field as `YYYY-MM-DD` and the order meta keeps
that standard ISO date; the calendar is used only to display the saved value.

### What changed

* `Checkflow_Fields::normalize_custom_value()` is now the one place a custom
date value is normalized for storage: an ISO value stays as it is and a
picked calendar date is converted with `Checkflow_Calendar::to_standard()`.
  `save_custom_fields()` and `mirror_block_value()` both use it, and the
  Checkout block field's sanitizer uses it too, so the Additional Fields API
  stores the standard date as well as the mirrored `_checkflow_<key>` meta.
* The date picker now writes through the native input value setter before
  firing `input` and `change`, so React-controlled Checkout block fields see
  the picked ISO date; `input` and `focus` events also refresh the display
  button, and opening the popup refreshes it from the current input value.
* The order edit screen (`woocommerce_admin_order_data_after_order_details`)
  and customer order details (`woocommerce_order_details_after_order_table`)
  now show the step's custom checkout fields through
  `order_field_rows()` / `render_admin_order_fields()` /
  `render_order_fields()`. Date fields show the saved ISO value converted
  back to the field's calendar (`format_iso()`), including Chinese leap
  months, while the stored order meta stays `YYYY-MM-DD`.
* The order's field rules come from its stamped Checkflow step/variant
  (`config_for_order()`), falling back to the active checkout config.

### Defects fixed

* Checkout block dates were mirrored without calendar conversion, so a
  picked calendar date could reach `_checkflow_<key>` unconverted.
* The picker updated `input.value` directly, which React's value tracker can
  ignore, so the block checkout could miss the picked date.
* Saved custom checkout dates were never shown on the order screens.

### Checked

Harness section 94 saves Persian, Hijri and Chinese lunar picks (regular and
leap month) on orders and checks the stored meta is ISO, the admin and
customer order screens show each saved date in its chosen calendar, the
block sanitizer and `mirror_block_value()` convert to ISO, and form date
fields keep the ISO value while displaying Persian, Hijri and Chinese dates.
The `.pot` is regenerated and the full gate passes.

## 101. Checkout fields custom rows browser check (0.10.138)

Checked the Checkout fields section of the step editor in a browser at
1280×900 and 390×844: existing custom field rows, the Calendar, Picker
library and Picker style selects, the Required checkbox, and the Add custom
field button. Add custom field appended a row with fresh `cf1` form names,
no horizontal overflow appeared at either width, and the date selects kept
their saved values (Persian / Checkflow calendar / Classic).

### Defects fixed

* `.checkflow-repeater-row label` forced `flex-direction: column`, which
  outweighed `.checkflow-check` and stacked the Required checkbox above its
  label (centered and stretched). `.checkflow-repeater-row label.checkflow-check`
  now uses the same inline row layout as `.checkflow-grid label.checkflow-check`.

### Checked

Browser check at desktop and phone widths with the admin step editor open;
the `.pot` is regenerated and the full gate passes.

## 102. Checkout block calendar dates browser check (0.10.139)

Checked Persian, Hijri and Chinese lunar dates on the native Checkout block
in a browser. A temporary active funnel mapped one checkout step to the
WooCommerce checkout page so the native block rendered with three required
date fields: Persian / Checkflow / Classic, Hijri / Checkflow / Classic and
Chinese / Checkflow / Classic. Picking 15 Dey 1405, 10 Rajab 1448 and
15 Month 11 2026 wrote `2027-01-05`, `2026-12-20` and `2026-12-23` to the
block inputs, and placing the order saved those standard ISO dates in
`_checkflow_<key>` and `_wc_other/checkflow/<key>`. The order also received
the Checkflow funnel, step, variant and session meta. The admin order edit
screen, the customer order received page and the customer view-order page
each showed one Checkout fields panel with the chosen calendar displays
`1405-10-15`, `1448-07-10` and `2026-11-15`.

### Defects fixed

* Block date controls collapsed to 24 px and their labels overlapped the
  control, because `.wc-block-components-text-input` has `line-height: 0` and
  a floating label. `checkflow.css` now gives the block date button the
  block input height (50 px), padding and radius, always floats its label to
  the top and resets the zero line height for the picker popup.
* Block orders were not stamped: `stamp_order` was only hooked on the classic
  checkout action. It now also runs on
  `woocommerce_store_api_checkout_update_order_from_request`, so block
  orders get `_checkflow_funnel_id`, `_checkflow_step_id`,
  `_checkflow_variant_id` and `_checkflow_session` and `config_for_order()`
  can find their saved custom fields.
* The customer order details page listed the raw ISO values a second time in
  WooCommerce's Additional information list. Filtering
  `woocommerce_filter_fields_for_order_confirmation` now hides the plugin's
  block fields only for `CheckoutFieldsFrontend::render_order_other_fields`;
  emails and other contexts keep the fields.
* The admin order screen listed the raw ISO values in the shipping address
  box after WooCommerce's own filter added them. A later
  `woocommerce_admin_shipping_fields` filter removes the plugin's
  `checkflow/...` and `_wc_other/checkflow/...` keys while Checkflow's
  Checkout fields panel shows the chosen calendar dates.
* Block date fields ignored the configured placeholder and passed an invalid
  `placeholder` field attribute. They now pass `data-date-placeholder` from
  the field's `placeholder` setting, so the picker button shows “Choose a day”.

### Checked

Harness section 95 covers the block date placeholder attribute, both duplicate
filters and the Store API stamp hook plus `stamp_order()` writing the order
meta. A real browser placed a new block order through the picker, and the
customer order received page, customer view-order page and admin order edit
screen each showed only the chosen calendar dates. The `.pot` is regenerated
and the full gate passes.

## 103. Custom checkout fields stay on the admin order screen (0.10.140)

Reviewed the custom checkout field display on order screens. The admin order
screen keeps the Checkflow fields panel (`render_admin_order_fields()` on
`woocommerce_admin_order_data_after_order_details`) and its
`woocommerce_admin_shipping_fields` filter that removes the duplicate raw
values from the address box. The customer order details hook
(`render_order_fields()` on `woocommerce_order_details_after_order_table`) is
removed, together with `render_order_fields()` and the
`filter_block_confirmation_fields()` filter on
`woocommerce_filter_fields_for_order_confirmation`. That filter only existed
to hide WooCommerce's Additional information list while the Checkflow
customer panel repeated the same fields; without the panel it would hide the
fields completely. Customer order details now keep WooCommerce's default
output, and emails and other contexts are untouched. The change stays
focused on the admin order screen.

### Checked

Harness section 95 checks the admin display hook is active and the customer
order details hook and confirmation filter are not registered. The `.pot` is
regenerated and the full gate passes.

## 104. Custom checkout fields in order emails and invoices (0.10.141)

Custom checkout fields now use the same `order_field_rows()` display path in
Checkflow order emails and invoices. Date fields show the saved ISO date in
the calendar chosen for the field, including Chinese leap months.

### What changed

* `Checkflow_Fields::render_email_order_fields()` is hooked on
  `woocommerce_email_order_meta`. It prints a "Checkout fields" section in
  HTML emails and plain text lines (`Label: display`) in plain text emails.
* The `[checkflow_invoice]` shortcode now prints the same Checkout fields
  section after the totals.
* The server-side invoice PDF now prints the same Checkout fields section
  after the totals, using the bundled font shaping path.

### Checked

Harness section 94 checks both plain text and HTML email output. The invoice
PDF test still passes. The `.pot` is regenerated and the full gate passes.

## 105. Calendar and date picker localization options (0.10.142)

Date fields now carry four localization options next to the calendar, picker
library and picker style controls. They apply to form date fields and custom
checkout date fields in the classic checkout and the Checkout block.

### What changed

* **Picker language** (`lang`): site language, English, Persian, Arabic or
  Chinese. It picks the weekday names, month names and picker labels from a
  built-in table in `Checkflow_Calendar::names()`, so a field can show Persian
  or Chinese names on an English site. The site choice keeps the WordPress
  locale strings.
* **Digits** (`digits`): Latin, Persian or Arabic. Display, picker cells,
  headers and saved date output use the chosen digit set; the stored value
  stays ASCII `YYYY-MM-DD`.
* **Week starts on** (`week_start`): site setting, Sunday, Monday or
  Saturday. The site choice follows the WordPress Start of week option. The
  picker header and grid rotate to the chosen day.
* **Date display** (`format`): default, numbers or month name. The default
  keeps the previous behavior: month name in the picker button and numbers
  when a saved date is shown. Numbers shows `YYYY-MM-DD` (with `L` for a
  Chinese leap month) in the picker too; month name shows `15 Dey 1405` on
  order screens, emails and invoices as well.
* `Checkflow_Calendar::resolve()` returns the four resolved keys and
  `resolve_field()` reads them from a field config. A custom language, digit
  set or explicit first day of the week switches a Gregorian native field to
  the Checkflow picker, because a browser date input always follows the
  browser locale.
* `format_iso()` accepts the language, digits and format options. Saved custom
  fields keep using `custom_field_display()`, so the admin order panel, order
  emails and invoices share the same localized output.
* The admin form field row and custom checkout field row have the four
  selects through `Checkflow_Admin::calendar_local_selects()`; the form and
  custom field parsers store the resolved keys.
* `js_config()` now sends per-language names and digit maps to
  `date-picker.js`, which reads `data-lang`, `data-digits`,
  `data-week-start` and `data-format` from each field.

### Checked

Harness section 96 covers the option lists, fallback values, default native
picker, picker forcing, localized numeric and month-name output, picker
config locales and digits, both admin rows, parser output, custom field
attributes and display, block attributes, form render attributes and classic
checkout attributes. `php -l` and `node --check` are clean, the `.pot` is
regenerated and the full gate passes.

## 106. Date localization browser check and Chinese numerals (0.10.143)

Checked the localization options in a real browser on a form date field and
on classic checkout and Checkout block custom date fields at desktop and
phone widths: picked Persian, Arabic and Chinese language and digits, a
Saturday week start and month-name display, then confirmed the saved value
stays `YYYY-MM-DD`. A Chinese digit option was added so the Chinese field
can use Chinese numerals too.

### What changed

* **Chinese digits**: `Checkflow_Calendar::digit_sets()` now offers `chinese`.
  Years use digit-by-digit numerals (二〇二六) and months and days use proper
  Chinese numerals (十一月, 十五) through `chinese_number()` in PHP and
  `chineseNumber()` in `date-picker.js`. Chinese month names in the picker
  use the same numerals (一月 … 十二月), and the picker title, day cells,
  button text and saved date output all follow the chosen digits.
* The picker no longer converts a whole title string digit by digit; each
  number is formatted by `localize_number()` / `numberText()` with its kind
  (year or day).

### Defects fixed

* The first Chinese digit pass rendered month 11 as “一一月” and day 15 as
  “一五” because every number was converted digit by digit. Chinese months
  and days now use the correct numerals.

### Checked

Browser check at 1280×900 and 390×844: the form date fields, classic checkout
fields and Checkout block fields showed the chosen language, digits, Saturday
week start and month-name display, and each picked date saved as `YYYY-MM-DD`
in the field, the order meta and the block additional field meta.
`php -l`, `node --check`, the `.pot` and the full gate pass (harness section
96 covers the new Chinese numeral cases).

## 107. Saved order date display across order screens (0.10.144)

Opened saved orders with custom Persian, Hijri and Chinese lunar date fields
(classic order meta and Checkout block additional field meta) and checked the
admin order edit screen, customer order details, order emails and the invoice
(HTML shortcode and server-side PDF).

### What changed

* Customer order details show the saved custom checkout fields again through
  `render_order_fields()` on `woocommerce_order_details_after_order_table`,
  using the same `order_field_rows()` display path. Date fields show the saved
  date in the chosen calendar.
* `filter_block_confirmation_fields()` on
  `woocommerce_filter_fields_for_order_confirmation` hides Checkflow block
  fields from WooCommerce's Additional information list on customer order
  details, order emails and block order confirmation while the Checkflow panel
  or email section shows the localized values. Other plugins' fields and other
  contexts keep their fields.
* Invoice PDF field rows use `order_field_rows( $order, true )`. A Chinese
  display falls back to numeric lunar dates with Latin digits because the
  bundled PDF fonts have no Chinese glyphs.
* Invoice PDF paragraphs use the first strong character of each line as the
  base direction through `Checkflow_PDF_Text::direction()`, so a Latin label
  with a Persian or Hijri date stays left to right.

### Defects fixed

* Customer order details did not show classic order custom fields at all, and
  Checkout block orders showed raw `YYYY-MM-DD` values in WooCommerce's
  Additional information list.
* Checkout block order emails printed the raw ISO dates a second time in
  WooCommerce's Additional information section next to the localized Checkflow
  section.
* Invoice PDFs split the field label around localized Persian and Hijri date
  values, and Chinese month names and numerals printed as empty boxes.

### Checked

A saved order of each kind was loaded on the test site: the admin order edit
screen, the My Account view-order page, the customer processing and new order
emails (HTML and plain text), the invoice shortcode and the invoice PDF. The
admin screen, customer details, emails and HTML invoice show `۱۵ دی ۱۴۰۵`,
`١٠ رجب ١٤٤٨` and `十五 十一月 二〇二六`; the PDF shows the Persian and Hijri
dates and `2026-11-15` for the Chinese lunar date. Harness sections 94, 95 and
96 cover the customer order display, the block confirmation filter, the PDF
Chinese fallback and the localized display. `php -l`, `node --check`, the
`.pot` and the full gate pass.

## 108. WooCommerce thank-you page actions on the Checkflow thank-you step (0.10.145)

Third-party plugins often print content on the WooCommerce thank-you page
through its template actions. The Checkflow thank-you step had its own markup
and did not run them, so that content never showed.

### What changed

* `Checkflow_Steps::thankyou_content()` now runs the WooCommerce thank-you
  template actions for the order: `woocommerce_before_thankyou` at the top of
  the step content, then `woocommerce_thankyou_{payment_method}` and
  `woocommerce_thankyou` after the order details.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 97
covers the three actions, the order ID they pass and their output on the step.

## 109. Checkout block order confirmation page with localized date fields (0.10.146)

A saved Checkout block order with custom Persian, Hijri and Chinese date fields
was loaded on the order confirmation page, the customer order details page and
the Checkflow thank-you step.

### What changed

* `Checkflow_Steps::thankyou_content()` removes WooCommerce's core
  `woocommerce_order_details_table` callback from `woocommerce_thankyou` while
  the thank-you actions run, then adds it back. WooCommerce hooks that callback
  on `woocommerce_thankyou`, and the step already prints the order details
  itself (with downloads only when the order has some), so the 0.10.145 actions
  printed the order details and the Checkflow fields twice.

### Defects fixed

* The Checkflow thank-you step printed the order details table and the
  localized Checkflow fields panel twice after 0.10.145.

### Checked

The Checkout block order confirmation page, the My Account view-order page and
the Checkflow thank-you step show `۱۵ دی ۱۴۰۵`, `١٠ رجب ١٤٤٨` and
`十五 十一月 二〇二六` once each, with no raw `YYYY-MM-DD` values and no
Additional information list. Harness section 97 checks the single order details
table and the restored core hook. `php -l`, `node --check`, the `.pot` and the
full gate pass.

## 110. Calendar localization and order display review cleanup (0.10.147)

Review of the uncommitted calendar localization and order display work:
removed unused code and repeated help text, and kept date settings only on
date fields.

### What changed

* Form field parsing in `Checkflow_Forms::fields()` and
  `Checkflow_Admin::parse_form_fields()` stores calendar and localization
  keys only for date fields, not for every field type.
* Removed the unused `data-date-label` date attribute from classic checkout
  fields and the unused `Checkflow_Calendar::iso_from_parts()` helper.
* The date label attribute text is still translated where it is used: the
  picker labels and the form date button placeholder.
* The date field help sentence in the step editor moved from every field row
  to one sentence above the form fields list and into the existing custom
  fields description.
* The date picker uses the same `checkflow-date__native` class for inline
  inputs, so the extra `--inline` class and CSS selector are gone, and the
  duplicate Escape key listener on the popup is removed.
* Calendar month tables in `Checkflow_Calendar::names()` use keyed label
  arrays and share the Latin month name lists.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass.

## 111. Per-variant builder pages (0.10.148)

Each A/B variant can pick its own WordPress page as its design, built with any
page builder (Block editor, Elementor, Beaver Builder and so on). The step page
remains the fallback, so a variant with no page (or a deleted page) uses the
step page or the Checkflow shell.

### What changed

* `Checkflow_Variant` settings store `page_id`. `Checkflow_Step::page_id_for()`
  returns the variant page when it exists and the step page otherwise;
  `uses_page()` and `variant_uses_page()` match a page to its step.
* `Checkflow_Repository::step_for_page()` and
  `Checkflow_Funnel::step_for_page()` map a variant page to its step, checking
  step pages before variant pages in active funnel priority order.
* `Checkflow_Router::maybe_redirect_variant_page()` sends a GET visitor to the
  page that designs the assigned variant (302, preserving preview/variant query
  args), and `should_render()` leaves a builder page that designs a variant to
  WordPress and `[checkflow_step]`.
* The step editor's variant row has a “Page design (optional)” page selector.
  Saving stores the integer in variant settings and removes it when empty.
  Duplicating a variant copies the selected page. The AI variant writer and
  the JSON overrides keep working.
* `Checkflow_Health::pages()` validates step pages and variant pages (exists,
  published, checkout form or shortcode for checkout steps).
* Export carries variant pages through variant settings; import keeps a variant
  page only when that page exists in the target store.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section
111 covers variant page resolution, the singular resolver, the step-page
fallback and a deleted variant page.

## 112. Open in builder and Create draft page on the editor step (0.10.149)

The funnel editor could pick an existing page for a step, but a merchant had
to leave the editor to create a page, add `[checkflow_step]` and come back.

### What changed

* The step card's page field now has an **Open in builder** link for the
  selected page and a **Create draft page** button. Both sit inside the step
  card so the merchant stays on the funnel screen with unsaved changes intact.
* `Checkflow_Admin::create_page()` (AJAX `checkflow_create_page`, nonce and
  `manage_woocommerce` checked) creates a draft page titled “{step title} —
  step page” with content `[checkflow_step]` (filter
  `checkflow_new_step_page_content`) and returns its id, title and builder
  URL. The script adds it to the step page selector, selects it and marks the
  funnel dirty; saving the funnel keeps the assignment.
* `Checkflow_Admin::builder_url()` uses the Elementor editor URL (when
  Elementor is active and the page is built with it, or the page is fresh),
  the Beaver Builder edit URL (same rule), or the WordPress edit link. The
  `checkflow_page_builder_url` filter can replace the URL for any other
  builder.
* `Checkflow_Admin::page_select()` replaces `wp_dropdown_pages()` for the step
  page field. It lists draft, pending and private pages as well as published
  pages and adds `data-builder-url` to every option, so the link follows the
  selected page. The variant page selector now includes the same statuses.
* `assets/js/admin.js` handles the AJAX create action, rebuilds the Open in
  builder link when the selector changes, and clears the link when the step
  falls back to Checkflow rendering. `assets/css/admin.css` lays out the
  actions and status message with logical properties.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
checks the draft page option, the builder URL attribute, both actions and the
`checkflow_page_builder_url` filter. The editor controls were not clicked in a
browser.

## 113. Faster step page lookup (0.10.150)

`Checkflow_Repository::step_for_page()` loaded every active funnel with its
steps and variants on every singular page view to match page ids. That made
ordinary page views pay for all funnel data.

### What changed

* Step pages are checked first with one direct SQL query ordered by funnel
  priority, step position and step id. If a step page matches, the lookup
  loads only that step's funnel.
* Variant pages are searched only when no step page matched. A SQL query finds
  variant rows whose settings contain `"page_id":{id}` followed by a comma or
  closing brace, ordered by funnel priority, then the candidate steps are
  loaded and `variant_uses_page()` confirms the exact top-level value. This
  keeps step pages ahead of variant pages and stops a nested `page_id` key
  from matching.
* An unassigned page now takes two queries and loads no funnel model.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
covers step-page precedence over a variant page from a higher-priority funnel
and the two-query lookup for an unassigned page.

## 114. Draft pages fall back until published (0.10.151)

A step page or variant page with status draft (or pending or private) was still
treated as a live design. Creating a draft page and picking it could break a
live step or redirect visitors to a page they cannot see.

### What changed

* `Checkflow_Step::page_is_published()` is the single check for a live page
  design: the page must exist and have status `publish`.
* `Checkflow_Step::page_id_for()` uses a variant page only when it is
  published. Otherwise it falls back to the step page when the step page is
  published, or returns 0 so Checkflow renders the step.
* `Checkflow_Step::is_virtual()` treats a draft step page as no page, so step
  URLs and links use the Checkflow route and the step keeps working.
* `uses_page()` and `variant_uses_page()` ignore draft pages, so the resolver
  and router do not map or render them as live designs.
* Once the page is published, the next request uses it again.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
covers a draft variant page falling back to the step page, publishing it,
drafting the step page to fall back to Checkflow rendering, and publishing the
step page again.

## 115. Keep the builder URL for created draft pages (0.10.152)

Browser testing of the funnel editor found that `Create draft page` returned the
Elementor editor URL, but after saving and reloading the step, `Open in builder`
changed to the normal WordPress edit URL. The created page had no Elementor
meta, and `builder_url()` only used the builder for pages with builder meta or
the `$fresh` flag.

`Checkflow_Admin::create_page()` now saves `_checkflow_builder_page` on the new
draft page. `builder_url()` treats that flag like a fresh page, so the active
Elementor or Beaver Builder URL stays on the selector option and the
`Open in builder` link after reload. Other builders still use the WordPress
edit link or the `checkflow_page_builder_url` filter.

Harness section 28 checks that a page with the flag keeps its Elementor URL.

## 116. Variant page selector actions (0.10.153)

Each variant page selector now matches the step page selector. `variant_row()`
uses `Checkflow_Admin::page_select()` and renders Open in builder and Create
draft page inside the same `.checkflow-page-field` wrapper as the step field.

`admin.js` scopes `syncPageActions()` and `createPage()` to the clicked
`.checkflow-page-field` instead of the first selector in the step card. Creating
a variant page keeps the variant name in the draft page title. A duplicated
variant syncs its builder link and clears the copied page status.

### Checked

Harness section 28 checks that the variant selector lists the draft page,
carries `data-builder-url`, and includes both actions. `php -l`, `node --check`,
the `.pot` and the full gate pass.

## 117. Builder page review fixes (0.10.154)

A review of the builder-page changes found repeated page queries in the editor,
an unsanitized filtered builder URL, a Health warning that called variant pages
step pages, and broken WordPress previews for draft builder pages.

### What changed

* `Checkflow_Admin::editor_page_options()` loads the page list and each
  page’s builder URL once per editor render. `page_select()` uses that list for
  every step and variant selector, and `screen_editor()` resets it on each
  render so newly created pages still appear.
* `Checkflow_Admin::builder_url()` passes the filtered URL through
  `esc_url_raw()` so the AJAX `editUrl` and selector `data-builder-url` values
  are safe even when a filter returns an invalid scheme.
* `Checkflow_Step::page_is_available()` allows a draft page only on a WordPress
  preview request by a user who can edit it. `uses_page()` and
  `variant_uses_page()` use it, the router leaves WordPress preview requests
  on their page, and `Checkflow_Variants::for_step()` picks the variant that
  owns the previewed page. `page_id_for()` still uses published pages, so live
  visitors and the editor’s preview links keep the draft fallback behaviour.
* `Checkflow_Health::pages()` says “The checkout page” instead of “The checkout
  step page” because the same check covers variant pages.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
adds checks for unsafe builder URLs and draft variant page previews.

## 118. Variant preview draft pages and fallback notes (0.10.155)

A variant with a selected draft builder page still previewed the step fallback,
because `Checkflow_Variants::preview_url()` always used the step URL. A preview
that fell back to the step page or Checkflow layout gave no explanation.

### What changed

* `Checkflow_Variants::preview_url()` returns the WordPress preview URL
  (`get_preview_post_link()`) for a selected draft, pending, private or future
  builder page when the user can edit it. It adds `cf_preview`, `cf_variant`,
  `cf_funnel` and `cf_step`, so draft funnels resolve too. Published pages and
  variants without a page keep the step URL and its existing redirect or
  fallback.
* `Checkflow_Variants::preview_fallback_note()` returns a sentence when a
  preview request forces a variant whose builder page is missing or not
  published, naming the step page or Checkflow layout it falls back to. The
  note is empty when the selected builder page is shown.
* `templates/shell.php` prints the note in `.checkflow-previewnote` with
  styling in `assets/css/checkflow.css`.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
covers the draft page preview URL, no note when the draft page is shown, and
notes for step-page and Checkflow-layout fallbacks.

## 119. Variant page status and Publish action (0.10.156)

A variant row listed the selected builder page but did not say whether the page
was live. A draft page stayed draft unless the merchant opened the page in the
builder or WordPress and published it there.

### What changed

* `Checkflow_Admin::editor_page_options()` stores each page’s normalized state
  (`published` or `draft`), and `page_select()` puts it in
  `data-builder-state` on every option.
* `Checkflow_Admin::variant_row()` prints a `.checkflow-page-state` pill with
  “Draft” or “Published” for the assigned page and a “Publish page” button.
  The button is hidden when the page is published or no page is selected.
* `Checkflow_Admin::publish_page()` (AJAX `checkflow_publish_page`, nonce and
  capability checked) publishes the selected page and returns its new state
  and message. `admin.js` updates the option state, badge, and button after the
  action, and keeps the badge and button in sync when the page selection,
  draft page creation, or variant duplication changes.
* `admin.css` styles the draft and published pills.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
covers the draft badge and Publish action, and the Published badge with hidden
Publish action after publishing the page.

## 120. Builder page render warnings (0.10.157)

A selected builder page could be missing [checkflow_step], so the step would
not render on it. The Health check only tested checkout pages with a loose
`checkflow` substring, and the editor did not warn at all.

### What changed

* `Checkflow_Step::page_render_mode()` reads the page content plus Elementor
  and Beaver Builder meta. It detects `[checkflow_step]` and the Checkflow step
  block as `step`, the WooCommerce checkout shortcode or block as `checkout`,
  and neither as `none`.
* `Checkflow_Step::page_renders_step()` accepts `step`, or `checkout` only on
  a checkout step.
* `Checkflow_Admin::page_render_warning()` and `page_select()` put the render
  mode on each page option. Step and variant page fields show a
  `.checkflow-page-warning` message when the selected page cannot render the
  step. `admin.js` keeps the warning in sync when the page selection changes.
* `Checkflow_Health::pages()` uses the shared check for step and variant pages,
  including unpublished pages, and still accepts the checkout form on checkout
  steps.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
covers the render modes, the editor warning and checkout exception, and the
Health warning and checkout exception.

## 121. Variant draft pages copy a source design (0.10.158)

Create draft page on a variant always made a blank page with
`[checkflow_step]`, even when the variant already used an existing page or
the step had a builder page design.

### What changed

* `Checkflow_Admin::create_page()` accepts a source page id (`source_id`, with
  `source_page_id`, `from_page_id` and `copy_from` aliases).
* `Checkflow_Admin::insert_step_page()` copies the source page content, excerpt,
  and post meta (including Elementor and Beaver Builder design data and the
  page template) into a new draft page. It skips edit locks, old slugs and
  Elementor’s element cache, then sets `_checkflow_builder_page`. With no
  source it still creates the blank `[checkflow_step]` page.
* `admin.js` sends the variant’s selected page as the source. When the variant
  field is empty, it sends the step’s assigned page. A step Create draft page
  keeps the blank page behaviour.
* The variant page field description explains the copy source.

### Checked

`php -l`, `node --check`, the `.pot` and the full gate pass. Harness section 28
covers copying content, excerpt and builder meta, and the blank fallback when
no source is chosen.

## 122. Step page status and Publish action (0.10.159)

The variant page field already showed whether its assigned builder page was
Draft or Published, plus a Publish page action for drafts. The step page
field showed only the render warning, so a merchant could not tell from the
step row whether its page was live.

### What changed

* `Checkflow_Admin::screen_editor()` computes the step page post status and
  passes a `published`/`draft` state to the step page field, mirroring the
  variant page field.
* The step page field now renders the same `checkflow-page-state` badge
  (Draft or Published) and the same `checkflow-publish-page` button as the
  variant rows. `admin.js` already updates both through `syncPageActions()`,
  so selecting a different page updates the badge and button without a
  reload.

### Checked

`php -l`, `node --check` and the full harness pass.

## 123. Step type change refreshes the page warning (0.10.160)

The page render warning on an assigned builder page depends on the step type:
a Checkout step can accept either `[checkflow_step]` or the WooCommerce checkout
form, while other steps accept only `[checkflow_step]`. Changing the step type
updated the type help and route warning, but the page warning stayed as it was
until a reload or another page selection.

### What changed

* `admin.js` dispatches a change event on every page select in the step after a
  step type change. The page-actions change listener runs `syncPageActions()`, so
  the page render warning text and visibility update immediately for the step
  and its variant page fields.

### Checked

`node --check`, the full harness and a browser check on the Local funnel editor
pass. Switching a landing step assigned to the Checkout page to Checkout hides
the warning at once, and switching back shows it. On a page with neither
shortcode nor checkout form, the warning text changes between the two step
types at once.

## 124. Editor focus refreshes page status and warnings (0.10.161)

The editor showed the Draft/Published badge, Publish page button and page render
warning from the page list loaded when the screen opened. A merchant who
published or edited a page in another tab, or in a builder window, saw the old
badge and warning until a full reload.

### What changed

* `Checkflow_Admin::page_states()` (AJAX `checkflow_page_states`, nonce
  `checkflow_page_states` and `manage_woocommerce`) takes a comma-separated
  `page_ids` list, accepts up to 100 unique ids, and returns the page state
  (`published`, `draft` or empty) and `Checkflow_Step::page_render_mode()` for
  each. `page_state_rows()` builds the rows.
* `admin.js` listens for window `focus` and document `visibilitychange`; a
  debounced request updates the `data-builder-state` and `data-builder-render`
  attributes on the selected page options, then calls `syncPageActions()` on
  every step. Each step and variant page field then shows the fresh badge,
  Publish button and render warning. The request is silent on failure.

### Checked

`php -l`, `node --check`, the POT generator and the full harness pass.

## 125. Safe draft preview URLs (0.10.162)

Draft preview links carried an unsigned `cf_preview=1` flag, and preview
responses had no explicit cache or search engine guard. A shared or indexed
preview URL could open preview for any manager, and a page cache could store
the response.

### What changed

* `checkflow_preview_args()` returns `cf_preview` as a nonce for the signed-in
  manager. `checkflow_is_previewing()` checks that nonce (with the existing
  `manage_woocommerce` check), so a bare `?cf_preview=1` URL no longer turns
  preview on. The editor’s Test saved journey link and variant Preview links
  use the signed argument, and the session cookie still carries preview across
  the funnel journey after the link is opened.
* `Checkflow_Variants::preview_url()` adds WordPress `preview_id` and
  `preview_nonce` arguments to a draft builder page preview link, so the link
  is tied to the editor who can edit that page.
* `checkflow_is_preview_response()` recognises Checkflow previews, WordPress
  previews and any URL that carries a preview flag even when the visitor
  cannot preview. `Checkflow_Router::preview_headers()` defines
  `DONOTCACHEPAGE` and sends the no-cache headers and
  `X-Robots-Tag: noindex, nofollow, noarchive` on those responses: on `init` so
  cache plugins see the constant before deciding to store, and again on
  `template_redirect` once the query knows whether this is a WordPress preview.
  `Checkflow_Router::preview_robots()` adds the same no-index directives to the
  robots meta tag.

### Checked

`php -l`, `node --check`, the POT generator and the full harness pass. Harness
section 28 covers the unsigned-flag rejection, signed preview links, the
preview response guard and the robots directives.

## 126. Wireframe step and template icons (0.10.163)

Steps and templates had no visual preview: step cards showed only a type pill
and the template gallery was text only.

### What changed

* `Checkflow_Admin` now carries an inline SVG wireframe icon set (`wireframes()`)
  drawn with `stroke="currentColor"`, no fill and a `64×48` viewBox, so each
  icon is one colour and scales to any size. Icons cover cart, checkout,
  thank-you, offer, upsell, downsell, cross-sell, order bump, login,
  landing/form and custom pages; add-on step types fall back to the custom
  page wireframe. A hidden sprite is printed once on the Funnels, Templates
  and Funnel editor screens.
* Funnel editor step cards show a white-background wireframe thumbnail for
  the step type. Changing the step type swaps the `<use>` symbol at once via
  the localized `stepIcons` map; new steps start with the custom icon.
* The Funnels table Steps column shows a mini wireframe next to each step
  title, and the Order bumps and Offers editor sections use the bump and
  offer wireframes in their summary.
* Each template card shows a wireframe strip of its steps in order. If a
  template step has order bumps or offers in its settings, the strip also
  shows bump and upsell/downsell/cross-sell tiles.
* `assets/css/admin.css` styles the white-background tiles, the template
  strip and the funnel-list step line; `assets/js/admin.js` syncs the step
  thumbnail when the step type changes or a step is added.

### Checked

`php -l`, `node --check`, the POT generator and the full harness pass. The
harness covers the icon keys, single-colour SVG output, the step icon map and
the template strip; the Templates and editor screens were also checked on
Local.

## 127. Thinner portrait wireframes, step labels and Plugin Check cleanup (0.10.164)

The first wireframe icons were 64×48 landscape sketches with a 2 px stroke and
no visible step name on the template strip. Plugin Check also reported errors
and warnings across the plugin and its bundled PDF library.

### What changed

* `Checkflow_Admin::wireframes()` now draws 80×104 portrait page wireframes
  with a 1.5 px stroke and richer per-step detail (cart items with quantity
  steppers, checkout fields and card block, order summary, offer timer,
  upsell/downsell arrows, cross-sell pair, checked bump row, phone with lock
  and OTP boxes, landing hero and form, builder blocks). Icons remain one
  colour via `currentColor` and no fill.
* Template thumbnail tiles show the step name above the icon in
  `.checkflow-wireframe-tile__label`; the strip is no longer hidden from
  screen readers, while each icon remains decorative. CSS sizes follow the
  portrait ratio for step cards, funnel lists, section summaries, template
  tiles and phone widths.
* Plugin Check fixes: escaped the checkout fields email paragraph with
  `wp_kses_post()`; uninstall drops tables through `$wpdb->prepare( 'DROP
  TABLE IF EXISTS %i', … )`; privacy and custom-table queries document their
  table names and placeholders in `phpcs` comments; added the missing
  translator comments for placeholder strings; sanitized the `cf_refresh`
  and `cf_debug` request flags; documented nonce-free read-only and
  token-signed inputs; added `ABSPATH` guards and library-wide `phpcs`
  exclusions to the bundled tFPDF files; the AI endpoint, bounded
  `meta_query` and zip textdomain loader carry reasoned ignores.
* `readme.txt` declares WordPress 7.2, fits within the short description and
  changelog limits, and `.pcpignore` excludes development-only files (`tests/`,
  `bin/`, `docs/`, `.freebuff/`, `.gitignore`, `AGENTS.md`, preview images)
  when Plugin Check's custom exclusions are enabled.
* On the Local test site, `wp-config.php` raises the memory limit to 1024M and
  the `test84-plugin-check-guard.php` mu-plugin keeps Plugin Check's temporary
  environment setup from changing the site title and tagline (which made
  Elementor throw on the missing post during the Analyze request).

### Checked

`php -l`, `node --check`, the POT generator and the full harness pass. Plugin
Check was rerun on the Local site with `.pcpignore` enabled.

## 128. Template strip width for the taller wireframes (0.10.165)

The Templates grid used `minmax(220px, 1fr)`, so at desktop widths it laid out
five columns about 225 px wide. The wider 80×104 tile with its label above the
icon did not fit three tiles in one row: three-step templates wrapped to 2 + 1
and the four-tile upsell template wrapped to three rows, which stretched every
card in the row and left large empty gaps above the buttons.

### What changed

* The Templates grid now carries `checkflow-template-grid`, which keeps the
  existing `.checkflow-grid` layout for every other screen but raises the card
  minimum to 250 px. At 1440 px this gives four cards about 284 px wide: a
  three-tile strip sits on one row and the four-tile strip balances 2 + 2.
  Phone width is still a single column.

### Checked

`php -l`, `node --check`, the POT generator and the full harness pass. The
Templates and funnel editor screens were checked in the browser at 1440 px
and 390 px.

## 129. Server-side login wall and per-step A/B attribution (0.10.166)

The login wall was only checked in `Checkflow_Steps::render()`. A guest could
post directly to classic checkout or the Store API, or use a shortcode or a
builder page containing the WooCommerce checkout form. The wall also wrapped
the thank-you step, which hid the receipt and downloads from signed-out buyers.

A/B views read the variant from the WooCommerce session before
`persist_context()` updated it, so a step view could carry the previous step's
variant. Orders only stamped the checkout step, and the variant report queried
`order_created` for one step, so landing, cart and offer variants showed zero
orders.

### What changed

* `Checkflow_Auth::boot()` registers checkout checks. Classic checkout adds a
  `checkflow_auth` error on `woocommerce_after_checkout_validation`; the Store
  API throws a 401 `RouteException` on
  `woocommerce_store_api_checkout_update_order_from_request` and adds the same
  error to `woocommerce_store_api_cart_errors`. The wall context comes from the
  resolver, the WooCommerce session, the order meta, or the funnel that owns
  the checkout page, so AJAX and REST requests are covered.
* `Checkflow_Auth::step_blocked()` exempts the thank-you step. The step
  renderer, Checkflow shortcodes and incoming branch handling use it, so the
  receipt always renders with its order key while gated steps and lead forms
  stay closed.
* `Checkflow_Steps::track_view()` resolves the current step's variant and
  passes funnel, step and variant explicitly. `Checkflow_Events::record()` no
  longer replaces an explicit zero variant with the session value.
* `Checkflow_Commerce::stamp_order()` stamps the current step's variant without
  falling back to the previous step's session value and stores the visitor's
  step-to-variant map in `_checkflow_variants`. `record_order()` writes a
  `variant_order` event for each tested non-checkout step. `Checkflow_Stats`
  includes those rows in step and variant reports, so auto-stop and the
  Statistics screen read the per-step conversions without double-counting
  funnel totals. `Checkflow_Events::update_order_revenue()` keeps their value
  in sync after refunds and post-purchase changes.

### Checked

`php -l`, `node --check`, the POT generator and the full harness pass on
`http://test-84.local`: 1363 checks passed, including 25 new checks for classic
and Store API rejection, shortcode gating, receipt rendering, landing-step
view attribution, per-step order attribution and revenue sync, plus six checks
for landing-step auto-stop and the Statistics screen with `variant_order`
data. Flow text, layout, link and touch checks pass.

## 130. Checkout Block recovery, unsubscribe and safe cart restore (0.10.167)

Checkout Block guests never called the classic order-review AJAX hook, so
their billing email, phone and name were not captured for abandoned-checkout
recovery. The recovery link also restored a cart without the pre-purchase
offer metadata or price, and had no unsubscribe path. A reused link could
still open a converted or unsubscribed row.

### What changed

* `Checkflow_Recovery` now captures checkout carts on any checkout page and
  listens to `woocommerce_store_api_checkout_update_order_from_request` and
  `woocommerce_store_api_checkout_update_customer_from_request`, reading the
  guest email, phone and name from the draft order (or request billing data)
  and the funnel/step from order meta, resolver or session.
* Recovery emails and SMS include `?cf_unsub={id}&t={token}` with a separate
  signed unsubscribe token. `process_unsubscribe()` marks the row
  `unsubscribed`, stops future scans, and later captures do not reopen it.
  The `{{unsubscribe}}` token is available in custom messages too.
* `resume_link_is_valid()` allows the same link to be opened again inside the
  reminder window but refuses expired, mismatched, converted and unsubscribed
  rows. Reopening does not extend the expiry or duplicate `recovery_opened`.
* `restore_cart()` snapshots and restores `checkflow_offer`, its price, bump
  metadata, then rebuilds the `checkflow_offer_prices` session map before
  totals are calculated.
* Capture skips the new `cf_unsub` request parameter.
* Also in this release, charge-enabled post-purchase offers keep the item
  only after a confirmed charge; pending and unknown charges remove it and
  return a pending notice, and reconciliation re-adds it with stock, email
  and analytics once payment is confirmed.

### Checked

`php -l` and the full harness pass on `http://test-84.local`: 1396 checks
passed, including new checks for Store API guest capture, reminder and
unsubscribe links, unsubscribe refusal on capture, reusable and expired link
rules, and restoring offer ID, metadata and price. Flow text, layout, link
and touch checks pass.

## 131. Multi-currency reporting, step conversion and drop-off (0.10.168)

Reports summed `value` directly, so orders in different currencies were added
together as if they were the same money. The per-step report also showed
views, orders and revenue without a conversion rate or a drop-off figure.

### What changed

* Schema 1.4.0 adds `currency` to `checkflow_events`. `Checkflow_Events::record()`
  stores a clean currency code, `Checkflow_Commerce` stamps the order currency
  on `order_created` and `variant_order`, and revenue updates, refunds, repairs
  and offer changes keep that currency with the new `value`. Legacy events
  with an empty currency are treated as the store base currency.
* `checkflow_convert_currency()` converts an explicit source and target pair
  for reports. It uses the `checkflow_convert_currency` filter, a compatible
  `checkflow_convert_amount` filter, WCML for base-currency amounts and the
  Aelia switcher.
* `Checkflow_Stats::totals()`, `steps()` and `sources()` group order totals by
  currency. Convertible amounts are added to the base-currency `revenue`;
  currencies without a rate stay separate in `revenue_unconverted` and every
  report also returns `revenue_by_currency`. AOV uses only converted orders.
  The Statistics screen shows the base currency and a “Not converted” note for
  grouped currencies.
* The per-step report adds `conversion` (buying sessions over viewing sessions,
  capped at 100%), `dropoff` (sessions lost from the previous step in funnel
  order) and `dropoff_rate` (that loss as a percentage of the previous step’s
  views). The screen shows conversion and drop-off in each step header; the
  REST statistics response includes the same fields and currency breakdowns.

### Checked

`php -l`, the POT generator and the full harness pass on
`http://test-84.local`: 1416 checks passed, including mixed-currency totals
with and without a rate, grouped currency maps, average order value, step
conversion and drop-off, source revenue conversion, order currency stamping,
revenue updates and the Statistics screen notice. Flow text, layout, link and
touch checks pass.

## 132. Exclude preview, admin and bot views from A/B data (0.10.168)

Preview requests, store administrators and crawlers opened funnel steps and
recorded `view` events. Those sessions shaped conversion rates, confidence
and auto-stop decisions, so a manager checking a page could move a test.

### What changed

* `Checkflow_Steps::track_view()` returns before recording a view when the
  request is a Checkflow/WordPress preview (`checkflow_is_previewing()`,
  `checkflow_is_preview_request()` or `checkflow_is_preview_response()`),
  when the visitor is signed in with `manage_woocommerce` or `manage_options`,
  or when `checkflow_is_bot()` matches a crawler, headless or audit user agent
  (`bot`, `crawl`, `spider`, `slurp`, `headless`, `lighthouse`, `phantom`,
  `selenium`). A missing user agent is not treated as a bot, so the local
  HTTP harness still records normal views.
* The guard sits at the single write point, so variant reports, step
  conversion, drop-off and auto-stop stop receiving those views together.
  Existing polluted rows are not deleted.

### Checked

The local HTTP harness checks that a signed-in administrator, a Googlebot user
agent and a `cf_preview=1` request each add no `view` row while a normal
shopper view is still recorded with its variant.

## 133. Report currency conversion in both directions and currency backfill (0.10.168)

`checkflow_convert_currency()` only used WooCommerce Multilingual's
`wcml_raw_price_amount` filter when the source was the base currency. Report
totals need the other direction: an order stored in a foreign currency into
the store base currency. Those orders stayed in `revenue_unconverted` even
with WooCommerce Multilingual active. Order events written before schema
1.4.0 also had an empty currency, so old foreign orders were read as base.

### What changed

* `checkflow_wcml_exchange_rates()` reads the WooCommerce Multilingual
  `multi_currency->get_exchange_rates()` table (how many foreign units one
  base unit buys), inverts each rate to base units per foreign unit, and
  `checkflow_convert_with_rates()` uses it to convert both foreign → base and
  base → foreign. The existing filter fallbacks and the Aelia `convert()` call
  stay as later fallbacks.
* `settings[exchange_rates]` under Checkflow → Settings → Currency conversion
  stores one `CODE = RATE` line per currency, where `EUR = 1.10` means one
  euro is worth 1.10 base-currency units. `checkflow_parse_exchange_rates()`
  validates and normalizes the lines; a bad line stops the save and names the
  line. `checkflow_convert_currency()` and `checkflow_convert_amount()` use a
  manual rate before plugin rates, so it also converts fixed offer and bump
  prices. The `checkflow_manual_exchange_rates` filter can supply the map.
* `Checkflow_Events::backfill_order_currency()` fills empty `currency` on
  `order_created` and `variant_order` rows from `wc_get_order()`, and
  `Checkflow_Schema::backfill_event_currency()` runs the batched backfill once
  (guarded by the `checkflow_events_currency_backfilled` option) on upgrade
  and at boot when the schema is already current. Missing orders are skipped.
  `repair_order_revenue()` now scans both order event types and keeps writing
  the order currency with the new value.

### Checked

`php -l`, the POT generator and the full harness pass on
`http://test-84.local`: 1436 checks passed, including manual rate parsing,
saving and rejection, manual and WooCommerce Multilingual conversion in both
directions, manual priority over plugin rates, and currency backfill for both
order event types. Flow text, layout, link and touch checks pass.

## 134. Internal traffic excluded at report time and test-row maintenance (0.10.169)

Excluding internal traffic only at write time left every view, order and
offer event stored from an administrator, preview or crawler in the reports.
Those rows still shaped totals, per-step and per-variant conversion and
auto-stop decisions, and there was no way to see or remove them.

### What changed

* Schema 1.5.0 adds `internal tinyint(1) NOT NULL DEFAULT 0` and the
  `funnel_internal (funnel_id,internal,created_at)` index to
  `checkflow_events`. `checkflow_is_internal_traffic()` is the single check
  for preview, manager (`manage_woocommerce` or `manage_options`) and bot
  traffic; `Checkflow_Steps::track_view()` still drops those views at write
  time, and `Checkflow_Events::record()` stores every other internal event
  with `internal = 1` (an explicit `internal` argument wins).
* Every report query (`totals()`, `steps()`, `sources()`, `variants()`,
  `first_event_at()`) adds `internal = 0` and leaves out sessions whose
  visitor row belongs to a manager user, so old admin and preview rows stored
  before the flag existed are excluded too. `first_event_at()` feeds auto-stop
  runtime, so auto-stop uses only visible traffic. The
  `checkflow_internal_session_ids` filter lets a store add session ids it
  knows are test traffic (for example old bot sessions, whose user agent was
  never stored).
* `totals()` returns `excluded` (the count of excluded events in the window)
  and the Statistics screen prints “Excluded: N internal/test events …” under
  the KPIs when it is not zero. The REST statistics response carries the same
  `excluded` value.
* Statistics → Maintenance has **Ignore old test rows**, which calls
  `Checkflow_Events::ignore_legacy_test_events()` to flag manager-session
  events and orders placed by manager customers, and **Delete excluded test
  rows**, which calls `Checkflow_Events::delete_internal_events()` to remove
  all flagged rows for the selected funnel. The first action runs once on
  upgrade through `Checkflow_Schema::backfill_internal_test_events()`.

### Checked

`php -l`, the POT generator and the full harness pass on
`http://test-84.local`: 1448 checks passed, including internal flagging for
manager, preview and bot requests, legacy manager-session exclusion before
flagging, filtered totals, variant views and auto-stop, the visible excluded
count, both maintenance actions, and the Statistics screen markup. Flow text,
layout, link and touch checks pass.

## 135. Route-based drop-off with per-variant figures (0.10.170)

Drop-off compared each step with the step before it in funnel list order. A
step bypassed by `next_step`, an explicit `end-here`, a branch target or a
conditional step that the runtime skips added views and losses that never
existed, and a variant row could not show how many of its own sessions
stopped.

### What changed

* `Checkflow_Funnel::route_next_steps()` returns the steps a shopper can
  reach next from a step on the real route: the configured next step or list
  fallback, any conditional steps the runtime may skip past, and every branch
  redirect target from the step, including variant overrides. An `end-here`
  route has no natural next step but keeps its branch targets.
* `Checkflow_Stats::steps()` stores `next_steps` (the target step ids) on each
  step row and replaces the list-order loop with `step_dropoff()`. For each
  step with a route and views, drop-off is the distinct viewing sessions that
  did not view any step in `next_steps` within the window; the rate is that
  loss over the step's own views and is capped at 100. End steps keep zero.
* The same query groups those lost sessions by `variant_id`, so every variant
  row in `steps()` and the REST response carries its own `dropoff` and
  `dropoff_rate`. The Statistics screen shows the step drop-off on any step
  with a route and views (not only from the second list position), adds a
  **Drop-off** column per variant, and explains the measure in the legend.
  `next_steps` and the new fields pass through the REST statistics response.

### Checked

`php -l`, the POT generator and the full harness pass on
`http://test-84.local`: 1455 checks passed, including branch and bypassed
steps on the route, conditional steps, `end-here`, per-variant drop-off, a
variant-less step, and the Statistics screen column and header. Flow text,
layout, link and touch checks pass.

## 136. Exclude or delete old rows that have no saved user agent (0.10.171)

Old bot, preview and test events saved before 0.10.169 were never flagged
internal, and their user agent was never stored. Checkflow cannot tell those
rows apart from real shopper rows. The new date cutoff gives the merchant a
direct control instead of guessing.

### What changed

* `checkflow_exclude_before()` reads the `checkflow_exclude_before` option,
  a UTC date stored as `Y-m-d 00:00:00` and validated with `checkdate()`.
  Bad values are ignored.
* `Checkflow_Stats::visible_sql()` adds `created_at >= cutoff` when the
  cutoff is set, and `excluded_sql()` adds `created_at < cutoff`. Every
  report query, the excluded count and auto-stop use those helpers, so old
  rows leave the totals, step/variant reports, drop-off and sources without
  the cutoff deleting data.
* `Checkflow_Events::delete_events_before( $before )` removes every row older
  than the cutoff. `checkflow_utc_cutoff()` validates the date for the option,
  the delete call and the maintenance handler.
* The Statistics maintenance block has an **Older than (UTC date)** form with
  three actions: **Exclude rows before this date**, **Delete rows before this
  date**, and, when a cutoff is set, **Stop excluding old rows**. The delete
  action asks for confirmation and removes rows in every funnel, matching the
  global cutoff. Notices explain the result.

### Checked

`php -l`, the POT generator and the full harness pass on
`http://test-84.local`: 1462 passed, 0 failed. New harness section 105 covers
old rows with `internal = 0` and no user agent, the cutoff excluding them
from totals, steps and the excluded count, invalid cutoff values ignored, the
maintenance form and buttons, delete-before keeping recent shopper rows, and
clearing the cutoff. Flow text, layout, link and touch checks pass.

## 137. Designed block-builder templates (0.10.172)

The bundled starters were plain funnel skeletons: headers, copy, form styling
and confirmation pages were left to the merchant. Three designed starters now
ship in the library, built from core block markup plus per-step CSS so they
render the same in any theme without Elementor.

### What changed

* `Checkflow_Portability::designer_templates()` adds three bundled templates:
  **Aurora lead magnet** (gradient hero, proof strip, email form, matching
  confirmation), **Atelier booking request** (warm editorial hero, benefit
  list, service select and textarea form) and **Summit waitlist** (dark launch
  hero, stat strip, quote, interest select). Each has a conversion-focused
  headline, subhead, call-to-action button that jumps to the form, styled
  form button, lead-notification branch to the store admin and a designed
  thank-you step.
* Template bodies are core block markup (group, heading, paragraph, buttons,
  list, quote) rendered through `do_blocks()`. Each landing and thank-you step
  carries matching `custom_css` with its palette, spacing, inputs, focus
  states, buttons and mobile rules. The three palette helpers are
  `aurora_css()`, `atelier_css()` and `summit_css()`.
* `Checkflow_Forms::render()` gives the form `id="checkflow-form"`, so the
  hero button in every template scrolls to the form. The CSS styles that form
  and the primary button directly.
* New bundled categories **Booking** and **Waitlist** are labelled in the
  category filter and cards. All three templates import through the existing
  Templates screen **Use this template** action and through funnel export
  import, keeping their block markup, CSS, fields, button labels and branch.

### Checked

`php -l`, the POT generator and the full harness pass on
`http://test-84.local`: 1469 passed, 0 failed. New harness section 106 covers
the three templates in the library, importing Aurora with its body, CSS,
fields, button and branch, rendering the hero and form anchor, the designed
confirmation, an export/import round trip keeping markup and gradients, the
Atelier and Summit templates, and the Templates screen search card and import
button. Flow text, layout, link and touch checks pass. The pages were rendered
and asserted in the harness, not viewed in a browser.

## 138. Keep block comments through import, export and save (0.10.173)

### Problem

Block content must keep its `<!-- wp:... -->` delimiter comments so the designed
template steps stay editable blocks. `wp_kses_post()` can drop a comment when
its attributes contain characters such as `>`, so block delimiters need
explicit protection in import, save and export.

### Change

* `checkflow_kses_blocks()` in `includes/helpers.php` protects block delimiter
  comments (`<!-- wp:... -->` and `<!-- /wp:... -->`) with tokens, runs
  `wp_kses_post()`, then restores the delimiters unchanged. Scripts and unsafe
  tags are still removed.
* `Checkflow_Portability::sanitize_settings()` uses the helper for strings, so
  template creation and funnel import keep block markup.
* The editor step save and variant body save in `Checkflow_Admin` use the same
  helper.
* `export_funnel()` already returns stored settings unchanged, so exports keep
  the block comments and an import keeps them again.

### Checked

Harness section 106 now asserts that the Aurora template import keeps every
block delimiter comment, that export and import keep the same delimiters, that
Atelier and Summit keep block markup, and that the sanitizer keeps block
delimiters (including attributes with `>` characters) while dropping
scripts. `php -l`, the POT generator and the full harness pass on
`http://test-84.local`.

## 139. Template browser review: form contrast fixes (0.10.174)

### Problem

Viewed the three designed templates at 1280 px and 390 px. Layout, spacing and
the desktop and phone columns held up. Two contrast problems showed up in the
forms:

* The Summit dark form used the browser default placeholder grey and red
  required markers and error text, which were dim on the dark inputs.
* Atelier and Aurora required markers used the default light red, and Aurora's
  small print could sit on the bright end of the purple gradient.

### Change

* Aurora: small print is white, placeholder text is `#675a82`, and required
  markers are `#b42318`.
* Atelier: placeholder text is `#6b6557` and required markers are `#b42318`.
* Summit: placeholder text is `#94a3b8`; required markers, invalid borders and
  error text use light reds (`#fca5a5`, `#fecaca`); select options use the dark
  input colours.
* Harness section 106 checks the new placeholder, required-marker and error
  styles in the template CSS.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.
Re-opened the templates in the browser after the change. Layout and spacing did
not change.

## 140. Page builder badges and filter for templates (0.10.175)

### Change

* `Checkflow_Portability::builders()` lists the supported page builders:
  block editor, Elementor, Divi, Bricks and Beaver Builder, each with a human
  label. `builder_label()` reads the label for one key.
* Templates can list their own `builders` keys. `template_builders()` keeps
  only known keys, maps the `gutenberg`, `block` and `beaver` aliases, and
  defaults to every supported builder because Checkflow renders template
  steps itself. Catalogue packs can set a smaller list.
* `filter_templates()` takes a fifth `builder` argument, drops templates that
  do not list that builder, and includes builder labels in search text.
* The Templates screen has a **Page builder** filter with **All page builders**
  and each builder. Each card shows a **Works with** row of builder badge icons
  with `title` and screen reader labels. `Checkflow_Admin::builder_icons()` and
  `builder_icon()` hold the inline SVG marks, drawn with `currentColor`; badge
  colours live in `assets/css/admin.css`.
* The three designed templates list all five builders in their metadata.
* Harness covers the builder icons, the screen filter, badge markup, the three
designed templates' builder metadata, and filtering with a template that lists
a subset.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 141. Review cleanup for 0.10.171 and 0.10.172 changes (0.10.176)

### Change

* `checkflow_utc_cutoff()` validates a UTC date or date start once, and
  `checkflow_exclude_before()`, `delete_events_before()` and the maintenance
  handler use it. The three copied regex and `checkdate()` checks are gone.
* `delete_events_before()` no longer takes an unused funnel id. Old-row
  deletion is global, matching the maintenance form.
* The old-row delete notice uses `%1$s` for the formatted count, so numbers
  such as 1,200 are not cut to 1. The invalid action notice names both the
  action and the date.
* `Checkflow_Stats` calls `checkflow_exclude_before()` directly. The stats SQL
  comments name the old-row cutoff.
* The page builder badge row lost an unsupported `aria-label` on a paragraph;
  the visible label, badge titles and screen reader text stay. Alias mapping
  uses one array, and the Summit hero and confirmation share one background
  rule. A stray copied docblock in `Checkflow_Admin` is removed.
* `checkflow_kses_blocks()` has a correct docblock and returns `strtr()`
  directly. The 0.10.173 changelog no longer claims that safe HTML comments
  are removed.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.
The harness delete check now accepts the global event count while confirming
that its own old rows are gone and its recent shopper row stays.

## 142. Safer old-row delete in Statistics (0.10.177)

### Change

* `Checkflow_Events::count_events_before( $before, $funnel_id = null )` counts
  events before a UTC cutoff for one funnel, or for every funnel when the id is
  `null`. `delete_events_before()` takes the same optional funnel id. Funnel id
  `0` matches nothing, so a missing funnel cannot turn into "all funnels".
* The Statistics Maintenance old-row form has a **Delete scope** choice:
  **This funnel only** (default) and **All funnels**. Excluding rows stays
  global by date, because the cutoff is stored as one option.
* The delete button no longer deletes directly. The handler counts the matching
  rows and redirects back with a warning notice. Maintenance opens with a
  confirmation form that names the date, scope and row count, and requires
  typing **DELETE**. The final step re-counts, checks the typed word on the
  server and deletes only the chosen scope. A Cancel link returns to
  Statistics.
* A delete with no matching rows, a missing funnel for funnel scope, or a wrong
  confirmation word removes nothing and explains why.
* The delete notice names the scope.
* Harness covers the count function, scoped delete safety, the preview
  redirect, the wrong-confirmation refusal and the confirmation form markup.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 143. Correct template page builder badges (0.10.178)

### Problem

Templates store core block markup in Checkflow step settings and render it
through `do_blocks()` in Checkflow's own step layout. They do not create a page
assigned to a page builder. Elementor, Divi, Bricks and Beaver Builder edit
their own elements, not WordPress block markup, so the four builder badges on
template cards were misleading.

### Change

* `Checkflow_Portability::template_builders()` now defaults to the block editor
  only. Templates without builder metadata no longer claim every supported
  builder. A catalogue pack can still list builders in its metadata.
* The three designed templates list only `block-editor`.
* The builder list, icons, badge CSS and Templates screen filter stay, so a
  catalogue pack can declare support for another builder. Built-in templates
  show only the Block editor badge and the filter hides them under other
  builders.
* Docblocks for the designed templates and `template_builders()` no longer
  claim every page builder can use them.
* Harness checks that templates default to the block editor, that designed
templates list only the block editor, that the Templates screen hides them
under Elementor, and that explicit catalogue builder metadata still filters.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.
Only Elementor is installed on the test site, and template bodies are not
builder pages, so the editability check comes from the storage and render path
and builder documentation, not from editor runs in Divi, Bricks or Beaver
Builder.

## 144. Preview a template before import (0.10.179)

### Change

* Each template card has a **Preview** button that opens the template on the
  front end in a new tab. The link is signed with a nonce and needs
  `manage_woocommerce`.
* `Checkflow_Portability::preview_funnel()` builds an unsaved funnel and its
  steps from the template definition, sanitized the same way as an import.
  The preview never creates a funnel, step or option.
* `Checkflow_Router::maybe_render_template_preview()` serves the preview on
  `template_redirect`, sets the step through `Checkflow_Resolver::set_preview()`
  so the normal step shell, CSS, form and assets render, and exits before the
  router. It sends no-cache and no-index headers.
* `Checkflow_Portability::preview_url()` builds the signed preview URL for a
  template and optional step key.
* The preview bar names the template, says no funnel is created and forms are
  disabled, and links to every step so the landing page and confirmation can
  both be checked. A small inline script blocks form submits in the preview.
* The template card actions (Preview and Use this template) sit in one row.
* Harness covers the preview funnel model, its rendered landing page, the
  signed URL and the Preview button on the Templates screen.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 145. Full-width page layouts in the template preview (0.10.180)

### Change

* `Checkflow_Portability::preview_layouts()` lists three preview page
  layouts: **Full width**, **Full width without header** and **Full width
  without header and footer**. `preview_layout()` normalizes the key and
  `preview_layout_flags()` says whether the header and footer show.
* `preview_url()` takes an optional layout key and adds `template_layout`.
  An unknown key adds nothing, so old preview links keep working.
* The preview route reads `template_layout` (default `full`), passes the
  layout to the standalone wrapper, and builds step links that keep the
  selected layout.
* The preview bar has a **Page layout** row with the three layouts for the
  current step. The current layout is marked and the other two are links.
* `templates/standalone.php` adds `checkflow-template-layout--{layout}` to
  the body, hides the topbar header for the two layouts without a header,
  and shows a simple page footer with the site name and “Template preview”
  only in the preview when the layout has a footer. Normal funnel steps keep
  their current header and no footer.
* The three full-width layout classes remove the `.checkflow` width cap and
  center the template card with `margin-inline: auto`, so the page spans the
  full width while each template keeps its designed card width. The footer
  style is in `assets/css/checkflow.css`.
* Harness covers the three layout keys and labels, the signed layout URL,
  the ignored unknown layout, and the standalone wrapper header and footer
  for each layout.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 146. Rebuild the template library with human photos and page layouts (0.10.181)

### Change

* Every old starter is removed: single-product checkout, phone gate, upsell,
  lead capture, webinar, waitlist, Aurora, Atelier and Summit, with their CSS
  helpers. The template library now has five new templates built from core
  block markup, step CSS and human photos served from Unsplash.
* New templates: **Creator course checkout** (cart → checkout → thank-you),
  **Brand kit landing page** (landing with name and email form → thank-you),
  **Wellness coaching booking** (booking form with service and date →
  thank-you), **Fitness challenge waitlist** (waitlist form with goal select →
  thank-you) and **Team workshop landing page** (workshop form with team
  size → thank-you). Each adds a lead-notification branch to the store admin,
  a styled form button, a split hero with a portrait photo and a designed
  confirmation.
* `hero_body()`, `landing_body()`, `thanks_body()` and `template_css()` build
  the block markup and palette CSS, so the five templates share one layout
  and one form style. `template_css_shell()` keeps the CSS skeleton.
* `page_layouts()`, `page_layout()` and `page_layout_flags()` now describe a
  real funnel setting, not only the preview. Each template stores
  `page_layout` in its funnel settings: full width, full width without header,
  or full width without header and footer.
* Funnel settings → General has a **Page layout** select. The save handler
  stores only a known key, and an empty choice stays empty so existing
  funnels keep their current page shell.
* `templates/standalone.php` reads the funnel `page_layout` for normal
  Checkflow-rendered steps and the preview layout for template previews,
  then shows or hides the topbar header and the page footer. The footer shows
  “Template preview” only in the preview.
* The preview route uses the template page layout as its default and still
  lets the preview bar switch among the three layouts.
* Harness covers the five templates, their block markup, CSS, photos, forms,
  branches, page layouts, import and export, the preview render and layout
  switch, the standalone footer for a funnel layout, and the funnel settings
  select.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 147. Make template preview forms inert on the server (0.10.182)

### Problem

A template preview form used the next step URL as its action. Without
JavaScript, a submit could post to `/checkflow/<slug>/<next-step>/`. If the
store already imported a funnel with the same slug, that URL belonged to the
real funnel, so its form handler could capture the data and send a lead email.

### Change

* `Checkflow_Router::template_preview_allowed()` checks the template id, the
  `manage_woocommerce` capability and the preview nonce in one place.
* `maybe_render_template_preview()` returns without output when the link is
  not signed for the current manager. After that check, any method other than
  `GET` or `HEAD` is refused with a 405 `wp_die()` message and an
  `Allow: GET, HEAD` header, so no form or funnel handler runs on a POST.
* `Checkflow_Resolver` now remembers when the current models come from a
  template preview and the signed preview URL. `set_preview()` takes that URL
  as its third argument and `resolve()` clears both flags for normal requests.
* `Checkflow_Forms::next_url()` returns the signed preview URL during a
  template preview, so a preview form posts back to the preview handler and
  never to a real funnel step.
* The preview handler passes the signed preview URL to `set_preview()` before
  it renders the step.
* Harness covers the nonce and capability guard, silent refusal of a bad nonce,
  the 405 refusal of a POST to the preview URL, an unchanged funnel count and
  no lead mail after that POST, the preview form action pointing at the signed
  preview URL even when a real funnel uses the same slug, and an unchanged
  funnel count after building a preview funnel.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 148. Fix the template preview progress step and links (0.10.183)

### Problem

A visual check of the three designed template previews at 1280px and 390px
found one problem in the Creator course checkout preview. Its progress bar
marked every step complete and the last step current, and its step links used
real funnel URLs. Unsaved preview steps all have id 0, so the id match in
`templates/parts/progress.php` picked the last step.

### Change

* `templates/parts/progress.php` matches the current step by key when both
  steps have one, and falls back to id. The Creator course preview now marks
  only the cart step current with a 0% bar, as the step heading says.
* A completed step link in a template preview is built by adding
  `template_step` to the signed preview URL, so a preview never links to a
  real funnel step.
* Harness covers the preview progress on the first preview step and on a later
  preview step: the current step, the 0% bar, the signed preview link and the
  absence of a real funnel path.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.
Browser check of the three designed template previews at 1280px and 390px:
all three page layouts show the correct header and footer, no horizontal
overflow, stacked hero images on phones and loaded photos. The fixes are
covered by the harness; the progress bar fix was verified in the browser.

## 149. Review the 0.10.177 and 0.10.178 changes (0.10.184)

### Review

* The old-row delete flow matches its plan: the first delete click only counts
  and redirects to a confirmation form, a wrong word keeps every row, and the
  final click re-counts, checks the word and deletes only the chosen scope.
* The harness did not call the final confirmed delete through the handler or
  test the missing-funnel guard. Both paths are now covered.
* The five built-in templates repeated `'builders' => array( 'block-editor' )`,
  which is already the default from `template_builders()`. The variable and
  the five keys are removed; catalogue pack builder metadata still works.
* The Templates screen reads the builder label once per badge instead of
  twice.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 150. Guard template preview POSTs before init and wp_loaded handlers (0.10.185)

### Problem

The template preview handler runs on `template_redirect` priority 0 and
refused non-GET requests there. WooCommerce registers its form handlers on
`wp_loaded` priority 20 (`checkout_action`, `process_login`,
`process_registration`, `process_lost_password`, `process_reset_password`,
`cancel_order`, `update_cart_action`, `add_to_cart_action`) and on `wp`
priority 20 (`pay_action`, `add_payment_method_action`,
`delete_payment_method_action`, `set_default_payment_method_action`). Those
run before `template_redirect`, so a POST to a signed preview URL with
`add-to-cart` or another WooCommerce field could reach a WooCommerce handler.
Checkflow's own `init` hooks do not process POST data.

### Change

* `Checkflow_Router::guard_template_preview_post()` runs on `plugins_loaded`
  priority 1, registered in `checkflow.php` before the plugin boot at
  priority 20. It refuses any non-GET/HEAD request that carries a non-empty
  `checkflow_template_preview` query var, with the same 405 `wp_die()` and
  `Allow: GET, HEAD` header as the preview handler. This runs before every
  `init`, `wp_loaded`, `wp` and `template_redirect` handler.
* The guard does not check the nonce because the current user is not set up
  yet on `plugins_loaded`. A non-GET preview request is never valid, so it is
  refused whether or not the nonce is valid. Signed GET previews still verify
  the capability and nonce in `maybe_render_template_preview()`.
* `template_preview_id()` reads the preview id in one place.
  `refuse_template_preview_write()` returns for GET and HEAD and sends the
  405 response for every other method. Both guards call it.
* Harness covers the `plugins_loaded` priority, the refusal of a preview POST
  before any WordPress user is set, a refusal without a nonce, the silent
  pass-through for a preview GET and a normal POST, and the existing preview
  POST tests still pass.

### Checked

`php -l`, the POT generator and the full harness pass on `http://test-84.local`.

## 151. Template library and draft imports (0.10.186)

The old library repeated the same wireframes for four very different lead
funnels. The JSON import form was below the entire funnel table. The new
library helps managers choose a starter, check its steps and review the
draft before making any change to the live store.

* The five built-in starters have local SVG illustrations. Packs and
  catalogues use a generic cover. The cover and individual steps open
  signed previews. The preview links back to the matching library card.
  Browsing the cards does not request the remote photos used by the
  actual landing pages.
* Templates, Funnels and the editor share a 24-unit icon sprite. The
  ordered list shows pages, with embedded bumps and offers under their
  owning step. Search still includes tags. Builder labels are visible.
* Use this template opens a native dialog with step titles and an editable
  draft name. The existing POST still works without JavaScript. Renaming
  derives a new slug. Unchanged names preserve the template slug.
  JSON import is available above the list on both screens. File and
  pasted JSON inputs are mutually exclusive.
* Checkflow_Template_Tools registers checkflow/list-templates and
  checkflow/create-draft on the WordPress Abilities API hooks. Both
  require manage_woocommerce. Agents must allow these tools. Discovery
  returns summaries. Creation accepts a template id and optional name,
  always uses the draft importer, and returns the editor URL. Repeating
  the action creates a new draft. Neither tool publishes or changes
  routing. WP-CLI commands use the same abilities where available and
  call the same handlers on older WordPress versions.
* Health groups broken step page assignments by funnel with links to
  the editor. The forms regression now removes its temporary funnel
  together with its temporary page to avoid leaving broken assignments.

### Checks

Exercise preview links, keyboard cancellation, named draft creation and
malformed JSON in wp-admin. Run the Local harness for ability permissions,
the WordPress AI Client resolver, template imports and step page reporting.
The resolver tests use local function calls without contacting a model
provider. The readme includes the WP-CLI commands.

## 152. Dummy commerce data in template previews (0.10.187)

A template preview used the visitor's real cart, which is often empty. The
cart and checkout steps showed an empty state, the thank-you step warned that
no order was found, and offers and bumps without products disappeared.

* `Checkflow_Preview_Data` creates in-memory sample products, cart items and
totals for a preview render, then restores the live cart. Nothing is written
to the database or session.
* Cart and checkout previews show two dummy items and a totals summary. Every
preview commerce step links to the next preview step, including the cart.
* Checkout previews show configured order bumps with dummy products. Offer
steps, including upsell and downsell steps, show configured offers with dummy
products. Preview offer buttons move between preview steps instead of using
real accept and decline URLs.
* The thank-you step in a commerce preview shows a sample order with item
table and total, a dummy-data note, any configured offers and the next preview
step link.
* The preview bar tells managers that dummy products, cart items and a sample
order are shown and that no funnel or order is created.
* Template previews dequeue the WooCommerce cart, checkout and cart-fragment
scripts. Those scripts refreshed the real session and replaced the dummy
checkout with "session has expired". Preview links inside Checkflow are inert,
except the cart checkout button, which moves to the next preview step.
* Preview products return a local illustration instead of the WooCommerce
placeholder image, and the offer grid caps wide cards so the image is not
cropped on desktop.
* Order bumps render a div wrapper instead of invalid table rows inside the
WooCommerce place-order form row, so the bump keeps its horizontal layout.
* Mobile progress items use smaller icons and labels so the current step label
is not clipped.
* The creator course checkout template now includes a sample order bump and
upsell and downsell offer steps. Imported drafts keep the structure and the
manager selects real products.

### Checks

`php -l` every changed PHP file, the POT generator and the Local harness on
`http://test-84.local`.

## 153. Interactive dummy bump totals in template previews (0.10.188)

A manager ticking the dummy order bump in a template preview checkout could
not see how the bump changes the order total, because the preview checkout
scripts are dequeued and no order is processed.

* The template preview bump checkbox now updates the review-order total in the
  browser. Every ticked bump adds its line total, so more than one bump sums
  correctly, and unticking restores the sample cart total.
* Bump checkboxes carry their line total as a data attribute. The preview
  script uses the store currency format and separators and the sample cart
  total from `Checkflow_Preview_Data`, so it does not parse currency text.
  The script runs only when the template preview bar is present.
* The change stays in the preview browser view: no cart, session, order or
  database record is written.

### Checks

`php -l` every changed PHP file, the POT generator and the Local harness on
`http://test-84.local`.


=== Checkflow — Checkout Funnels for WooCommerce ===
Contributors: virtualwave
Tags: woocommerce, checkout, funnel, upsell, a-b testing
Requires at least: 6.2
Tested up to: 7.1
Stable tag: 0.10.160
Requires PHP: 7.4
License: GPLv2 or later

Design customer journeys across cart, checkout and thank-you, A/B test every step, gate checkout behind phone/JWT/SSO login, and conditionally control fields, shipping and payment gateways.

== Description ==

Checkflow turns the WooCommerce cart → checkout → thank-you flow into an editable journey:

* **Steps** — cart, checkout, thank-you, offer (upsell/downsell/cross-sell), login, and fully custom pages.
* **Any page builder** — assign a page built with Elementor, Divi, Bricks, Gutenberg or anything else to a step, or let Checkflow render it. Shortcodes are available for every part.
* **Total checkout override** — one funnel at a time replaces the WooCommerce checkout *at the native /checkout/ URL*, while WooCommerce still processes the order and every payment gateway keeps working. Untick the switch to hand checkout back.
* **Apple Pay and Google Pay first** — the wallet block your gateway renders (Stripe, WooPayments, PayPal, Amazon Pay) moves to the top of the funnel checkout with one full-width button per row, so a phone shows a one-tap payment before the form. Return false from the `checkflow_express_layout` filter to keep the block where the gateway put it.
* **Data-carrying steps** — landing pages, built-in forms and any builder button pass what the shopper entered (GET or POST) into later steps, then branch to another step and/or fire a webhook with the data.
* **A/B testing** — weighted variants per step with sticky assignment and per-variant conversion statistics.
* **AI copy variants** — “Write variants with AI” asks an OpenAI-compatible endpoint you configure for two alternative versions of a step’s copy and adds them as A/B variants for you to edit.
* **Self-stopping A/B tests** — once every variant has enough views, the variant that is statistically likely to win is served automatically to visitors who have not seen a variant yet, while returning shoppers keep what they saw; the Statistics screen shows each variant's chance to be best plus whether the step is waiting for a winner or already serving one.
* **Add-on step types** — a plugin can register a step type with `checkflow_register_step_type()` (or the `checkflow_step_types` filter) and render its content, while routing, conditions, A/B tests and analytics stay shared.
* **Order bumps** — conditional, priced, added to the cart so totals, taxes and shipping stay correct.
* **Conditional commerce** — rules for checkout fields, shipping methods and payment gateways.
* **Login wall without email** — phone OTP, password, signed JWT or SSO, with an optional verified-phone requirement.
* **Analytics** — visitors, orders, conversion, revenue, offer acceptance, variant uplift and statistical confidence.
* **Abandoned checkout recovery** — captures the cart and the contact details typed at checkout, then sends one reminder whose link restores the cart and the shopper's A/B variant.
* **Conditional coupons** — apply a coupon automatically when the cart, customer, geo or a previous answer matches a condition.
* **Audience segments** — save a named rule set once for the whole store under Settings → Audience segments and reuse it in any funnel’s step Conditions or skip rules, a coupon rule, an offer, a bump or a branch; the rules are evaluated in place, so editing the segment changes every rule that names it, and the same segment is offered in every funnel’s rule picker.
* **Branch email destinations** — a branch can email the lead to your CRM or inbox as well as post a webhook, with `{{step}}`, `{{funnel}}` and `{{data.key}}` tokens in the subject and body; the same tokens feed both.
* **Rule tester** — “Test show rules” and “Test skip rules” in a step’s Conditions evaluate the rules you are editing against the current request, before the funnel is saved.
* **Scheduled variants** — give an A/B variant a start and end date so a test can run for a fixed window.
* **Funnel export and import** — move a journey between staging and live as one JSON file, or start from the template library: three checkout starters plus lead-capture, webinar and waitlist starters, with a filter template packs use to add their own, or a template-pack URL that is fetched, validated and cached. Checkflow → Templates lets you search and filter those starters, add-on templates and catalogue packs by category and source.
* **Traffic-source attribution** — the first visit's `utm_source`/`utm_medium` or external referrer is remembered for 30 days, recorded on every event, reported as revenue per source, and available to rules as `visitor.source`.
* **Calendar-aware date fields** — form date fields and custom checkout date fields can use the Gregorian, Persian (Solar Hijri), Hijri or Chinese lunar calendar, with the browser picker or the built-in Checkflow picker in classic, compact or dark style. Each date field also has localization options: picker language, digits (including Chinese numerals), first day of the week and date display format. The saved value is always the standard `YYYY-MM-DD` date; other calendars convert it only for display and picking, including the order edit screen, customer order details, emails and invoices.

== Installation ==

1. Upload the `checkflow` folder to `wp-content/plugins/`.
2. Activate **Checkflow** in Plugins.
3. Go to **Checkflow → Funnels** and open the seeded “Main checkout” funnel.
4. Configure SMS/JWT credentials under **Checkflow → Settings** if you use those sign-in methods.

== Shortcodes ==

* `[checkflow_step]` — the current step (chrome + default WooCommerce component).
* `[checkflow_progress]` — journey progress bar.
* `[checkflow_login]` — the login/verification screen.
* `[checkflow_offers]` — offers configured on the current step.
* `[checkflow_continue label="Continue"]` — link to the next step.
* `[checkflow_link step="checkout" label="Checkout"]` — link to any step.
* `[checkflow_form]` — the fields configured for the current step.
* `[checkflow_button label="Start" step="checkout"]` — a button that carries the step's data forward.

== Frequently Asked Questions ==

= Does it work with the Checkout Block? =
The funnel checkout renders the classic WooCommerce checkout form, which every gateway and extension supports. Conditional shipping/payment rules and bumps also run on the block checkout through the Store API filter surface; bump toggling from block UI requires the block integration (see docs/PLAN.md). Fields you add under Checkout fields are registered with the Checkout block through the Additional Fields API, so they render there under Order information and their conditional rules validate in both checkouts; hiding or requiring WooCommerce's own fields stays with the classic checkout, because the API can only add fields.

= Are payments affected? =
No. WooCommerce still creates the order and gateways run normally; Checkflow only controls the journey around them.

= What personal data does it store? =
An anonymous visitor id (first-party cookie, 400 days) with the steps and variants it saw, plus events such as a step view or an order. With the login wall, a phone number and its verification state are stored on the customer account and a one-time code is kept hashed for at most 10 minutes. With recovery enabled, the billing name, email and phone entered at checkout and a snapshot of the cart are kept until the reminder is sent or the retention period passes. When a branch lead email is rejected by the site's mailer, the values the visitor submitted are kept under Checkflow → Health so the lead is not lost. Tools → Export Personal Data and Erase Personal Data cover all of it, including those stored failed lead emails.

= Which external services does it call? =
Only the ones you configure. Checkflow itself contacts no third party: it sends SMS through the SMS gateway you enter under Settings (or your own `checkflow_sms_send` hook), posts branch webhooks to the URLs you enter on a step, emails branch destinations to the address you enter there, and sends recovery email through your site's `wp_mail`. Nothing is sent until you configure it.

== Privacy ==

Checkflow stores an anonymous visitor identifier, funnel and variant assignments, analytics events, and — when the corresponding features are enabled — phone numbers, one-time codes (hashed), captured checkout carts and the submitted values of lead emails the site's mailer rejected. The suggested privacy policy text is registered with WordPress under Settings → Privacy, and personal data can be exported and erased from Tools. Analytics events are deleted after the retention period configured under Checkflow → Settings.

== Changelog ==

= 0.10.160 =
* Fix: changing a step type between Checkout and another type updates the page render warning right away without a reload.

= 0.10.159 =
* Add: the step page field now shows the same Draft/Published status badge and Publish page action as variant rows.

= 0.10.158 =
* Add: Create draft page on a variant copies the selected existing page, or the step page when the variant field is empty, including builder content and metadata.

= 0.10.157 =
* Add: the variant and step page fields warn when the selected builder page has neither [checkflow_step] nor, on a checkout step, the checkout form.
* Add: the Health Step pages check warns about any assigned builder page that cannot render its step, including Elementor and Beaver Builder content.

= 0.10.156 =
* Add: each variant row shows whether its assigned builder page is Draft or Published, and shows a Publish page action for draft pages.

= 0.10.155 =
* Add: a variant Preview link opens the selected builder page through the WordPress preview even while the page is a draft.
* Add: a preview page shows a clear note when the variant has no builder page, or its page is not published or was not found, and Preview falls back to the step page or Checkflow layout.

= 0.10.154 =
* Tweak: the funnel editor now loads the page list and builder links once per editor render instead of once per step and variant selector.
* Fix: filtered builder URLs are sanitized before the editor uses them.
* Fix: a draft step or variant builder page now previews with its own design in WordPress preview, while live visitors still fall back until it is published.
* Tweak: the Health checkout page warning no longer calls a variant page a step page.

= 0.10.153 =
* Added: each variant page selector now has Open in builder and Create draft page actions, matching the step page selector.

= 0.10.152 =
* Fix: Open in builder keeps using the active builder for a page created with Create draft page after the funnel is saved or the editor is reloaded.

= 0.10.151 =
* Fix: a step page or variant page that is still a draft falls back to Checkflow rendering or the published step page until it is published, so a new draft page cannot break a live step.

= 0.10.150 =
* Tweak: step page lookup checks the step page first with one direct query and searches variant pages only when no step page matches, so ordinary page views no longer load every active funnel.

= 0.10.149 =
* Add: the funnel editor step has an “Open in builder” link for the selected page and a “Create draft page” action that makes a draft page with `[checkflow_step]`, selects it on the step and opens it in the store’s builder.
* Fix: the step and variant page selectors now list draft pages, so a created or assigned draft page stays visible after saving.

= 0.10.148 =
* Add: each A/B variant can pick its own WordPress page as its design, built with any page builder; the step page stays the fallback. Visitors are sent to the assigned variant page, and a variant page resolves to its step.
* Add: the step editor shows a page selector in each variant row, the Health check validates variant pages, and export/import keeps variant pages that exist in the store.

= 0.10.147 =
* Tweak: date field help text in the step editor now sits once above the form fields section and once above the custom fields section, not under every row.
* Tweak: form field settings store calendar and localization keys only for date fields, and the unused date label attribute was removed.

= 0.10.146 =
* Fix: the Checkflow thank-you step prints the order details and custom fields once again. The WooCommerce core order details table hook is removed while the `woocommerce_thankyou` action runs, because the step already prints the details with localized field values.
* Test: a saved Checkout block order with Persian, Hijri and Chinese date fields was checked on the order confirmation page, the customer order details page and the Checkflow thank-you step. Each shows the fields once with localized dates and no raw `YYYY-MM-DD` values.

= 0.10.145 =
* Fix: the Checkflow thank-you step now runs the WooCommerce thank-you page actions (`woocommerce_before_thankyou`, `woocommerce_thankyou_{payment_method}` and `woocommerce_thankyou`), so content added by third-party plugins shows on it.
* Test: the harness now covers the thank-you actions and their output on the Checkflow thank-you step.

= 0.10.144 =
* Fix: customer order details now show saved custom checkout fields again, with date fields in the calendar chosen for the field. Checkout block orders no longer show raw `YYYY-MM-DD` values in WooCommerce's Additional information list, and Checkout block emails no longer repeat the raw dates next to the localized Checkflow fields.
* Fix: the invoice PDF keeps a Latin field label before a localized Persian or Hijri date instead of splitting the label around the date, and Chinese date field values use numeric lunar dates in the PDF because the bundled PDF fonts have no Chinese glyphs.
* Test: a saved classic order and a saved Checkout block order with Persian, Hijri and Chinese date fields were checked on the admin order screen, customer order details, order emails and invoice (HTML and PDF).

= 0.10.143 =
* Add: Chinese is a digit option for date fields, with Chinese numerals for months and days (十一月, 十五) and digit-by-digit years (二〇二六).
* Fix: date field localization was checked in a browser on a form date field and on classic and Checkout block custom date fields at desktop and phone widths.

= 0.10.142 =
* Add: date fields now have localization options for the calendar display and picker: picker language (site, English, Persian, Arabic or Chinese), digits (Latin, Persian or Arabic), first day of the week and date display format (numbers or month name).
* Add: a custom language, digit set or first day of the week switches the field to the Checkflow picker, and saved order dates, emails and invoices use the same language and digits.
* Test: the harness now covers the localization option lists, fallback values, picker forcing, localized date formatting, picker config, admin rows, parsing, form and block attributes and classic checkout output.

= 0.10.141 =
* Feature: custom checkout date fields now appear in the saved calendar in Checkflow order emails and invoice shortcodes/PDFs.

= 0.10.140 =
* Tweak: custom checkout fields stay on the admin order screen only. Removed the customer order details display hook and its duplicate-field filter so customer order details keep WooCommerce's default output.

= 0.10.139 =
* Fix: Checkout block date fields keep the block input height and label position, so the picker control no longer collapses or overlaps its label.
* Fix: block checkout orders stamp their Checkflow funnel, step and variant, so the order screens find the saved custom fields.
* Fix: block checkout dates no longer appear a second time in ISO format in the admin order address box; the admin Checkout fields panel shows each date in its chosen calendar.
* Fix: block checkout date fields use the configured placeholder in the picker button.

= 0.10.138 =
* Fix: the Required checkbox in custom checkout field rows and form field rows now sits inline with its label instead of stacking above it.
* Test: the Checkout fields custom field rows, Add custom field button and date selects were checked in a browser at desktop and phone widths.

= 0.10.137 =
* Fix: Checkout block custom date fields now convert a picked calendar date to the standard `YYYY-MM-DD` date on save (sanitizer and mirrored order meta), and the date picker updates React-controlled block inputs so the picked date reaches the order.
* Add: custom checkout fields now show on the admin order edit screen and customer order details, with date values shown in the calendar chosen for the field while the saved order meta stays `YYYY-MM-DD`.
* Test: the harness now covers saving and displaying Persian, Hijri and Chinese lunar dates (including a leap month) on orders, block save sanitization and mirroring, and form date display in each calendar.

= 0.10.136 =
* Add: custom checkout fields now have admin rows in the Checkout fields section of the step editor, with calendar, picker library and picker style controls for date fields.
* Add: custom fields can be added, edited and removed without editing the advanced JSON field rules; hand-written JSON custom fields and extra keys still load and save, and custom fields now appear in the conditional field picker.
* Test: the harness now covers the custom field row markup, the JSON remainder, and saving custom date fields with calendar settings and conditional visibility.

= 0.10.135 =
* Fix: date picker buttons keep their classic, compact and dark styles when a theme styles hover or focus on buttons.
* Fix: Chinese lunar month navigation now moves through leap months in order, the popup stays open on month arrows and the leap toggle, and the title and chosen date mark the leap month.
* Fix: date fields rendered after page load now get the calendar picker too.
* Test: the date picker was checked in a browser on a form date field and a custom checkout date field at desktop and phone widths.

= 0.10.134 =
* Add: form date fields and custom checkout date fields accept a calendar (Gregorian, Persian, Hijri, Chinese lunar), a picker library (browser native or Checkflow) and a Checkflow picker style (classic, compact, dark).
* Add: non-Gregorian calendars convert the stored standard `YYYY-MM-DD` date only for display and picking, including Chinese leap months; the saved value stays ISO.
* Add: the `checkflow_date_pickers` filter lets a plugin add date picker libraries and their styles.
* Test: the harness now covers calendar conversion and leap months, picker and style resolution, form date rendering and ISO validation, admin field row and parser output, custom checkout field attributes, and standard-date saving.

= 0.10.133 =
* Fix: an OTP code can no longer stay valid past its time limit when attempts are recorded, and an expired cached code is rejected and deleted.
* Fix: a failed SMS send no longer leaves a pending OTP stored.
* Fix: password login now sets the current user in the same request after `wp_signon()` succeeds.
* Fix: malformed auth inputs, provider lists, JWT headers and claims are rejected or ignored without PHP warnings.
* Test: the harness now covers password login, phone OTP send, expiry, attempts, replay and rate limits, REST nonce checks, JWT verification and claims, SSO filters, the login gate, verified-phone requirements, guest access, redirects and the REST verify endpoint.

= 0.10.132 =
* Fix: an empty or non-scalar schedule value no longer returns the current time or raises a PHP warning; it is treated as no schedule boundary.
* Fix: a malformed preview variant or preview flag query value is ignored without a PHP error.
* Fix: a declared auto-stop winner is now served from the stored record immediately, so a later traffic swing cannot replace it; the winner still stops serving when its own schedule closes.
* Test: the harness now covers sticky assignment, weight 0, weights that do not sum to 100, UTC schedule boundaries, auto-stop for new visitors, closed winner schedules and preview ignoring schedules.

= 0.10.131 =
* Fix: duplicate add-on step type keys are refused so the first registration stays; malformed keys and labels are ignored without PHP warnings, and a `checkflow_step_types` filter that returns a non-array leaves the registry unchanged.
* Fix: a step type render callback that throws or returns a non-scalar value now falls back to empty content instead of breaking the step.
* Test: the harness now covers step type registration, duplicate keys, malformed arguments, the types filter, render callback arguments and failures, shared resolver routing, step conditions, variants and view analytics.

= 0.10.130 =
* Fix: array form options now render as a comma-separated `Label|value` line in the single-line editor input, so saving keeps each choice separate.
* Test: the harness checks the rendered comma value and that it parses back to the same choices, and the comma list still accepts plain labels. The live editor showed `Alpha|a, Beta|b`.

= 0.10.129 =
* Fix: malformed branch rows and `cf_from` arrays are ignored without PHP warnings or errors in the branch runtime, the admin branch parser and incoming handoffs.
* Fix: a branch with an unsafe webhook scheme is skipped, so a later valid branch can still match and fire.
* Fix: a branch without a stored webhook method defaults to POST in `fire()`.
* Test: the branches harness now checks match order and first match wins, malformed rows, POST and GET webhook payloads, tokens, payload filter and action, email tokens and subject fallback, email filter arguments and non-array return, preview/admin/AJAX suppression, invalid handoffs, resend fallback and invalid recipients, limit clamps, and the forget action capability and nonce.

= 0.10.128 =
* Fix: form select and radio options stored as a list now show in the editor and keep their custom values when the step is saved. Options accept `Label|value` items.
* Test: a browser check on a live step confirmed query prefill, POST and GET handoff, token and nonce rejection with the error state and kept values, the one-time error flash, and honeypot rejection. The harness now checks `Label|value` option parsing and the editor field row output.

= 0.10.127 =
* Fix: captured step values now expire after two days, so old answers do not stay in a long session forever. Use the `checkflow_capture_ttl` filter to change the time.
* Fix: captured data now drops Checkflow control parameters such as `cf_skip`, `cf_debug`, `cf_variant` and offer query vars.
* Fix: malformed prefill rows with an array source, key or target are skipped without a PHP error.
* Test: the capture harness now checks bucket expiry, timestamp trimming, malformed prefill rows, extra control parameters, backslash values from query, POST and cookie, duplicate-target fallthrough, current-step empty override, selector shapes and token edge values.

= 0.10.126 =
* Fix: the `empty` rule now treats `false` and a float `0.0` as empty, matching zero and an empty string, so a zero cart subtotal or total matches “is empty”.
* Fix: rule validation now rejects a rule that has an operator or value but no source.
* Test: the conditions harness now checks every static source evaluates to its value, list operators, empty-needle text checks, bounds, malformed nested groups, segment cycles, deleted segment operators, missing-source validation, oversized rule tester input and nested-group tester parity.

= 0.10.125 =
* Fix: the canonical redirect guard now keeps a funnel or step query var whose value is `0`.
* Test: the router harness now checks rewrite rule matching, zero query vars, non-commerce steps, variant URLs, page-assigned override steps, REST/admin/AJAX/cron bypass, native cart takeover and cart update POSTs, native checkout self-redirect prevention, `wc-ajax` checkout POSTs and unknown step handoffs.

= 0.10.124 =
* Fix: a required checkbox now has the required attribute, and a required select starts on its empty choice instead of silently selecting the first option.
* Fix: a GET step button now carries cf_from like a POST button, so the receiving step remembers the data and runs branches; GET forms on plain permalinks keep the funnel and step query args.
* Fix: an explicit-target `[checkflow_button step="…"]` marks the current step as the data source instead of the target step.
* Fix: a field's `show_if` rule now resolves `field.name`, `data.name` and plain field names against the submitted values on the server, so a visible field is not rendered hidden.
* Feature: step form and button handoffs now carry a per-render token and nonce, a honeypot field, server-side required and type checks, a duplicate-submit window and an error state that returns to the form with the entered values and per-field messages.
* Test: the form layer now has harness checks for render escaping, required controls, tokens and nonces, prefill and defaults, show_if visibility, button navigation, validation messages, error flash, spam rejection and duplicate handoffs.

= 0.10.123 =
* Fix: prefilled values from a query, POST or cookie now keep a literal backslash instead of losing it to a second unslash.
* Fix: when a step is submitted again, its captured data becomes the newest session bucket, so rules and prefill read the latest answer when two steps share a field key.
* Test: the capture layer now has harness checks for sanitization caps, GET and POST carry-over, session buckets and expiry, prefill rules and values, token lookup and the 40-row prefill cap.

= 0.10.122 =
* Fix: customer rules (logged in, role, phone verified, order count, email domain) now read the customer values instead of a missing path on the WooCommerce customer object.
* Fix: the editor’s “Test rules” button now accepts the nonce field the editor sends, so it no longer reports that the page expired.
* Fix: a “between” rule entered in the builder now saves both bounds and matches values between them.
* Fix: malformed or combined rule sets no longer match everyone or ignore a group; the rule tester rejects malformed rules, unknown operators and a between rule without two values.
* Test: the rule engine now has harness checks for every source and operator, nested groups, the depth guard, missing data, type coercion, invalid JSON, deleted segments and parity between the editor tester and the runtime.

= 0.10.121 =
* Fix: funnel URLs keep their step query var through canonical redirects, and the funnel rewrite rules flush once per plugin version from the router.
* Fix: the router does not redirect or render funnel steps for admin, AJAX, cron or REST requests.
* Test: the router now has harness checks for query vars, rewrite rules and version flush, canonical redirects, 301 forwards from overridden steps, native cart and checkout takeover, and preview order guards.

= 0.10.120 =
* Fix: personal data export and erasure now find abandoned checkout records whose email is empty when their captured phone matches the customer's phone or a phone on another record with that email.
* Fix: the unused manage_checkflow capability is removed from administrators; Checkflow screens keep using manage_woocommerce. Uninstall keeps order charge meta so past orders stay readable.
* Test: saving settings now has a harness check that a stored key the screen does not render survives a save.

= 0.10.119 =
* Fix: a missing database table is now repaired on the next request even when the stored schema version is current, and activation can run twice safely.
* Fix: saving a funnel without a status now stores it as active instead of failing, and updating funnel settings merges them so keys the caller does not send are kept.
* Fix: saving steps keeps unknown settings and keeps a step's id and variants when its key is renamed; the editor now sends the step id with each step.
* Fix: visitors can no longer open a draft or archived funnel by its slug. A manager with preview on can still open it.

= 0.10.118 =
* Fix: the funnel flow diagram now has a keyboard path for every drag action. Alt+↑ or Alt+↓ on a focused box moves that step in the journey list, Enter then Enter on another step links it, and Delete removes its link. Focus stays on the box after each action, and a refused move says why. The drag handle in a step card also responds to ↑ and ↓, and Alt+↑ or Alt+↓ in the journey list keeps focus on the moved step.
* Fix: on a 360 px wide screen the Funnels and Statistics tables scroll inside their card instead of widening the page, the Statistics filters wrap, and a Statistics step header wraps its figures.
* Fix: plugin admin styles use logical margins, borders and insets so right-to-left locales mirror correctly, and the flow diagram keeps its SVG text left to right so card labels stay inside their boxes.

= 0.10.115 =
* Fix: Checkflow → Settings no longer prints the saved SMS API key, SMS secret, JWT shared secret or AI API key back into the page. The saved key fields are empty with a “Saved — leave empty to keep” hint, a blank field keeps the stored value, and a “Remove the saved key” checkbox clears a stored secret.

= 0.10.114 =
* Fix: adding, removing, duplicating or dragging a step or repeating row in the funnel editor now marks the funnel as “Unsaved changes” and warns before you leave the page without saving.
* Fix: the step removal confirmation in the editor is translated.
* Fix: the A/B variant name, traffic weight and “More overrides (JSON)” fields now have accessible labels, and icon-only remove buttons in the step editor name their action for screen readers.

= 0.10.113 =
* Fix: erasing a customer's personal data now removes a pending one-time sign-in code, and it reports data as removed only when something was stored, instead of always claiming the phone number was removed.
* Fix: uninstalling with “Delete all Checkflow data” now also removes the stored phone number, its verification flag and every Checkflow transient (pending codes, request throttles, catalogue cache and charge locks).
* Fix: the SMS “log” gateway no longer writes a one-time sign-in code in clear text to the WooCommerce log outside a local site; the code is masked.
* Fix: signing in with a phone one-time code no longer overwrites a billing phone the customer already entered at checkout.

= 0.10.112 =
* Feature: post-purchase offers with “Charge the saved payment method after purchase” now charge Mollie orders too, off-session as a recurring Mollie payment against the saved customer and mandate. A declined or failed Mollie payment rolls the offer back and restores the order total, and order notes, the pending-charge sweep and Health’s manual settle button match the Stripe, WooPayments, PayPal and Square flow.

= 0.10.111 =
* Feature: the template catalogue pack format now accepts an optional “categories” map, so a remote pack can give its own category keys a readable label that the Templates category filter, search and template cards show.
* Feature: ship the public marketplace catalogue pack at catalogue/checkflow-templates.json with four remote templates (holiday gift checkout, subscription trial, wholesale order form and booking request) and document the pack format in docs/template-pack-format.md.

= 0.10.110 =
* Feature: post-purchase offers with “Charge the saved payment method after purchase” now charge Square for WooCommerce orders too, off-session against the saved card on file. A declined or failed Square charge rolls the offer back and restores the order total, and order notes and the pending-charge sweep match the Stripe, WooPayments and PayPal flow.
* Fix: an order paid with a gateway that has no automatic charge listener is now marked unavailable with an order note that names the gateway and says to charge the extra amount by hand, instead of staying in the “requested” state. Health adds an “Offer one-click charging” check for enabled online gateways with no listener.

= 0.10.109 =
* Feature: post-purchase offers with “Charge the saved payment method after purchase” now charge PayPal Payments orders too, off-session against the saved payment method. A declined or failed PayPal charge rolls the offer back and restores the order total, and order notes and the pending-charge sweep match the Stripe and WooPayments flow.

= 0.10.108 =
* Feature: post-purchase offers with “Charge the saved payment method after purchase” now charge WooPayments orders too, off-session against the saved card. A declined or failed WooPayments charge rolls the offer back and restores the order total, and order notes and the pending-charge sweep match the Stripe flow.

= 0.10.107 =
* Feature: the template library now has its own Templates screen under Checkflow with search, category filters and source filters for built-in starters, add-on templates and the configured remote catalogue. Catalogue packs can add an optional category and tags to each template for search, and template results show their category and source.

= 0.10.106 =
* Fix: the cart takeover is now single-owner like the checkout takeover. Turning it on for another funnel needs the confirmation in Funnel settings and clears the flag on every other funnel; the editor names the current cart owner, Health reports more than one cart owner or a cart flag without a cart step, and imports clear the cart override.

= 0.10.105 =
* Fix: the cart takeover now replaces the WooCommerce cart page in place at /cart/, like the checkout takeover does. The native cart and checkout pages serve the funnel step directly, and the funnel's own cart and checkout step URLs forward to the native pages with a 301.

= 0.10.104 =
* Fix: the link choice box keeps an 8 px margin on both sides of a phone pane instead of touching the right edge.

= 0.10.103 =
* Fix: the link choice box now stays inside the visible flow pane. Before, a box opened near the bottom ran past the pane, made it scroll down, and the scroll bar then made the drawing scroll sideways.

= 0.10.102 =
* Fix: a branch number on a narrow pane no longer sits against the card edge and its port dot. It is placed with a few px of clear space around it.

= 0.10.101 =
* Fix: the link choice box in the flow diagram now wraps a long step title inside its buttons instead of running past the box.

= 0.10.100 =
* Fix: a label or branch number moved in from the right edge is now tested again, and the search keeps looking left, up and down when the new spot is on a card or another label.

= 0.10.99 =
* Fix: a branch bow out of a column now uses the room the sheet leaves instead of reserving that room twice, so the branch bows out again on a phone. The pane still does not scroll.

= 0.10.98 =
* Fix: the flow diagram no longer draws itself at a guessed 900 px width while its tab is closed. It is drawn when the flow tab opens, at the real width of the pane.

= 0.10.97 =
* Change: the three link functions in the flow drawing now return the same object, so a branch, a skip and a normal link are drawn and labelled the same way. No visible change.

= 0.10.96 =
* Change: the flow drawing now sizes itself from one room value. The width past the last card, the narrow-pane fallback and the branch bow limit all read the same constant, and a label or branch number near the right edge is kept inside the sheet, so neither can push the drawing past the pane.

= 0.10.94 =
* Fix: a skip line that bows out of a column no longer runs past the pane. The bypass uses the same canvas cap as a branch bow, so a phone shows the whole line and the pane does not scroll sideways.

= 0.10.93 =
* Fix: a branch in a column no longer pushes the flow drawing wider than its pane. The bow keeps its number inside the sheet, and a label now adds one canvas gap instead of two, so the diagram stops scrolling sideways on a phone.

= 0.10.92 =
* Fix: a link that goes back to an earlier step gets its “Back to …” label, its back-link style and its “goes back to” line in the screen-reader list at every pane width. On a phone the cards stack, so the same link was drawn as a straight rise and lost all three. The direction now comes from the step order, not from the shape of the line.

= 0.10.91 =
* Accessibility: the flow diagram now lists how the steps connect, in text for screen readers: which step goes to which, which step follows the list, a link that goes back, a skip line, and each branch number with the step it goes to. The cards were already announced; the lines, the branch numbers and the back labels were not.

= 0.10.90 =
* Test: the three Node flow checks share one reader for the functions in flow.js. A function with an apostrophe or a brace in a comment no longer breaks the layout and text checks, because the reader skips comments and strings.

* Fix: the flow diagram's “Back to …” label and its back-link class now follow the line that was drawn. A back link that had to fall back to a line under the cards put its label on the curve that was refused, so the label could float on an empty spot. The label sits on the drawn line now, and the plain curve is no longer worked out twice.

= 0.10.89 =
* Change: the flow diagram's link code uses one clearance rule of 14 px in place of four different numbers: a 6 px margin around a card, a 14 px box, an 18 px box and a 22 px inset. A link keeps the same distance from every card it does not join, so one number decides its route, and a label has its own named gap. The drawing is the same: the main, branch and tall funnels show the same lines at desktop and phone width.

= 0.10.88 =
* Change: the flow diagram's link code is shorter and states its rule in one place. The clearance test takes the two cards a link joins, so no caller can forget to leave them out. The route under the cards is built once. The drawing is unchanged.
* Test: the flow link check now draws every link of 14 layouts — rows, columns, a wrap to the next row, tall cards, an unreached card, branches, a skip and a back link — and samples each line. It fails if a line starts away from the card it leaves, ends away from the card it points to, or passes over another card.

= 0.10.87 =
* Change: removed the hidden diagram position field and the code that saved it. The flow diagram lays its cards out from the journey order, so the field was never used. A funnel that still holds old positions keeps them as an unused setting, and the diagram ignores them.

= 0.10.86 =
* Test: a Node check draws a short link between two cards on one row, and between two cards in one column, and fails if the line is not straight. It also checks that a taller card between two cards still makes the link run under it. The bug that this guards is in the 0.10.84 notes.

= 0.10.85 =
* Fix: the flow diagram ignores the card positions stored by an older version and lays every funnel out the same way. Dragging a card reorders the steps now and never stores a position, so an old saved layout only spread its cards far apart, and the same funnel looked different from the next.

= 0.10.84 =
* Fix: the flow diagram draws a link between two cards on one row as a short line between them, instead of looping under the row. The straight line was always refused for touching the two cards it joins, so every normal link took the long detour and the port dot on each card looked like a line to nowhere. Funnels with a saved layout and wider gaps drew the short line, which is why the same diagram looked different in different funnels.

= 0.10.80 =
* Change: the flow diagram places its cards and routes its links with fewer rules and no repeated code. The drawing is the same: a saved layout that no longer fits is still dropped, and a blocked link still takes the shortest clear line.
* Fix: a link between two cards of one row that a taller card blocks now dips under those two cards inside the row, instead of running down below the whole drawing and back up the same line. A curve that starts and ends on two cards leaves those two cards out of its clearance test, so a short clear path is no longer refused for touching the cards it joins.
* Fix: a drop that would leave a step out of the journey is refused, and the reorder notice says which step would be lost. Dropping a card in front of the start step cut the walk there, so every step after it showed as not reached; the journey list now keeps its order. The arrow buttons and a dragged row are refused the same way, and a refused drop on the diagram puts the card back.
* Fix: a link into the next row takes the short way through the gap between the rows when that gap is clear, instead of running down under every card and around the edge of the drawing. A link with no clear line still travels under the cards.
* Fix: the arrow buttons, a dragged row in the journey list, the diagram's own drop and a removed step now clear the saved diagram positions. Before, only a card dropped on the diagram did, so a reordered card kept a spot that belonged to another step.
* Fix: a card can be dragged, and its port dragged onto another card to relink it, with a finger. The drawing allowed the pane to pan, so the browser scrolled instead of dragging; a card and its port now take the touch themselves, and the empty canvas still pans. A pan that cancels a drag drops the half-made link instead of leaving a ghost line.
* Fix: two branches from one step no longer stack their numbers on one spot. Each branch takes its own line down beside the cards, a number is moved along its line when another label is already there, and a number never lands on a card.
* Fix: a card saved under a taller card no longer hides inside it. A saved diagram position was kept as it was, so a card that grew taller (a rule added a line) covered the card below it; a saved layout that no longer fits is dropped and the journey layout is used, which starts every row below the tallest card above.
* Fix: dragging a card in the flow diagram now moves that step in the journey list, so a route that follows the list moves with it. The card snaps to the journey layout instead of staying at a free spot.
* Fix: saving asks about list-order routes only when one really changed since the funnel page opened; a drag that keeps the order, or one that the cart → checkout → thank you order blocks, asks nothing.
* Fix: a link into the next row of the flow diagram no longer runs through a card. A forward link to a lower row goes straight down into the top of its target instead of looping under the row, a link whose curve is not clear travels under every card, and its last short step enters the target on the side the line comes from.
* Fix: a skip or branch bypass goes down and up through a free gap between cards, so it does not cut through a card of the next row.

= 0.10.66 =
* Fix: the flow diagram wraps every rule and branch label inside its card again. A show rule and a skip rule both print, a word longer than the card (an email address) breaks at the edge instead of running over the next card, and a branch name no longer stops at the card border. A rule may use up to 14 lines, a branch name up to 6, and the step title and route 4 and 3, so long text no longer ends in an ellipsis.
* Fix: a “Back to …” label or a branch number is placed on a free part of its link, so it does not sit on a card. A skip or branch link that would run behind a card travels under the row, below every card, and rises to the target's left edge.
* Fix: at desktop width the flow diagram keeps four cards on one row, so the journey reads left to right instead of dropping the fourth card to a second row.
* Fix: on a phone the flow diagram is no longer shrunk to fit the screen (13 px card text became about 6 px). It keeps its size and the canvas scrolls sideways; a finger can pan it.

= 0.10.57 =
* Fix: conversion rates could pass 100%. A rate now divides the sessions that bought by the sessions that viewed, not order rows by sessions, so a visitor with two orders counts once. The overall, per-source, per-step and per-variant figures and the A/B confidence use the same count.

= 0.10.56 =
* Change: the Funnels list names the status (Live / Draft / Archived), shows the first four steps plus “+N more steps”, and moves Edit, Statistics and Delete into the row actions instead of a Delete column.
* Change: Statistics labels the revenue column, prints the step type as a readable name, and explains Confidence and Chance to be best only when a step actually runs an A/B test.
* Change: “Repair revenue” moved into a collapsed Maintenance section with a confirmation, so it no longer sits beside the period filter.
* New: an empty Statistics period shows what to do next — widen the period, open the funnel, or run health checks — instead of a page of zeroed tables.
* New: Health counts the checks and lists problems first; Settings has a jump bar to its four sections; the funnel editor explains each General field in one line and folds the long email-strategy text behind “How generated addresses work”.
* Fix: the archived status pill had no style and rendered as an unstyled pill.

= 0.10.55 =
* Change: saving asks about list-order routes only when a thank-you page continues to another step, or when a step that follows the list now follows a different step than when you opened the funnel. A normal list order keeps the amber notice and the “List order” badge, with no question.

* New: the flow diagram marks the end of the journey with an “End” box and a short line from the last step, so the walk visibly finishes instead of stopping at the edge of a card. A step set to “End of journey here” gets the same mark.

= 0.10.50 =
* Fix: a branch is now drawn as a numbered link, and the step card says where each number goes (“Branch 1 → Thank you”). The branch sentence used to sit cut off on top of the next card.
* Fix: a skip line starts at the step the journey reaches, not at an unreached step that happens to point at the same place.
* Fix: a long step title wraps onto a second line instead of ending in “…”
* Fix: a link between two cards in one column runs straight down, instead of leaving the right side and coming back into the left of the target.
* Fix: the diagram keeps its real text size on a phone instead of shrinking to fit a fixed sheet; the page scrolls through it.
* Fix: a step set to “End of journey here” is no longer reported as pointing at a step that no longer exists.

= 0.10.46 =
* New: the `checkflow_express_layout` filter turns off the checkout express layout. Return false when a payment gateway misbehaves after the wallet block moves; the block then stays where the gateway put it.

= 0.10.45 =
* Fix: four flow steps fit in one row at desktop width again. The layout counted the canvas gutter twice, so it dropped a column that still fitted and pushed the last card to a second row.

= 0.10.44 =
* Fix: flow diagram cards used less text per line than they hold, so a rule ended in “…” after two lines. The rule now uses the full card width and wraps over up to five lines, and the route line has room for 32 characters.
* Fix: the gap between cards is smaller, so a row of four cards keeps more room for text.

= 0.10.43 =
* New: saving now warns when a step's route follows the journey list, because a reorder changes where shoppers go without anyone editing the step. The message names the step, and a thank-you page that goes on to another step gets its own sentence.
* Change: cancelling that warning opens the first such step, where the amber notice and the “List order” badge already sit.

= 0.10.41 =
* Fix: the editor's save check treated “End of journey here” as a missing step and blocked the save. It now accepts the choice.

= 0.10.40 =
* New: “Then go to” has an “End of journey here” choice, so a step that is not last can end the journey. Before this, a thank-you page in the middle of the list always fell through to the step after it.
* New: the flow diagram shows such a step as “End of the journey” and draws no line from it, and the routing box says “End of journey”.

= 0.10.39 =
* New: the journey list marks every step that follows the list order with a “List order” badge, so you can see which routes a reorder would change without opening each step. The badge tooltip gives the full sentence and names the next step.

= 0.10.38 =
* Fix: the routing box said twice that the journey list decides the route. The paragraph under the amber notice is gone, so the box says it once.

= 0.10.37 =
* New: a step whose “Then go to” is empty now shows a notice in its panel, because the journey list decides where that step goes. The notice names the step it falls through to and says that a reorder changes the route.
* New: when the step is a thank-you page, the notice says that most funnels end there, so an accidental fall-through is easy to catch before you save.

= 0.10.36 =
* Fix: flow diagram cards are wider, and a long route or rule wraps onto a second line instead of ending in “…”. The card grows by one line, so the rule text stays readable.

= 0.10.35 =
* Fix: a link that runs back to an earlier step is labelled “Back to …” under its curve, so it no longer reads as a link from the earlier step. Its arrowhead already pointed at the target; the words say it too.

= 0.10.34 =
* Change: the flow diagram now follows the journey instead of the step list. It starts at the entry step, walks the same chain the shopper walks, numbers the boxes in that order and marks the start. Each box says where it goes next (“Next: Thank you”, “Next in list: …”, “End of the journey”), so the line and the sentence agree.
* Change: a step the walk never reaches is drawn apart with a dashed orange edge that says “Not reached from the start step.”, and a line under the diagram names it, so a step that never reaches a shopper can no longer hide in the list.
* Change: a key above the diagram defines every line (solid = where you set it, dotted = next in the list, orange = skipped by a rule, purple = branch) and the summary counts steps, rules, branches and skip rules. A card also shows how many rules and branches it carries, and a link that points at a missing step is named under the diagram.

= 0.10.33 =
* Feature: AI copy variants. A step’s Variants section has “Write variants with AI”, which sends the title and copy on screen to an OpenAI-compatible endpoint set under Checkflow → Settings → AI copy and adds the answer as two variant rows you can read, edit and save. It reads a JSON array, a fenced array, an array of objects or a plain numbered list, asks for no more than three versions, and reports a missing key, an HTTP error, an unreachable endpoint or unreadable copy in the editor instead of failing silently. The request carries the model name and the key as a bearer token; the key is never printed back.

= 0.10.32 =
* Feature: the checkout step gives Apple Pay, Google Pay, Link, PayPal and Amazon Pay buttons a phone-first layout. The first wallet block a gateway renders (Stripe, WooPayments, PayPal Payments, Amazon Pay) moves to the top of the funnel checkout under an “Express checkout” heading, with one full-width button per row and a 44px touch target (48px on a phone), and its own “OR” divider is dropped. The gateway keeps its button and its handlers; only the place and the width change. A rebuilt payment box replaces the block with the fresh one, so totals stay current.

= 0.10.31 =
* Fix: the keyboard link no longer overwrites the next step and orphans the steps in between. Pressing Enter on a step and then Enter on a later step opens the same “next step or skip” choice the mouse drop gives, with focus on the first answer; Escape closes it and puts focus back on the target step. A target with nothing in between still links straight away, and the diagram's help text says so.

= 0.10.30 =
* Feature: a link dropped on a step further down the journey now asks what the merchant means instead of silently linking past the steps between. “Make it the next step” links the two steps directly, and “Skip “X” when a rule matches” opens the skipped step's Conditions with a new skip rule, so the bypass the diagram already draws is written as `skip_conditions` from the diagram itself. Steps between the two ends are found by walking the saved next step (or the list order when none is set).
* Change: the diagram's help text names the choice, and the drop menu is a dialog that Esc or a click outside closes.

= 0.10.29 =
* Fix: in a narrow admin panel the Journey / Funnel settings tab row no longer overlaps itself. The tabs sit 11px below their own box to land on the rule, so a wrapped line of tools had no room and crossed the tabs; the row now keeps that much extra space between wrapped lines, and the tabs themselves can wrap instead of overflowing on a very narrow screen.

= 0.10.28 =
* Fix: step settings follow the same rule as funnel settings. Saving a step now starts from its stored settings and overwrites only the keys the step card owns (content, routing, conditions, rules, bumps, offers, forms, branches and custom code), so a key added by a newer version, an import or a template is no longer dropped when the step is rebuilt. Steps are matched by step key, as before; a step whose key or type changes keeps its unknown keys without changing its rendered ones.

= 0.10.27 =
* Fix: every funnel setting the editor owns now treats a field that is missing from the save as “not on screen” and keeps the stored value, instead of resetting it. The entry step, the flow layout, the sign-in mode and the verified-phone switch all follow the same rule the takeover switches use; the verified-phone switch posts its off state beside the box, and the provider group posts a marker so “no provider ticked” is still saved as none. Stored sign-in settings the editor never shows, such as `auth.message`, also survive a save.

= 0.10.26 =
* Fix: saving a funnel no longer rebuilds its settings from an empty array, which silently dropped any stored key the editor does not render — a setting written by a newer version, an imported funnel or a template. The save now starts from the stored settings and overwrites only the keys Funnel settings owns (the three switches, entry step, flow layout, and the sign-in mode, providers, verified-phone flag and email policy), so an unrelated save keeps the rest.

= 0.10.25 =
* Change: Funnel settings shows the checkout takeover card, its pill and its switch only for a funnel with an actual Checkout step. The cart takeover switch has its own “WooCommerce cart” card, so a cart step alone no longer brings up checkout takeover furniture, and a funnel with both steps shows both cards.
* Fix: the stored checkout email policy keeps its value when the funnel has no Checkout step and the control is therefore not rendered; the same is true when the Checkout step is removed in the save that would have hidden it. Covered end to end by saving a real funnel.

= 0.10.24 =
* Feature: Checkflow → Health has “Settle pending charges now”, which runs the offer-charge reconciliation on demand for stores where WP-Cron is disabled or whose scheduled events were cleared. The card shows how many charges are waiting, the run bypasses the sweep's five-minute lock, and the result says how many were settled and how many are still waiting. The scheduled sweep and the button share the same order query.

= 0.10.23 =
* Fix: the cart and checkout takeover switches are hidden for a funnel without a Cart or Checkout step, and an unticked checkbox posts nothing, so saving such a funnel reset the stored flag as if the merchant had turned it off. Each switch now posts its “off” state beside the box, so a missing field means the control was not shown and the stored value is kept. The progress switch is marked the same way, and only a takeover asked for in the current save is refused when the funnel has no Checkout step, so a kept flag can no longer block saving.

= 0.10.22 =
* Fix: a Stripe charge that timed out or came back as a 5xx no longer removes the offer as if the card had been declined. Those answers are recorded as “unknown” and the offer stays on the order, because Stripe may have charged the card; the reconciliation sweep then settles it, replaying the same idempotency key (which returns the original PaymentIntent instead of charging twice) when no PaymentIntent is known, or reading the stored one. Only a definite decline rolls the offer back. A new `unknown` charge status is visible in the order notes and the shopper is told the payment is being confirmed.

= 0.10.21 =
* Change: failed lead emails are no longer capped at the newest 20. The default is 200 and can be changed under Settings → Data (“Failed lead emails to keep”, 20–2000) or with the `checkflow_failed_email_limit` filter, so a long mail outage keeps the leads it held. When the list is full the oldest failure is still dropped, but the drop is now counted, logged and shown in Health instead of disappearing silently.

= 0.10.20 =
* Fix: saving a funnel without a Checkout step no longer resets its stored checkout email policy to the default now that the control is hidden; the saved policy is kept.
* Fix: the checkout takeover pill, card and email policy now follow an actual Checkout step. A funnel with only a Cart step shows a cart takeover card instead of offering a checkout takeover it cannot perform.

= 0.10.19 =
* Fix: a stored failed lead email whose branch filter returned several recipients is now resent to each valid address instead of failing as one invalid address. The record is removed only when every address is accepted; if any delivery fails it stays with just the addresses that still need the email and the new error.

= 0.10.18 =
* Fix: Tools → Export Personal Data and Erase Personal Data matched a stored failed lead email anywhere inside a submitted value, so erasing `lead@example.com` also removed `notlead@example.com`'s lead. The address is now compared as a whole sanitized value.

= 0.10.17 =
* Fix: an offer charge Stripe left in the `processing` state is checked again every 15 minutes. A PaymentIntent that later succeeded marks the order charged and keeps the item; one that can no longer complete removes the offer from the order, restores the total and records the failure with the Stripe reason, so an order never stays pending forever.

= 0.10.16 =
* Fix: the Funnels screen and the editor no longer use checkout-only wording for funnels without a cart or checkout step. The list is titled Funnels, the editor crumb says Funnel editor, the “WooCommerce checkout unchanged” pill and the cart/checkout takeover card are hidden, the save note and priority description drop the takeover sentence, and the sign-in email policy is shown only for checkout funnels.

= 0.10.15 =
* Fix: a branch email that never reaches wp_mail() because its recipient is missing or removed by the `checkflow_branch_email` filter is now kept under Checkflow → Health with the submitted lead data, like a delivery failure, instead of dropping the lead silently.

= 0.10.14 =
* Fix: refreshing the template catalogue no longer shows a green “Catalogue refresh finished.” notice that contradicted a failed load. The status line next to the Refresh button already reports whether the catalogue loaded or failed.

= 0.10.13 =
* Feature: each failed lead email kept under Checkflow → Health has a Resend button, so a lead can be retried once the store's mail transport is fixed. The saved step and branch rebuild the subject and body with the stored values, a delivered resend is removed from the list, and one that fails again stays with the new error.

= 0.10.12 =
* Feature: each failed lead email kept under Checkflow → Health has a Remove button, so a lead that has been followed up can be deleted right away instead of waiting for the newest-20 limit to push it out.

= 0.10.11 =
* Fix: the failed lead emails kept under Checkflow → Health are now part of Tools → Export Personal Data and Tools → Erase Personal Data. The export lists the submitted values, funnel and step for the visitor's address (not the store's recipient), erasing deletes the stored submissions, and the suggested privacy policy text describes them.

= 0.10.10 =
* Fix: invoice PDFs drop invisible right-to-left marks, zero-width joiners and other formatting characters. tFPDF measures an unmapped character as 65535 units wide, so one of them pushed a Persian address off the page, and characters a font cannot draw printed as empty boxes. A glyph the PDF font genuinely lacks now prints as `?` and is logged, addresses already stored in Arabic presentation forms are shaped again, and the bundled Vazirmatn font plus shaping remains the default for right-to-left text.

= 0.10.9 =
* Feature: the “Charge the saved payment method after purchase” offer switch now charges the card a Stripe order was paid with, off-session and as a separate PaymentIntent, with the keys from the WooCommerce Stripe Gateway (test mode follows the gateway setting). A declined or unauthenticated card removes the offer again, records the reason in the order notes and shows the shopper a notice; an order paid with another gateway keeps the item for the store to charge, as before.
* Fix: invoice PDFs render Persian and Arabic addresses in the bundled Vazirmatn font with correct letter joining, right-to-left order and mirrored brackets, instead of empty boxes or reversed, unjoined letters.

= 0.10.8 =
* Feature: invoices can be downloaded as a server-generated PDF, with the order, billing and shipping details, line items, totals, note and footer from Settings → Invoice. The download is protected by the order key, the order's customer or a store manager.
* Feature: a post-purchase offer can request a charge on the saved payment method. The offer editor has a “Charge the saved payment method after purchase” checkbox; gateways implement `checkflow_charge_upsell` and mark the order meta `_checkflow_offer_charge` as charged or failed.

= 0.10.7 =
* Fix: when a branch lead email is rejected by wp_mail(), the failure and the submitted lead data are kept under Checkflow → Health and in the Checkflow log instead of being lost.

= 0.10.6 =
* Feature: the Template catalogue card shows whether the pack loaded, its template count and any fetch error, with a Refresh control that reloads a pack changed at the same URL.

= 0.10.5 =
* Fix: remote catalogue packs with deeply nested branch rules or field conditions are no longer rejected as invalid JSON.

= 0.10.4 =
* Feature: a new lead-capture funnel emails every submission to the store admin, so the lead survives a cleared WooCommerce session.
* Fix: branch emails and webhooks no longer run from an authenticated funnel preview.

= 0.10.3 =
* Fix: the Journey rail no longer suggests setting up a WooCommerce cart/checkout takeover on funnels that have no cart or checkout step.

= 0.10.2 =
* Fix: geo state, postcode and city field rules now follow the shipping address on the classic checkout, in both the live form and the submitted order.

= 0.10.1 =
* Template catalogue: set a version 1 template-pack URL under Checkflow → Settings → Template catalogue and its valid templates appear in the Funnels gallery next to the bundled ones, marked “Catalogue”. Malformed entries are skipped, bundled ids always win, and packs import as drafts through the same path as starters.
* The pack is cached for 12 hours and a failed fetch for 15 minutes, so a slow or broken catalogue does not delay every Funnels screen. Changing the URL clears the old and new caches.

= 0.10.0 =
* Template library: starting a funnel now shows every starter as a card with its description, step chain and a “Use this template” button, above the JSON/file import.
* Three new starters beyond the three checkout funnels: a lead-capture landing page, a webinar registration and a waitlist with a survey question. They use the plugin’s landing forms and confirmation steps, so a store that sells nothing can still run a funnel.
* `checkflow_funnel_templates` lets a template pack (an add-on, a marketplace source or a site’s own code) register starters in the same map the gallery and import read; a malformed template returns a clear error instead of a PHP warning.

= 0.9.9 =
* **Your fields in the Checkout block.** Fields added under Checkout fields are now registered with WooCommerce's Additional Fields API, so they appear in the block checkout's Order information section, keep their labels, types, select options and required flags, and are saved on the order under the same `_checkflow_<key>` meta the classic checkout and the emails already read. “Show this field when” rules now work for added fields too: the picker lists them, and a rule on the address the order is placed with — the shipping address when the cart needs shipping, the billing address otherwise — or on the cart item count/total or another added field is evaluated in the block's own schema, so the field hides and is required live and the required flag is checked again on the server at checkout. A rule the schema cannot describe (a grouped `any`/`none` set or another source) leaves the field in place. Hiding or requiring WooCommerce's own fields still needs the classic checkout, because the API can only add fields.

= 0.9.8 =
* **Fewer moving parts in audience segments.** The segment editor no longer pushes a new segment into an open rule picker as you type: the editor lives on Settings and the pickers live in a funnel editor, so that sync could never run — pickers now show the store-wide segments that exist when they load, and typing a name only refreshes the `segment.<id>` label on the card. Segment rules now go through the same parser as a step’s conditions (the invalid-JSON message still names the segment), and an import compares segment names and rules directly instead of hashing them. Store-wide scope and each segment’s advanced JSON box are kept: the rows can only say `all`, while `any` (a VIP or a big spender) and `none` (everyone except) only fit the box.

= 0.9.7 =
* **Audience segments show their blast radius.** Under each segment on Settings → Audience segments, the editor now lists every rule that names it: the funnel and step, the variant when it is a variant rule, and whether it is a step condition, skip rule, coupon rule, field visibility rule, offer, bump or branch — including another segment whose rules name it. Removing a segment therefore asks for confirmation and repeats that list before anything is saved, so a segment is never deleted blind. Renaming still keeps the id, so the list is unchanged and no rule is repointed.

= 0.9.6 =
* **Audience segments are store-wide.** A named rule set is now saved once under Settings → Audience segments and offered in every funnel’s rule picker, instead of being saved per funnel and recreated in each one. A segment keeps its id, so rules that already name one keep resolving, and the segment editor lives next to the other store settings rather than in each funnel. Funnels saved before this version are moved into the store-wide list once on upgrade: a segment that only lived on a funnel is imported under the same id, an identical copy is dropped, and a funnel copy that collides with a different store-wide definition is imported as `<id>-2` with that funnel’s rules repointed, so no rule silently changes meaning. A funnel export now carries the store-wide segments it may reference and an import merges them the same way; imports made before this version keep being read. A deleted segment still matches no one, and `is_not` still inverts that.

= 0.9.5 =
* **Branch email destinations.** A branch can now email the lead to your CRM or inbox as well as post a webhook: fill in “Email a CRM or inbox”, the subject and the plain-text body on the branch. `{{step}}`, `{{funnel}}` and `{{data.key}}` tokens work in the subject and body exactly as they do in the webhook payload, a branch with only an email is kept, an address that is not valid is dropped, a branch with no body sends a plain-text summary of the submission, and the `checkflow_branch_email` filter and `checkflow_step_email` action let an integration intercept or replace the message. Nothing is sent in the preview or the WordPress admin.
* **Test this rule from the editor.** Each step’s Conditions now has “Test show rules” and “Test skip rules” under the rule lists. The unsaved rules are evaluated against the request you are looking at right now — cart, customer, checkout fields, the current answer data and the funnel’s audience segments — and the button reports whether they match, in an `aria-live` span, before you save. The check goes through `wp_ajax_checkflow_test_rule` with the `checkflow_test_rule` nonce and `manage_woocommerce`, validates the JSON with `Checkflow_Conditions::validate()` and evaluates with the runtime’s own `Checkflow_Conditions::evaluate()`, so the editor and the storefront agree.
* **Verification.** Re-checked after the interrupted turn: `php -l` is clean on the touched PHP files, `node --check` is clean on `admin.js`, the regression harness reports 145 passed and 0 failed, and `languages/checkflow.pot` was regenerated (754 strings).

= 0.9.4 =
* **Audience segments.** A named rule set is saved once in Funnel settings → Audience segments and reused by every rule set in that funnel: a step’s Conditions or skip rules, a coupon rule, an offer, a bump or a branch. Pick “Audience segments · Name” as the rule source. The runtime evaluates the segment’s rules with the same context an inline rule would get, so an edit reaches every rule that names it; a segment keeps its id when renamed, a deleted segment matches no one (`is not` still inverts that), and a segment may name another segment up to the condition depth guard.
* A segment is offered in every rule picker the next time the editor loads, and a rule that names a removed segment is kept as written instead of being dropped on the next save (the runtime evaluates it as no match).

= 0.9.3 =
* **Auto-stop no longer flips a returning shopper.** `Checkflow_Variants::for_step()` reads the visitor's stored assignment first, so a shopper who already saw the control keeps it; the winner is only served to a visitor with no assignment yet. The winner is then stored like any other pick, so the visitors it is served to keep it when they return, and a winner whose schedule closed still falls back to the weighted pick.

= 0.9.2 =
* **Auto-stop is visible in Statistics.** Every variant row now has a “Chance to be best” after “Confidence”, with a “Leading” pill only when one variant is strictly ahead — a tie or an empty report badges no one — and “not enough data” until the comparison is meaningful. That pill names the variant auto-stop serves. The step header carries `Auto-stop: serving «variant»`, `Auto-stop: waiting for a winner` (with the 100-views / 95% rule in its tooltip) or `Auto-stop: needs a second variant`, so a manager can see why traffic changed.
* The Statistics numbers come from `Checkflow_Stats::variant_report()`, the same report the runtime serves from, built from the views and orders the screen already loaded — no second query and no chance of the screen drifting from what shoppers get. `Checkflow_Stats::auto_stop()` takes that report as an optional third argument for the same reason.

= 0.9.1 =
* **Diagram card layout.** A step with both a show/skip rule and a hook draws each hook on its own line under the rule instead of squeezing the first one to y=78 against the rounded bottom of an 88-high card: the card grows to keep the same baseline-to-bottom room under the last line (106 high with one hook), and every hook is listed instead of only the first with `+N`. Auto-placed rows use the tallest card's height, so a grown card cannot reach into the row below.
* **Back links leave from the port.** A link that points back along a row starts at the node's port dot on its right edge instead of its bottom edge, so the dot the shopper drags from is visibly connected to the loop. Card height is per node, so edges, ports, branch links and the drag ghost all follow a grown card.

= 0.9.0 =
* **Self-stopping A/B tests.** A step can send the rest of its traffic to the winning variant: once every variant has at least 100 views and one is at least 95% likely to convert best (`Checkflow_Stats::probability_to_be_best()` on a flat Beta posterior), `Checkflow_Variants::for_step()` serves it to new visitors instead of the weighted pick. The switch is stored as `settings.variant_autostop`; preview links still open any variant, and a winner whose scheduled window has closed is not served.
* **Add-on step types.** `checkflow_register_step_type( $key, $args )` and the `checkflow_step_types` filter add a step type with its label and optional `render` callback; only the built-in cart, checkout, thank-you, offer and login types lead with a WooCommerce component. The type picker, journey labels, renderer and importer read the registry; an import whose add-on is missing falls back to `custom` instead of creating a step nothing can render.

= 0.7.0 =
* **Builder UX overhaul.** Conditions are now built from pickers, not typed: a grouped source list offers every answer a step collects (“Answers · Step title”), the checkout fields, cart, customer, location, request and time sources, and the value becomes a dropdown of the field's own options (countries for a country field, choices for a select/radio field, Yes/No for booleans). A live sentence under each rule reads it back (“If Answers · Plan is Pro”), and a “Custom key…” option keeps hand-written sources possible.
* **Conditions cover every step and field.** Each step has its own Conditions panel with two plain-language lists: “Skip this step when…” (a matching rule removes the step from the journey) and “Show this step only when…” (every rule must match). Both read `data.<field>` from answers captured on any earlier step, so “if plan is free, skip the upsell” is a single rule. `skip_conditions` is evaluated in `Checkflow_Conditions::step_matches()` before the show rules.
* **The diagram shows the rules.** A conditional step shows its first rule as a badge (hover for all), and a skip rule draws the dashed bypass it creates from the previous step to the step after, labelled with the rule.
* **Less typing everywhere.** Next step, entry step, branch targets and offer accept/decline are step dropdowns; payment/shipping targets are a multi-select of the store's real gateways and rates; the step key fills itself from the title until edited; step content has one-click shortcode chips.
* **Invoice shortcodes and designer.** `[checkflow_invoice]` renders a printable invoice for the current order (thank-you or order-received), with `[checkflow_invoice_button]` for the button alone. Settings → Invoice sets the heading, accent colour, footer, note, logo and SKU visibility; the print action saves the invoice as PDF, and the Download PDF action generates one on the server. Access is limited to the order key, the order's customer, or a store manager.
* Fixed the field-condition hint: checkout fields are read as `data.billing_company`, and the picker now emits that form.

= 0.6.3 =
* The thank-you step no longer renders an empty “Downloads” table: WooCommerce's order-details template prints the heading and column headers whenever `show_downloads` is on, so the flag is now set only for orders that actually contain downloadable items.
* Funnel step URLs now carry the active WPML language, so redirects, progress links and step-to-step navigation keep a Persian shopper under /fa/ instead of dropping back to the English funnel.

= 0.6.2 =
* Multilingual checkout: WooCommerce page IDs are resolved in the active WPML language when WooCommerce Multilingual is absent, so a Persian cart now sends shoppers to `/fa/checkout/` and the funnel's native-checkout override renders there instead of falling back to the default-language page. The Checkout page ships with a Persian translation on this site.
* Funnel step titles and bodies are registered with WPML String Translation (domain “Checkflow funnels”), so the progress bar and step copy can be translated without duplicating funnels; a variant that inherits the step body shares the step's string. `wpml-config.xml` exposes the recovery subject/message/SMS options.
* Cart, checkout and progress styles use logical properties, with a small RTL fallback for the Update cart button, so the coupon row, coupon toggle icon and payment panel mirror correctly on right-to-left storefronts.
* Added Persian (`fa_IR`) translations for the shopper-facing strings: secure-checkout line, continue shopping, login/OTP flow, empty cart, thank-you and offer notices.

= 0.6.1 =
* Shopper-facing polish for the cart and checkout steps: the payment panel and its method description use the funnel's card styling instead of the theme's dark panel and tooltip arrow, and the coupon toggle is a normal bordered box rather than a stray full-width divider.
* The cart coupon row is one inline group again (the theme floated the input to ~80px, clipping the placeholder and stacking the button), and on phones the coupon and quantity controls span the card so nothing is clipped.
* The progress bar keeps only the current step's label on small screens and gives that step the leftover room, so the label is no longer cut off; the checkout icon now renders (the theme's Dashicons build has no credit-card glyph) and the current step carries `aria-current="step"`.

= 0.6.0 =
* Traffic-source attribution: the first front-end request stores a 30-day `checkflow_source` cookie built from `utm_source` (plus `utm_medium`) or the external referrer; every analytics event, including `order_created`, carries it, so the Statistics screen now reports visitors, orders, CVR and revenue per source. Events recorded before this version have no source and are labelled “Unknown”.
* The rule builder gains `visitor.source`, so fields, gateways, shipping, coupons and branches can target a campaign for the rest of the visit instead of only the request that carried the parameters. `request.utm_source` is also persisted now, matching what the rule builder already assumed.

= 0.5.4 =
* Flow diagram links now leave and join the nearest side of each step: a link to a step on another row drops into its top or rises into its bottom, and a link that points back along a row loops underneath the cards instead of running through them. Branch labels sit on their own link and beside it when the link is vertical.
* Dropping a link redraws the diagram straight away and clears the preview line, which previously stayed on the canvas until the next edit.
* The preview line follows the pointer when the diagram is wider than it is tall.

= 0.5.3 =
* Per-variant scheduling: a variant can carry a UTC start and end date. Outside that window it takes no new visitors, while preview links still open it; when every variant is closed the step falls back to its default content.
* Conditional coupons: a step can apply a coupon automatically when its condition matches, using the same sources and operators as every other rule. WooCommerce's own coupon restrictions, usage limits and expiry still decide whether the coupon sticks, and Checkflow never removes a coupon.
* Step content is available as blocks: Checkflow step, progress, login wall, offers and step form render from the block editor through the same shortcodes, so builder pages and block pages share one server-side implementation.
* Funnel responses send `Cache-Control: no-cache` and `Vary: Cookie`, so a shared cache cannot serve one shopper's step, variant or restored cart to another. The headers are filterable with `checkflow_send_cache_headers`.

= 0.5.2 =
* Abandoned checkout recovery works again on an existing install: the recoveries table was created without the resume-token column that capture, reminders and the resume link all use, so every snapshot failed to save and no reminder link could be authorised. The column is now part of the schema, is added in place on upgrade, and rows captured before the fix get their token backfilled.
* A resume link is authorised by the token in its URL. The handler compared the stored token with a freshly computed one instead of the token that was supplied, so any non-empty value in `t` opened the cart; a wrong or missing token is now rejected.
* A resume link now expires seven days after its reminder was sent. The link's age is read from the reminder timestamp, so an old emailed link no longer restores the cart and resets the visitor cookie, while any captured cart whose reminder just went out still works. The window is filterable with `checkflow_resume_link_ttl`.
* Captured recovery carts are deleted after the retention period the privacy policy promises. A new “Delete captured carts after (days)” setting (default 30) is enforced by the daily maintenance job, which previously only trimmed analytics events.
* Opening a resume link keeps the row at Resumed: the checkout page behind the redirect re-captures the restored cart, which used to reopen the row and clear its reminder count immediately. A different cart still reopens it.

= 0.5.1 =
* Saving a funnel no longer duplicates its payment, shipping or step-condition rules. The advanced JSON boxes used to be prefilled with every stored rule, including the ones the rows above already showed, and the next save appended the rows to them again — so each save added another copy. Now those boxes hold only the rules the builder cannot show as rows, and a save merges the two halves with duplicates removed, so the stored rules stop growing. A funnel that already collected duplicates collapses back to one of each the next time it is saved, and deleting a builder row now actually removes the rule.
* A hand-written gateway entry with more than one rule is kept in the JSON box instead of being truncated to its first rule on save.

= 0.5.0 =
* Analytics timestamps are stored in UTC, matching every report window and the retention sweep; rows written before this version are converted once on upgrade. On a store whose timezone is not UTC, conversion and revenue in the previous version were shifted by the offset.
* Fixed bump and offer prices are converted when a currency switcher is active, and fall back to the catalogue price (never a base-currency amount) when no conversion is known. Discount percentages are unaffected.
* Abandoned checkout recovery: the cart and the contact details typed on checkout are captured per visitor session, a reminder is sent after the configured delay, and its link restores the cart, keeps the A/B variant and skips shoppers who already ordered. Email and SMS channels, with tokens for the cart, total and link.
* Funnel export (JSON download from the editor) and import (file or pasted JSON, always as a new draft that never takes the checkout override), plus three starter templates: single-product checkout, phone-gated checkout and checkout with a post-purchase upsell.
* New Health screen: database tables, rewrite rules, checkout override ownership, assigned pages, block/classic checkout, page cache, multi-currency pricing, SMS configuration, analytics volume and recovery state — each with the fix that applies.
* Field-map debug overlay: open any step with ?cf_debug=1 as an administrator to see each mapping's source elements, current values and last copy.
* SMS provider presets for Twilio, Vonage and Kavenegar (endpoint, body and auth filled in), plus an API key, secret and sender field.
* Block checkout: order bumps render inside the Checkout block's order summary and update through the Store API, where the WooCommerce version exposes that slot.
* Privacy: suggested privacy policy text, and personal data export/erasure for stored phone numbers, funnel history and captured carts.
* Translations: a languages/checkflow.pot and explicit textdomain loading for installs that are not on WordPress.org.
* Accessibility: the flow diagram can make and remove links from the keyboard (Enter, Enter, Delete) with a live status message.
* Statistics reports are cached for 60 seconds and the events table gained indexes for reporting and order lookups.

= 0.4.1 =
* Field mapping now also syncs a source that was filled while hidden (for example an Elementor popup or modal form): revealing the container or focusing the field copies its value, so the checkout no longer waits for a keystroke. Reveal mutations are batched into one pass per task and matched against the known source elements, and a reveal (or the submit pass) never replaces a checkout field that already holds a different value, so a shopper's own edit stands unless they type in the mapped source again.

= 0.4.0 =
* Flow builder: a diagram of the journey in the funnel editor. Drag steps to arrange them, drag from a step's connector onto another step to change what comes next, and double-click a link to remove it. Positions are saved with the funnel.
* Checkout fields are editable from a table: hide, require/optional, label, placeholder and default value per field, with no JSON required.
* Hidden fields can be filled automatically: when the store sells to a single country, hiding the country field fills it with that country (and the customer location, shipping and taxes follow).
* Per-field conditional visibility: show or hide a field while another field, a previous answer (data.plan) or cart/geo data matches a rule; incomplete fields are not submitted.
* Form-builder fields gained a default value and a “show only when” rule.
* Payment gateway and shipping method rules are built with rows (when → hide / only allow) instead of JSON, and they can read values submitted on any earlier step.
* Step conditions are honoured everywhere: a step whose conditions do not match is skipped when navigating and when linked to directly.
* Field mapping also picks up a source that was prefilled while hidden (a popup or modal form): revealing it, or focusing it, syncs the value without needing a keystroke.
* Advanced JSON remains available for custom checkout fields and hand-written rule sets.

= 0.3.0 =
* Checkout override is one funnel at a time: the overriding funnel serves its checkout step at the native WooCommerce /checkout/ URL, its old funnel slug forwards there, and unticking the switch restores the native checkout.
* Steps no longer need a WooCommerce component: a “Landing / form page” step renders the built-in form builder or a single button, and a button that already exists on the page (any builder) can be picked by CSS selector.
* Buttons pass the data from their form — or from a chosen data source selector — to the next step as GET or POST; submitted data is held in the session and can prefill fields on later steps.
* Per-step branches: the first matching rule set can redirect to another step and/or call an HTTP webhook with the submitted data, with JSON payload overrides and {{data.field}} tokens.
* Per-step custom CSS and JavaScript (JavaScript only saves for users allowed to publish unfiltered HTML).
* Field prefill from query strings, POST data, cookies or a previous step, by CSS selector or field name.
* Security: captured data is sanitized and capped, selectors are sanitized, CSS cannot import or execute, and webhooks go through WordPress' safe HTTP API.

= 0.2.5 =
* Field mapping now picks up builder fields rendered after page load (popups, AJAX, dynamically injected forms) through one delegated listener set and a single DOM observer, with no duplicate listeners on re-render.
* Field mapping no longer re-fires input/change on the checkout field when its value is already up to date.

= 0.2.4 =
* Field mappings now use one delegated document listener plus a single MutationObserver, so page-builder fields rendered after load (Elementor popups, AJAX and dynamically injected forms) sync to checkout fields without stacking duplicate listeners.

= 0.2.3 =
* Analytics revenue now follows refunds and cancellations: partial refunds reduce the recorded revenue, and cancelled/refunded/failed/trashed orders count as zero.
* Statistics screen gains a Repair revenue action that re-syncs every tracked order's recorded revenue (including historical rows).
* Post-purchase offer acceptance is serialised per order/offer with an atomic option lock, so concurrent requests cannot add the same offer twice.

= 0.2.2 =
* Analytics revenue now follows post-purchase offer acceptance: the order's recorded revenue is updated to the recalculated total, so funnel, step and variant revenue and AOV include upsells.
* Internal cleanup of the offer code (single taken-offers helper, no redundant price variable).

= 0.2.1 =
* Post-purchase offers: the accepted line is priced before it is cached, so order totals now match the line items; accepting or declining returns the shopper to the thank-you step instead of the homepage; offers already taken are no longer rendered.
* Bumps: selection is derived from the cart (not the session), so the checkbox reflects the real cart state, and change handling is delegated so it survives WooCommerce's order-review AJAX refresh.
* Order attribution: the A/B variant is stamped on the order even when checkout is processed through AJAX, falling back to the session like the funnel/step metadata.

= 0.2.0 =
* Funnel builder UX: drag-and-drop step ordering with accessible move up/down buttons and live step numbering.
* Inline A/B variant editing: traffic-weight slider, live split preview and share per variant, content override, hide-default toggle, duplicate and preview actions — still stored in the existing variant settings JSON.
* Page-builder field mapping: connect any field on a builder page to a WooCommerce checkout field; values sync as the shopper types and again on submit.

= 0.1.0 =
* Initial release: funnel engine, A/B variants, OTP/JWT/SSO gate, bumps, offers, conditional rules, analytics.

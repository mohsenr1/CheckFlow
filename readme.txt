=== Checkflow — Checkout Funnels for WooCommerce ===
Contributors: virtualwave
Tags: woocommerce, checkout, funnel, upsell, a-b testing
Requires at least: 6.2
Tested up to: 7.2
Stable tag: 0.10.188
Requires PHP: 7.4
License: GPLv2 or later

Design cart, checkout and thank-you journeys, A/B test every step, gate checkout with phone/JWT/SSO login, and control checkout fields and gateways.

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
* **Funnel export and import** — move a journey between staging and live as one JSON file, or start from the template library: five block-designed starters for checkout, lead capture, booking and waitlist journeys, each with a human photo and a full-width page layout. A filter lets template packs add their own, or a template-pack URL is fetched, validated and cached. Checkflow → Templates lets you search and filter those starters, add-on templates and catalogue packs by category and source.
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

= Can an agent start a funnel for me? =

An agent with access to WordPress abilities can use `checkflow/list-templates` to find starters and `checkflow/create-draft` to import one by template ID with an optional name. Both require the manage_woocommerce capability. When setting up an agent, enable these tools in its allowed abilities. Review the draft in Checkflow before making it live.

You can also run `wp checkflow templates list --search=booking --user=admin` and `wp checkflow templates create wellness-coaching-booking --name="Spring sessions" --user=admin`. Replace admin with your store manager login. The commands return JSON. Each successful create call produces a new draft.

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

= 0.10.188 =
* Ticking or unticking a dummy order bump in the template preview checkout now updates the preview order total.

= 0.10.187 =
* Template previews now show dummy products, cart items, an order bump, offers and a sample order so cart, checkout, upsell, downsell and thank-you steps can be reviewed. The preview bar labels all of it as dummy data.
* Preview checkouts no longer load WooCommerce cart and checkout scripts that refresh the empty session, and preview products use a local illustration. Order bump layout and mobile progress labels are fixed.
* The creator course checkout template includes a sample order bump plus upsell and downsell steps.

= 0.10.186 =
* Browse illustrated templates, preview individual steps and name a draft before importing it. Import JSON directly from Funnels or Templates.
* WordPress abilities and WP-CLI commands let store managers find templates and create drafts.
* Health groups step page problems by funnel, with links to the editor.

= 0.10.185 =
* Fix: template preview POST requests are refused on plugins_loaded, before WooCommerce form handlers on wp_loaded and wp can act on them.

= 0.10.184 =
* Fix: built-in templates now rely on the default block editor builder list instead of repeating the same builder metadata. Harness also covers the confirmed old-row delete path and the missing-funnel guard.

= 0.10.183 =
* Fix: template preview progress matches the current step by key, so unsaved preview steps no longer all count as complete. Progress links in a template preview point to signed preview URLs, not to real funnel steps.

= 0.10.182 =
* Fix: template preview forms are inert on the server. A preview form posts only to its signed preview URL, never to a real funnel, and the preview handler refuses any non-GET request before a form or funnel handler can run.

= 0.10.181 =
* New: the template library is rebuilt from scratch with five block-designed templates. Each one has a human photo, a working form or checkout, a designed confirmation and one of the full-width page layouts. Funnels also get a Page layout setting in Funnel settings.

= 0.10.180 =
* New: template previews have three full-width page layouts: Full width, Full width without header, and Full width without header and footer. The preview bar switches layout, and the step links keep it.

= 0.10.179 =
* New: each template card has a Preview button. It opens the template landing page and its other steps on the front end without creating a funnel. Forms are disabled in the preview.

= 0.10.178 =
* Fix: template cards now show only the Block editor badge. Templates store core block markup inside Checkflow steps and render through Checkflow, so Elementor, Divi, Bricks and Beaver Builder can show the page but cannot edit its blocks.

= 0.10.177 =
* Fix: deleting old rows in Statistics now shows how many events match first and requires typing DELETE to confirm. Delete can target the current funnel only, which is the default, or all funnels.

= 0.10.176 =
* Fix: old-row deletion counts show the full number, invalid old-row actions explain that both an action and a date are needed, and the old-row date check is shared. Template badge markup is simpler.

= 0.10.175 =
* Add: template cards show page builder badges with icons, and the Templates screen has a Page builder filter. Templates work with the block editor, Elementor, Divi, Bricks and Beaver Builder unless a catalogue pack lists a smaller set.

= 0.10.174 =
* Fix: template form contrast is improved. Placeholders, required markers, dark-theme error text and select options on the waitlist template are easier to read, and the lead-magnet small print is white on the gradient.

= 0.10.173 =
* Fix: template import and step saves keep WordPress block comment delimiters, so the designed template pages stay editable blocks and keep their markup through export and import. Scripts and unsafe tags are still removed.

= 0.10.172 =
* New: three designed block-builder templates (Aurora lead magnet, Atelier booking request, Summit waitlist) with hero headers, calls to action, plan lists, quotes, styled forms, matching confirmation pages and custom colours. Each imports as a draft funnel from the Templates screen.

= 0.10.171 =
* Fix: old bot, preview and test events saved before 0.10.169 have no stored user agent. The Statistics maintenance tools can now exclude every event before a UTC date, stop that exclusion, or delete the old rows. Excluded old rows are left out of every report.

= 0.10.170 =
* Fix: step drop-off now follows the real route instead of list order, so branches, skipped or conditional steps and “End of journey here” no longer distort it. Per-variant drop-off is shown in each step’s variant table.

= 0.10.169 =
* Fix: internal traffic is excluded at report time as well as at write time. Events from manager accounts, previews and bots are flagged and left out of totals, step conversion, variant rates and auto-stop, including old admin and preview rows stored before the flag existed.
* Add: the Statistics screen shows the excluded event count and Maintenance has Ignore old test rows and Delete excluded test rows actions.

= 0.10.168 =
* Fix: multi-currency revenue reports store each order’s currency, convert order totals into the store base currency with WooCommerce Multilingual, Aelia or manual exchange rates (Settings → Currency conversion), and group unconverted currencies instead of adding different currencies together. Old order events get their currency backfilled from their WooCommerce orders on upgrade and in Repair revenue; fixed offer and bump prices use the manual rates.
* Add: funnel reports show per-step conversion and drop-off from the previous step, in the Statistics screen and the statistics REST response; source revenue also uses the converted totals and grouped currency breakdown.
* Fix: preview, administrator and bot traffic is left out of A/B view tracking and auto-stop statistics, so test views and winners come only from real shoppers.

= 0.10.167 =
* Fix: abandoned-checkout recovery captures guest contact details from the Checkout Block Store API and captures carts on any checkout page.
* Add: recovery messages carry a signed unsubscribe link that stops reminders; resume links can be reused inside their window but are refused after unsubscribe, conversion or expiry, and repeated opens do not duplicate recovery events.
* Fix: restoring a recovered cart keeps Checkflow offer IDs, offer prices, bump metadata and the session offer price map, so restored offers stay at their original price.
* Fix: charge-enabled post-purchase offers are removed until payment is confirmed; pending charges are re-added only after reconciliation confirms success, with stock, customer email, refunds and analytics kept in sync.

= 0.10.166 =
* Fix: the login wall is enforced on the server for classic checkout, the Store API and Checkflow shortcodes, not only in step rendering; guest checkout attempts are rejected and the thank-you receipt stays visible with its order key.
* Fix: A/B step views record the current step's variant instead of the previous step's session variant, and orders are attributed to every tested step, not only checkout; step and variant reports, auto-stop, and the Statistics screen use those per-step conversions, and revenue updates keep them in sync.

= 0.10.165 =
* Fix: the Templates grid gives each card enough width for a three-step wireframe strip, so the taller icons keep their labels in one row on desktop instead of wrapping.

= 0.10.164 =
* Add: step and template wireframe icons are taller portrait page drawings with more detail and a thinner 1.5 stroke, and each template thumbnail tile shows its step name above the icon.
* Fix: Plugin Check findings across the plugin: escaped the checkout fields email output, prepared the uninstall table drop and privacy queries, added translator comments for every placeholder string, added direct-access guards and coding-standard exclusions for the bundled tFPDF library, and documented the remaining custom-table and external-API queries.
* Fix: readme now declares WordPress 7.2, fits within the short description and changelog limits, and `.pcpignore` excludes development files from Plugin Check.

= 0.10.163 =
* Add: single-colour SVG wireframe thumbnails for every step type (cart, checkout, thank you, offer, login, landing/form, custom and registered add-on types) on the funnel editor step cards, the funnel list and the Templates gallery.
* Add: template cards show a white-background wireframe strip of their steps, including order bump, upsell, downsell and cross-sell tiles when the template includes them.

= 0.10.162 =
* Fix: draft preview links are signed with a nonce for the signed-in editor (and draft builder page previews also carry the WordPress preview nonce), so only editors can open draft content.
* Fix: preview responses send DONOTCACHEPAGE, no-cache headers and noindex robots directives, so page caches never store them and search engines never index them.

= 0.10.161 =
* Fix: when the funnel editor tab regains focus, the Draft/Published badge, Publish page button and page render warning of the step and variant pages refresh, so changes made in another tab show up without a reload.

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

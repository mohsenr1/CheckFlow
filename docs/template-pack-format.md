# Checkflow template pack format

A template pack is one JSON document. The Checkflow template catalogue fetches
a pack from the URL set under **Checkflow → Settings → Template catalogue**,
validates it and shows its templates in **Checkflow → Templates** with the
source **Catalogue**. A template imports as a new draft funnel through the same
path as a built-in starter.

The official public pack is shipped at
[`catalogue/checkflow-templates.json`](../catalogue/checkflow-templates.json).
Host it as a static file and enter its URL in the settings. The site fetches it
from the server, so it must be reachable over HTTP(S) and return
`Content-Type: application/json` (or any JSON body).

## Top-level shape

```json
{
  "format": 1,
  "categories": {
    "holiday": "Holiday sales"
  },
  "templates": {
    "holiday-gift-checkout": {
      "label": "Holiday gift checkout",
      "description": "Cart to checkout to thank you for a gift campaign.",
      "category": "holiday",
      "tags": [ "gift", "seasonal" ],
      "funnel": {
        "name": "Holiday gift checkout",
        "slug": "holiday-gift-checkout",
        "settings": { "progress": 1, "entry_step": "cart" }
      },
      "steps": [
        { "key": "cart", "type": "cart", "title": "Your gifts", "settings": { "next_step": "checkout" } },
        { "key": "checkout", "type": "checkout", "title": "Checkout", "settings": { "next_step": "thankyou" } },
        { "key": "thankyou", "type": "thankyou", "title": "Thank you", "settings": {} }
      ]
    }
  }
}
```

| Field | Required | Notes |
| --- | --- | --- |
| `format` | Yes | Must be `1`. |
| `templates` | Yes | Object of template id → template. An empty or invalid list is an error. |
| `categories` | No | Object of category key → readable label. Up to 50 entries. Keys are sanitized with `sanitize_key()`; labels are plain text. |

Unknown top-level keys are ignored.

## Template entry

| Field | Required | Notes |
| --- | --- | --- |
| `label` | Yes | Plain-text name shown on the card. Must not be blank. |
| `description` | Yes | Plain-text sentence shown on the card. Must not be blank. |
| `funnel` | Yes | Non-empty object with at least a `name`; `slug` and `settings` work as in an exported funnel. |
| `steps` | Yes | Non-empty array of step objects. |
| `category` | No | Category key for the Templates category filter. Defaults to `other` when absent. |
| `tags` | No | Array of strings, or a comma-separated string. Up to 10 plain-text tags are kept. |

A template id must be a lower-case key accepted by `sanitize_key()`, at most 64
characters long, and unique in the pack. The first 100 entries are checked; the
rest are ignored.

Each step needs a non-empty `key` and `type`. A step key must be accepted by
`sanitize_key()`, and keys must be unique inside one template. `title`,
`page_id`, `settings` and `variants` work as in an exported funnel; imported
settings pass through the same sanitizing as a funnel import. Open the template
in the editor after import to review step titles, copy and settings.

Malformed template entries are skipped. A pack with no valid template is
reported as an error and leaves the library unchanged.

## Categories and sources

* Built-in categories use translated labels: `checkout` → “Checkout”,
  `lead-capture` → “Lead capture” and `other` → “Other”.
* For any other category key, a matching entry in the pack's `categories` map
  supplies the readable label. `category` is matched to the map by its
  sanitized key. Without a map entry, the category string is shown as written.
* The Templates screen reads the category label from the template, so the
  category filter and each card show the pack's label. Search also matches the
  label, the template id, label, description, tags, funnel name and step titles,
  keys and types.
* Remote templates have the source `catalogue` and the “Catalogue” pill. The
  source filter shows them alone. Templates registered by an add-on through the
  `checkflow_funnel_templates` filter have the source `pack` (“Add-on”).
* A pack cannot replace a built-in or add-on template: an id that already exists
  keeps the existing template. A template id can be reused in a different pack
  only when the other pack is not loaded at the same time.

## Fetching and caching

* The settings field accepts only HTTP(S) URLs. Leave it empty to turn the
  catalogue off.
* The response may be at most 512 KB. A non-200 response, invalid JSON, a
  missing or wrong `format`, or a pack with no valid templates is an error.
* A valid pack is cached for 12 hours. Change the lifetime with the
  `checkflow_catalogue_ttl` filter (minimum 60 seconds). A failed fetch is
  cached empty for 15 minutes so a broken URL does not slow every screen.
* Use **Refresh catalogue** on the Settings screen, or change the URL, to reload
  it at once. Changing the URL clears the old and new caches.

## Optional add-on registration

Code inside the site or another plugin can add templates without a remote fetch
through the `checkflow_funnel_templates` filter. It receives the bundled
template map and returns the same shape with `label`, `description`, `funnel`,
`steps` and optional `category`/`tags`. Those templates get the source `pack`
unless the filter sets `source` to `bundled`, `pack` or `catalogue`.

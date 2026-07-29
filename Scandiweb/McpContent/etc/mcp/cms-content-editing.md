# Editing CMS content (pages & blocks) on this Hyvä store

This store has **two CMS content layers**. Editing the wrong one is why earlier
attempts "did not work".

1. **Native Magento CMS** — `cms_page` / `cms_block`. Edit with the
   `scandiweb_mcpcontent_cmspage` and `scandiweb_mcpcontent_cmsblock` tools
   (actions: list/get/create/update/delete). These are the source of truth for
   title, identifier, meta, status, store assignment, and the native `content`.

2. **Hyvä liveview CMS** — a companion record per native entity. When a block or
   page has **liveview enabled**, the storefront renders the Hyvä
   `published_content` (a JSON component tree) and **ignores the native
   `content`**. Edit these with `scandiweb_mcpcontent_hyvacms`.

## How to choose

- Call `scandiweb_mcpcontent_cmsblock get` (or `cmspage get`). The response
  includes a `hyva_liveview` block when a Hyvä companion exists.
  - `liveview_enabled: true` → the storefront shows Hyvä content. To change what
    visitors see, use `scandiweb_mcpcontent_hyvacms` (see `hyva-liveview-cms`).
  - no `hyva_liveview`, or `liveview_enabled: false` → edit the native `content`
    with the CMS tool; it renders directly.

## Store scoping (the REST gap this fixes)

`PageInterface`/`BlockInterface` omit `store_id`, so generic REST saves default to
**All Store Views**. These tools accept a `store_id` array (e.g. `[1]` for the
Default Store View, `[0]` for All Store Views) and set it on the model directly.

## Content directives

Native content may contain `{{widget}}`, `{{block}}`, `{{media url=...}}`,
`{{store url=...}}` directives — preserve them exactly; do not "clean up" markup.

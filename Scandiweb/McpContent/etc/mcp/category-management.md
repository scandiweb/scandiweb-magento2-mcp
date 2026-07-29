# Managing categories & the storefront menu

Tool: `scandiweb_mcpcontent_category`.

## Menu / structure

- `tree` — inspect the category tree (id, name, is_active, include_in_menu,
  position, children). Start here to find category IDs.
- `create` — needs `parent_id` and `data.name`. New categories default to
  `is_active=1`, `include_in_menu=1`. Set `url_key`, `description`,
  `landing_page` (a CMS block id), `display_mode`, `is_anchor`, meta fields in
  `data`. `data` accepts **any** category attribute, so also supply the store's
  required custom attributes that have no default — on this store that is
  `enable_subcategory_slider` and `include_in_parent_subcategory_slider`
  (both `0`/`1`); otherwise the save is rejected. `update` does not need them.
- `update` — `category_id` + `data`. Menu visibility/order: `include_in_menu`,
  `is_active`, `position`.
- `move` — re-parent: `category_id` + `parent_id` (+ optional `after_id` sibling).
- `delete` — cascades to subcategories, product links and URL rewrites, so it
  requires `confirm: true`.

## Images (incl. AI-generated) — `upload_image`

The connector has no REST endpoint to upload a category image file; this action
fills that gap.

- Pass `category_id` and `image_base64` (raw base64 or a `data:image/png;base64,…`
  URI). Optional `filename` (sanitized; extension is set from the detected image
  type) and `attribute_code` (default `image`).
- Supported types: JPG, PNG, GIF, WEBP (max 12 MB).
- The file is written to `pub/media/catalog/category/` and the attribute is set to
  `/media/catalog/category/<file>` (this store's convention; renders on the
  storefront). The response returns `stored_value` and the resolved `image_url`.

To insert an AI-generated image: generate the image, base64-encode the bytes,
and call `upload_image`.

## Store scope (global vs per-store-view)

Category fields are EAV attributes, scoped per store. The `store_id` parameter on
create/update/upload_image controls which scope is written:

- **omit `store_id`** (or `0`) → **All Store Views / global** (the default; what the
  admin edits at the "All Store Views" scope). This is almost always what you want.
- `store_id: <view id>` (e.g. `1`) → a per-store-view override for that view only.

Editing global does not touch view-level overrides and vice-versa. (This is different
from CMS pages/blocks, whose `store_id` is an array of store **assignments**, not a
per-store content override, and from Hyvä liveview content, which is always global.)

## Product assignment

`assign_products` — link product `skus` (array) to `category_id`.

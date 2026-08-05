# Managing catalog products

Tool: `scandiweb_mcpcontent_product`.

## Reading

- `list` — paginated product search. Filters: `sku` (LIKE), `name` (LIKE),
  `status` (1 = Enabled, 2 = Disabled), `type_id` (simple, configurable, virtual,
  bundle, grouped, downloadable), `visibility` (1–4), `category_id`. Sorting via
  `sort_by` + `sort_direction`. Returns id, sku, name, type, status, visibility,
  price per item — use `get` for full detail.
- `get` — `sku` (preferred) or `product_id`. Returns the default-Magento
  attribute set (name, descriptions, prices, meta fields, …), stock (qty,
  is_in_stock, manage_stock), `website_ids`, `category_ids`, the media gallery
  (entry_id, file, url, label, roles) and status/visibility labels. Pass
  `store_id` to read a store view's effective values.

## Editing

- `update` — identify by `sku`/`product_id`, pass changed fields in `data`.
  Only **whitelisted default Magento attributes** are applied (the set shipped
  by core Magento modules, verified against `CategorySetup::getDefaultEntities()`):
  - main: name, description, short_description, status, visibility, price,
    special_price / special_from_date / special_to_date, cost, msrp,
    msrp_display_actual_price_type, weight, tax_class_id, url_key, meta_title,
    meta_keyword, meta_description, news_from_date, news_to_date,
    country_of_manufacture, gift_message_available, options_container;
  - core select attributes: **color**, **manufacturer** (values are option IDs —
    see `attribute_options` below);
  - media alt-text labels: image_label, small_image_label, thumbnail_label;
  - design: page_layout, custom_design, custom_design_from, custom_design_to,
    custom_layout, custom_layout_update_file;
  - bundle: price_type, sku_type, weight_type, price_view, shipment_type;
  - downloadable: links_purchased_separately, links_title, samples_title.

  Anything else (project/custom attributes — e.g. Luma sample-data attributes
  like size, activity, gender, which are NOT part of a bare Magento install) is
  **ignored** and echoed back in `ignored_attributes` — see "Extending the
  attribute whitelist" below. Deliberately excluded: media path attributes and
  the gallery (use `upload_image`/`remove_image`), tier_price (not supported
  yet), quantity_and_stock_status (use `stock`), custom_layout_update (raw
  layout XML, blocked in the admin for security), and system-managed fields
  (url_path, minimal_price, has_options, ...).
- Booleans map intuitively for the enum fields: `status: false` → Disabled (2),
  `status: true` → Enabled (1); `visibility: true` → Catalog+Search (4),
  `visibility: false` → Not Visible Individually (1). Integer enum values are
  accepted as-is.
- Attribute-set nuance: EAV silently drops values for attributes that are not
  part of the product's attribute set (e.g. `color` may live only in a
  non-default set). The save response flags such fields in
  `attributes_not_persisted`; on `create`, pass the right `attribute_set_id`.
- `attribute_options` — pass `attribute_code` (e.g. `color`, `manufacturer`,
  `tax_class_id`, or any project attribute) to get the attribute's input type
  and its `{value, label}` option list, plus whether it is currently editable
  through this tool. **Select/multiselect attributes are written with option
  value IDs**, so call this first to map a label ("Red") to its ID; multiselect
  accepts an array or a comma-separated string of IDs.
- Stock: pass `stock: {"qty": 25, "is_in_stock": true}` on create/update
  (applied via the stock registry → legacy stock + default MSI source).
- Assignments: `website_ids` (entity-level) and `category_ids` (replaces the
  existing category assignment) are separate top-level parameters, not `data`.
- `create` — makes a `simple` (default) or `virtual` product. Requires `sku`,
  `data.name`, `data.price`. Defaults: status Enabled, visibility
  Catalog+Search, default attribute set, default store's website. Optional:
  `attribute_set_id`, `stock`, `website_ids`, `category_ids`.
- `delete` — permanent, so it requires `confirm: true`.

## Store scope (global vs per-store-view)

Product fields are EAV attributes, scoped per store view. `store_id` on
get/update controls the scope:

- **omit `store_id`** (or `0`) → **All Store Views / global** (the admin default
  scope). This is almost always what you want.
- `store_id: <view id>` (e.g. `1`) → read/write a per-store-view override for
  that view only. Editing global does not touch view-level overrides and
  vice-versa.

`create` always writes globally. `website_ids`/`category_ids`/stock are
entity-level (never store-scoped).

## Images — `upload_image` / `remove_image`

- `upload_image`: pass `sku` (or `product_id`) and `image_base64` (raw base64 or
  a `data:image/png;base64,…` URI — ideal for inserting an AI-generated image).
  Optional: `filename`, `label` (alt text), `position`, and `types` — the image
  roles to assign: any of `image`, `small_image`, `thumbnail`, `swatch_image`.
  Pass `["image","small_image","thumbnail"]` to make it the main product image.
  Supported: JPG, PNG, GIF, WEBP (max 12 MB). Returns `entry_id`, stored `file`,
  the resolved `image_url` and the roles actually persisted (`types`) — note
  Magento assigns **all** roles to a product's first gallery image when none are
  requested. Unknown role names are ignored and echoed in `ignored_types`.
- `remove_image`: pass `sku` + `entry_id` (entry IDs are listed in
  `media_gallery` of the `get` response).

## Extending the attribute whitelist (per-project custom attributes)

The whitelist intentionally contains only default Magento attributes. To let a
specific project edit its custom attributes, merge extra codes into the tool's
`additionalAttributes` DI argument — in any project module's `etc/di.xml` (do
not modify this module):

```xml
<type name="Scandiweb\McpContent\Tool\ProductTool">
    <arguments>
        <argument name="additionalAttributes" xsi:type="array">
            <item name="my_custom_attribute" xsi:type="string">my_custom_attribute</item>
            <item name="another_attribute" xsi:type="string">another_attribute</item>
        </argument>
    </arguments>
</type>
```

Added attributes become writable through `data` and are included in the `get`
response. Everything else about the tool (ACL, scoping, stock, media) applies
to them automatically.

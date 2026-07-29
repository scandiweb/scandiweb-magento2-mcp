# Hyvä liveview CMS content (what actually renders)

Tool: `scandiweb_mcpcontent_hyvacms`. Use it for any block/page whose
`hyva_liveview.liveview_enabled` is `true` — the native CMS `content` is not
rendered for those.

## Workflow to change visible text

1. `get` with `entity_type` (`block`|`page`) and `entity_id` **or** `identifier`.
   The response includes `editable_nodes` — a flat list of every editable text
   leaf as `{path, uid, key, value}` (keys such as `label`, `value`, `text`,
   `html`, `heading`). Editor/media metadata (image dimensions, file size) is
   pruned out. Pass `include_raw: true` only if you need the full JSON trees.
2. Edit with **`replace_text`**:
   - Simple: pass `search` + `replace` — your exact string is replaced across all
     editable leaves (unrelated fields are untouched because the match is exact).
   - Precise: pass `replacements: [{path, value}, ...]` using `path` values from
     step 1 to set individual leaves.
   By default writes `target: both` (draft **and** published), so the change is
   live immediately. Use `target: draft` to stage without publishing.
3. Re-`get` to confirm (look for your change in `editable_nodes`).

## Content model

`published_content` / `draft_content` are a JSON tree:

```
{ "componentPath": "elements/ROOT.phtml", "contentType": "cms_block",
  "contentId": "6", "uid": "...",
  "content": { "<uid>": { "uid": "...", "component": "tabs",
      "componentPath": "Scandiweb_HyvaCmsComponents::elements/tabs/tabs.phtml",
      "children": [ { "component": "text", "uid": "...",
                      "text": "<p>Visible HTML here</p>", "children": [] } ] } } }
```

- An **editable leaf** is any string under a non-structural key (`label`,
  `value`, `text`, `html`, `heading`, …). `get` lists these as `editable_nodes`
  with their `path`; `replace_text` edits them.
- `set_content` replaces the whole tree (object or JSON string). Prefer
  `replace_text` for edits to avoid corrupting the component structure. Only use
  `set_content` when you have a complete, valid tree (get it with
  `include_raw: true` first).
- Writing to a native entity that has no companion via `set_content` creates one
  with liveview enabled.

`set_liveview_enabled` toggles whether Hyvä content or native content renders.

# Editing Snowdog navigation menus

Tool: `scandiweb_mcpcontent_snowdogmenu`. This store's main navigation is a
Snowdog menu. Snowdog's REST API is **read-only**, so use this tool for any change.

## Menus vs nodes

- A **menu** (`snowmenu_menu`) has `identifier`, `title`, `is_active`, `css_class`
  and a store assignment.
- **Nodes** (`snowmenu_node`) are the menu items, arranged as a tree.

## Workflow

1. `list_menus` → find the menu (id + identifier).
2. `get_menu` (by `menu_id` or `identifier`) → menu fields + the full nested node
   tree (each node has node_id, type, title, content, parent_id, level, position).
3. Edit nodes:
   - `create_node` — needs `menu_id`/`identifier` and `node_data.type`. Set
     `node_data.title` (label) and `node_data.content` (see below). `parent_id`
     (a **node id**) nests it; omit for top level. Omit `position` to append.
   - `update_node` — `node_id` + `node_data` (title, content, classes, target, is_active…).
   - `move_node` — `node_id` + `parent_id` (new parent node, 0 = top) + optional `position`.
   - `delete_node` — `node_id`; `cascade` (default true) also removes descendants.

## Node `type` and what `content` holds

| type | content |
|---|---|
| `custom_url` | the URL (e.g. `/sale`) — set `title` for the label |
| `category` / `category_child` | the **category_id** |
| `cms_page` | the CMS page id |
| `cms_block` | the CMS block id |
| `product` | the product id |
| `wrapper` | grouping node (no link); just a `title` |

`parent_id` references a **node id**, not a category id. `title` is the visible label.

## Menus / scope / cache

- `create_menu` needs `identifier` + `menu_data.title`. `update_menu` by `menu_id`.
- `store_id` (array; `[0]` = All Store Views) sets which stores the menu applies to.
- `delete_menu` cascades to all nodes → requires `confirm: true`.
- Every write cleans the `snowdog_menu_menu_<id>` cache tag automatically, so
  changes appear on the storefront without a manual flush.

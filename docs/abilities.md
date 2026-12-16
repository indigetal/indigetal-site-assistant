# Abilities

Site Assistant's abilities are what the AI uses to read your site. You don't call them yourself: you ask the AI a question, and it calls the abilities it needs.

## How abilities work

- The AI reaches each ability as an MCP tool. Tool names use `-` in place of `/`, for example `indigetal-get-environment`.
- Abilities only read. They are marked to AI clients as read-only, non-destructive, idempotent and closed-world (working only with this site).
- Only users with `indigetal_assistant_review` can run them. Anyone else gets a permission error and no data.
- They are not exposed through WordPress's Abilities REST API, only through Site Assistant's MCP server.
- Every ability's description ends with this instruction to the AI: "The output is the site's saved configuration, not rendered pages. When answering, cite what you read: post ids, block ids, hooks, or file and line."

## `indigetal/get-environment`

Returns the site name and URLs, language, timezone, WordPress, PHP and database versions, environment type, debug and cache constants, object and page cache drop-ins, plugins, must-use plugins, drop-ins, and the active and installed themes. The AI is told to use it first to learn what runs on the site.

Questions it answers: "Which plugins are active, and at which versions?", "Is `WP_DEBUG` on?", "Which theme is active, and what is its parent?"

**Input:** none.

**Output:**

| Field | Contents |
|---|---|
| `site` | `name`, `home`, `siteurl`, `language`, `timezone`. `home` and `siteurl` are the saved settings. |
| `versions` | `wordpress`, `php`, `database`. `php` is the PHP version that ran the ability. |
| `environment_type` | The environment type, such as `production` or `local`. |
| `constants` | `WP_DEBUG`, `WP_DEBUG_LOG`, `SCRIPT_DEBUG`, `WP_CACHE`, `DISABLE_WP_CRON`, `WP_MEMORY_LIMIT` and `WP_ENVIRONMENT_TYPE`, each with its value, or `null` when it is not defined. |
| `cache` | `external_object_cache` (whether a persistent object cache is in use), `advanced_cache_dropin` and `object_cache_dropin` (whether `advanced-cache.php` and `object-cache.php` exist). |
| `plugins` | Every installed plugin: `file`, `name`, `version`, `slug` and `active`. |
| `mu_plugins`, `dropins` | Must-use plugins and drop-ins: `file`, `name` and `version`. |
| `themes` | `active` (`stylesheet`, `name`, `version`, and `parent` with `template`, `name` and `version`, or `null`) and `installed` (`stylesheet`, `name` and `version` of every theme). |

**Limits:** the plugin, must-use plugin, drop-in and theme lists are always complete; this ability has no `limit`. File paths are relative to the WordPress root, and `null` for a file outside it.

**Never returned:** any other constant or setting from `wp-config.php`, so no database credentials, keys or salts.

**Example** (shortened; values are placeholders):

```json
{
  "site": { "name": "My Site", "home": "https://example.com", "siteurl": "https://example.com", "language": "en_US", "timezone": "UTC" },
  "versions": { "wordpress": "7.2", "php": "8.3.0", "database": "…" },
  "environment_type": "production",
  "constants": { "WP_DEBUG": false, "WP_DEBUG_LOG": false, "SCRIPT_DEBUG": false, "WP_CACHE": false, "DISABLE_WP_CRON": null, "WP_MEMORY_LIMIT": "40M", "WP_ENVIRONMENT_TYPE": null },
  "plugins": [
    { "file": "wp-content/plugins/mcp-adapter/mcp-adapter.php", "name": "MCP Adapter", "version": "0.7.3", "slug": "mcp-adapter", "active": true }
  ],
  "themes": { "active": { "stylesheet": "my-child-theme", "name": "My Child Theme", "version": "1.0.0", "parent": { "template": "my-parent-theme", "name": "My Parent Theme", "version": "2.0.0" } } }
}
```

## `indigetal/list-registry`

Lists what is registered on the site, one kind at a time: post types, taxonomies, blocks, patterns, shortcodes, REST routes, rewrite rules, image sizes, roles, menus, sidebars and scheduled events.

Questions it answers: "Which post types have an archive, and at what slug?", "What attributes and defaults does this block have?", "Which patterns are synced?", "Which menu is in the header location?", "Which cron events are scheduled?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `kind` | yes | Which registry to list; one of the 13 kinds below. |
| `search` | no | Text the item must contain, ignoring case. Each kind matches a different field (see the table). |
| `limit` | no | Most items to return, 1–500. Default 100. |

A `limit` of 0 or more than 500 is rejected with an error, not cut down. So is a missing or unknown `kind`.

| Kind | What it lists | `search` matches |
|---|---|---|
| `post_types` | Registered post types with their registration settings | the post type name, such as `page` |
| `taxonomies` | Registered taxonomies with their registration settings | the taxonomy name |
| `block_types` | Registered blocks | the block name, such as `core/paragraph` |
| `block_variations` | Block variations registered in PHP (variations registered only in editor JavaScript are not visible) | the name of the block, not of the variation |
| `patterns` | Registered block patterns and user patterns (`wp_block` posts) | the pattern name for registered patterns; the title for user patterns |
| `shortcodes` | Shortcodes and their callbacks | the shortcode tag |
| `rest_routes` | REST routes with their namespace and methods | the route, such as `/wp/v2/posts` |
| `rewrite_rules` | The saved rewrite rules, read from the stored setting and never regenerated | the rule's pattern |
| `image_sizes` | Image sizes | the size name |
| `roles` | Roles with the capabilities they grant | the role key, such as `editor` |
| `menus` | Navigation menus with their theme locations | the menu name |
| `sidebars` | Sidebars with their widget ids | the sidebar id |
| `cron` | Scheduled cron events | the hook name |

**Output:** `kind`, then `total` (every item that matches `search`), `truncated` (`true` when `total` is more than `limit`) and `items` (the first `limit` matches). Two kinds differ:

- `block_types` adds `detail`, which is `names` or `full`.
- `patterns` returns two lists, `registered` and `user_patterns`, each with its own `total`, `truncated` and `items`. `limit` applies to each list separately. `registered` is `{"unavailable": true}` instead when WordPress's pattern registry cannot be read.

**Never returned:** pattern content, pattern passwords (only whether one is set), cron event arguments, widget settings, menu items, and the full set of post type labels (only the main `label`) and capability maps.

**Example:** `{"kind": "roles", "search": "assistant"}` returns, in `items`, Site Assistant's own role:

```json
{ "role": "indigetal_assistant", "name": "Indigetal Site Assistant", "capabilities": ["read", "indigetal_assistant_review"] }
```

### Fields by kind

Each item has these fields. `block_types` and `patterns` are described in their own sections below.

| Kind | Fields of each item |
|---|---|
| `post_types` | `name`, `label`, `public`, `hierarchical`, `has_archive`, `rewrite`, `query_var`, `show_in_rest`, `rest_base`, `capability_type`, `map_meta_cap`, `_builtin`, and `taxonomies` (the taxonomies attached to it) |
| `taxonomies` | `name`, `label`, `public`, `hierarchical`, `rewrite`, `query_var`, `show_in_rest`, `rest_base`, `object_type` (the post types it is attached to), `_builtin` |
| `block_variations` | `block`, and `variations`: each variation's `name`, `title`, `description`, `scope`, `isDefault`, `isActive` and `attributes`, where set. Only blocks that have variations are listed. |
| `shortcodes` | `tag`, `callback` |
| `rest_routes` | `route`, `namespace`, `methods` (each method once, sorted) |
| `rewrite_rules` | `regex` (the rule's pattern), `query` (what it rewrites to) |
| `image_sizes` | `name`, `width`, `height`, `crop` (`true` or `false`, or a list of crop positions) |
| `roles` | `role`, `name`, `capabilities` (only the capabilities the role grants) |
| `menus` | `id`, `name`, `slug`, `count`, and `locations`: each theme location's `location` and `label`. `label` is `null` when the theme no longer registers that location. |
| `sidebars` | `id`, `name`, `widgets` (widget ids) |
| `cron` | One item per scheduled event: `hook`, `next_run_utc` (`YYYY-MM-DD HH:MM:SS` in UTC), `schedule` (`single` for a one-off event), `interval` (seconds, or `null`) |

Callbacks are written as text: a function name, `Class::method`, `Class::__invoke` for an invokable object, `Closure` (also for blocks rendered from a `block.json` `render` file), another short description of the callable, or `null` when there is none.

### Block types

`block_types` returns names until `search` is narrow:

- With no `search`, or a `search` that matches more than 10 blocks, `detail` is `names` and `items` are block names, such as `"core/paragraph"`.
- With a `search` that matches 10 or fewer blocks, `detail` is `full` and each item has:
  - `name`;
  - `title`, only when the block has one;
  - `attributes`: each attribute's registered schema, such as its `type` and `default`. Attributes that WordPress adds to blocks, such as `className` and `style`, are included. An attribute without a `default` has no registered default;
  - `render_callback`: the PHP code that renders the block, written as described above.

The AI is told to search a block's name to get its attributes, defaults and render callback.

**Example** (shortened): `{"kind": "block_types", "search": "core/latest-posts"}` gives `detail` `full`, and in `items`:

```json
{
  "name": "core/latest-posts",
  "title": "Latest Posts",
  "attributes": { "selectedAuthor": { "type": "number" }, "postsToShow": { "type": "number", "default": 5 } },
  "render_callback": "render_block_core_latest_posts"
}
```

### Patterns

`patterns` returns two lists.

**`registered`:** patterns registered with WordPress's pattern registry, by WordPress, themes and plugins. Listing them makes no requests to the WordPress.org pattern directory. Each has:

- `name`;
- `title`, `source`, `categories`, `inserter`, `blockTypes`, `postTypes` and `templateTypes`, only when the pattern registered them. A missing `inserter` means `true`;
- `filePath`: the pattern's file, relative to the WordPress root, or `null` when it was not registered from a file.

**`user_patterns`:** patterns saved on the site (`wp_block` posts), in any status except trash and auto-draft, in id order. Each has:

- `id`, `title`, `status`;
- `has_password`: whether a password is set (never the password);
- `sync_status`: `synced` when no sync setting is stored (WordPress's default), `unsynced`, or any other stored value as it is stored, such as `partial`. Any value other than `unsynced` is treated as synced;
- `overridable_blocks`: the blocks, at any depth, that have a name in the pattern and a pattern-overrides binding. These are the blocks whose content can change in each place the pattern is used. Each is `name` (the block's name in the pattern) and `block` (its block type);
- `partially_synced`: `true` when the pattern is synced and has at least one overridable block;
- `categories`: the pattern's category slugs.

**Example** (values are placeholders):

```json
{
  "id": 123,
  "title": "Call to action",
  "status": "publish",
  "has_password": false,
  "sync_status": "synced",
  "overridable_blocks": [ { "name": "Button text", "block": "core/button" } ],
  "partially_synced": true,
  "categories": [ "call-to-action" ]
}
```

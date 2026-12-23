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
| `include_usage` | no | `true` adds use counts to each listed pattern (see [Pattern usage](#pattern-usage)). Default `false`. Only kind `patterns` uses it; other kinds ignore it. |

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

Callbacks (`callback` for shortcodes, `render_callback` for block types) are objects with `kind`, `name`, `file`, `line` and `owner`, described in [Callback fields](#callback-fields). A block rendered from a `block.json` `render` file reports the closure WordPress core wraps around that file (in `wp-includes/blocks.php`, owner `core`), not the file itself, even when a plugin registered the block.

### Block types

`block_types` returns names until `search` is narrow:

- With no `search`, or a `search` that matches more than 10 blocks, `detail` is `names` and `items` are block names, such as `"core/paragraph"`.
- With a `search` that matches 10 or fewer blocks, `detail` is `full` and each item has:
  - `name`;
  - `title`, only when the block has one;
  - `attributes`: each attribute's registered schema, such as its `type` and `default`. Attributes that WordPress adds to blocks, such as `className` and `style`, are included. An attribute without a `default` has no registered default;
  - `render_callback`: the PHP code that renders the block, as a callback object (see above), or `null` when the block has none.

The AI is told to search a block's name to get its attributes, defaults and render callback.

**Example** (shortened): `{"kind": "block_types", "search": "core/latest-posts"}` gives `detail` `full`, and in `items`:

```json
{
  "name": "core/latest-posts",
  "title": "Latest Posts",
  "attributes": { "selectedAuthor": { "type": "number" }, "postsToShow": { "type": "number", "default": 5 } },
  "render_callback": { "kind": "function", "name": "render_block_core_latest_posts", "file": "wp-includes/blocks/latest-posts.php", "line": 45, "owner": "core" }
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

### Pattern usage

Ask "Which of my patterns are used, and where?" or "Which patterns look unused?" and the AI lists patterns with `include_usage` set to `true`. Each pattern in `registered` and `user_patterns` then gets `usage`:

| Count | What it counts |
|---|---|
| `synced_use` | References to the pattern (a synced pattern placed in a page) |
| `marked_copy` | Copies of the pattern that still carry WordPress's marker naming the pattern they came from |
| `pattern_block` | Pattern blocks that insert the registered pattern by its name |
| `widget_block` | Uses of any of these kinds inside block widgets (**Appearance → Widgets**) |

**What is counted.** The counts are uses, that is blocks, as [`indigetal/search-usage`](#indigetalsearch-usage) classifies them, not posts. A page holding two copies of a pattern counts 2. In post content, a block is counted once for each kind it is (a block can be both a copy and a reference). In block widgets, each block that uses the pattern counts once, whatever its kind. A block widget is counted when it is stored, whether or not it is placed in a widget area.

**Where it looks.** Post content of every post type in any status except trash and auto-draft, without revisions or autosaves, plus stored block widgets. Nothing else is scanned: theme files, other settings and other widget types are not read.

**Unused patterns.** A pattern whose counts are all 0 also gets `unused_in_scanned_content: true` and a `usage_note`: "Copies inserted without a patternName marker (multi-block inserts, some insert paths) cannot be found." So "unused" means no use was found in what was scanned, not that the pattern is safe to delete. A copy of a multi-block pattern, or one inserted in a way that does not add the marker, looks like ordinary blocks. See [Copies that cannot be found](#copies-that-cannot-be-found).

**Block widgets that could not be read.** The output's `usage_scope.widgets` reports how block widgets were read: `stored` (whether any are saved), `malformed` (the saved widget data could not be read at all) and `skipped` (the number of widget entries in an unexpected shape). When `malformed` is `true` or `skipped` is above 0, uses in those entries are not counted, and the `usage_note` on unused patterns says so: "Some stored block widget entries were malformed or skipped, so uses in them are not counted."

**Compared with `indigetal/search-usage`.** For content saved by the WordPress editor, each pattern's counts equal the totals of a `search-usage` search for that pattern, without revisions: the summed `type_counts` of its post hits, and the summed `occurrences` of its widget hits. The counts can be higher only for block markup written by hand in a form the editor never saves, such as extra spaces inside a block's settings. The usage scan finds such blocks, and a `search-usage` search does not.

Only the patterns returned are counted, so `search` and `limit` work as usual. Listing usage makes no requests outside the site. If the content cannot be read or checked, the whole call returns an error (`indigetal_assistant_query_failed` "Could not read pattern usage." or `indigetal_assistant_match_failed` "Could not confirm pattern uses."), never partial or zero counts.

**Example** (shortened; values are placeholders):

```json
{
  "id": 123,
  "title": "Call to action",
  "usage": { "synced_use": 0, "marked_copy": 0, "pattern_block": 0, "widget_block": 0 },
  "unused_in_scanned_content": true,
  "usage_note": "Copies inserted without a patternName marker (multi-block inserts, some insert paths) cannot be found."
}
```

## `indigetal/get-object`

Reads one saved object: a post of any type (including Content Blocks, patterns and templates), a term, or an option from a short allowlist. It returns what is saved, with secrets masked.

Questions it answers: "What meta and settings does this Content Block have?", "Which posts are children of this page?", "Which theme settings are saved?", "What is the permalink structure?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `type` | yes | `post`, `term` or `option`. |
| `id` | for a post or term, `id` or `slug` | The post or term id. |
| `slug` | for a post or term, `id` or `slug` | The post or term slug, when the id is unknown. A term slug needs `taxonomy`. |
| `taxonomy` | with a term slug | The term's taxonomy. With a term id it is optional; if given, the term must be in it. |
| `name` | for an option | The option name. Only allowlisted options can be read (see Options). |
| `keys` | no | For a large option: the top-level keys to read (see Large options). |
| `limit` | no | Most children to return for a post, 1–500. Default 100. |

Give either `id` or `slug`, not both. Inputs that don't apply to the type are ignored, for example `keys` with a post.

### What the AI can read

- **Any post, in any status.** Drafts, pending, scheduled, private and password-protected posts are returned in full, content included. Only the post's password is masked.
- **Any term**, with all its meta.
- **Only allowlisted options.** Plugins store their settings pages as options, so plugin settings, including API keys and license keys, stay out of reach unless you add their option to the allowlist.
- **Never** user records or user meta. Posts show their author as an id only.

A secret saved in a custom field or a block setting is masked only when its name matches the masking rules below. If a field holding a secret has an unusual name, the AI can read it.

### Posts

**Output:**

| Field | Contents |
|---|---|
| `fields` | The post's database fields: id, title, type, status, slug, author id, dates, parent, menu order and so on. The content is not repeated here. `post_password` shows `[redacted]` when a password is set. |
| `content` | The saved block markup, exactly as stored. If a block setting had to be masked, the content is rebuilt with the masked value in place. |
| `content_redacted` | `true` when a block setting in the content was masked. A rebuilt content may not match the saved text character for character (for example `&` can appear as `&`), even outside the masked setting. |
| `meta` | Every custom field, unserialized, with secrets masked. A field with one value shows that value; a field with several values shows a list. |
| `multi_value_keys` | The fields that have several values. |
| `terms` | For each taxonomy of the post type: the post's terms, each with `id`, `slug` and `name`. |
| `children` | Direct children of any type: `total`, `truncated` and `items` (`id`, `post_type`, `post_status`), in menu order, then id. Trashed posts, auto-drafts and revisions are left out. |
| `revision_count` | How many revisions the post has. |

**Finding a post by slug:** every registered post type is searched. A draft may have no slug until it is published, so look it up by id instead. When several posts share a slug, the error lists them so the AI can ask again by id. Trashed posts and auto-drafts are not found by slug, and neither are posts of a post type that is no longer registered (for example, after its plugin was deactivated). Those posts are also left out of `children`.

### Terms

**Output:** `fields` (the term's database fields: `term_id`, `name`, `slug`, `taxonomy`, `description`, `parent`, `count` and so on), `meta` and `multi_value_keys` as for posts, and `children_count`, the number of direct child terms.

A term in a taxonomy that is no longer registered comes back as not found. When the same term id belongs to two taxonomies, the error asks for `taxonomy`.

Other plugins that change WordPress queries can change `children` and `children_count`.

### Options

**Allowlist:** `home`, `siteurl`, `blogname`, `permalink_structure`, `show_on_front`, `page_on_front`, `page_for_posts`, `posts_per_page`, `template`, `stylesheet`, `gspb_template_replace` (GreenShift's template replacements) and `theme_mods_` followed by the active theme's folder name (the theme's Customizer settings, which hold Blocksy's settings).

**Output:** `name`, `exists` (`false` when the option is not saved, with `value` `null`), `value` with secrets masked, and `value_omitted`.

Asking for any other option returns an error that lists the allowed names.

**Adding an option.** There is no wp-admin screen for this. Add the option name with the `indigetal_assistant_option_allowlist` filter, for example in a must-use plugin (`wp-content/mu-plugins/site-assistant-options.php`):

```php
<?php
add_filter( 'indigetal_assistant_option_allowlist', function ( $allowed ) {
	$allowed[] = 'my_plugin_settings';
	return $allowed;
} );
```

An added option is still masked by key name, but check what it holds before you add it: the AI will read everything else in it.

### Large options

The theme settings option can be very large (around 90 KB on a Blocksy site, mostly the header and footer builder layouts). To save the AI's context:

- **Without `keys`:** an option that holds a list of settings and is larger than 16 KB is not returned whole. Instead, `value` is `null`, `value_omitted` is `true`, `value_bytes` gives its total size, and `key_bytes` lists each top-level setting with its approximate size in bytes. Every other option is returned whole, with `value_omitted` `false`.
- **With `keys`:** `value` holds just those settings, in the order asked. Any that aren't found are listed in `missing_keys`. If none are found, the result is the same as without `keys`, so the AI sees the full list of settings and can ask again. `keys` on an option that holds a single value, such as `permalink_structure`, returns an error.

**For theme settings:** a theme usually saves a setting only after it has been changed in the Customizer. So if a setting is missing, the site has no saved value for it and the theme's default applies, as long as the name is a real setting of the theme. If it isn't, the AI asked for the wrong name.

### What is masked

Masked values show as `[redacted]`. The key name is always kept, so the AI can see that a value exists and ask you for it. Empty values are not masked, so "not set" still shows.

**Custom fields, term meta and options.** A key is masked when any part of it (`name[sub][key]` counts as three parts):

- contains one of: `password`, `passwd`, `passphrase`, `secret`, `token`, `apikey`, `api_key`, `api-key`, `privatekey`, `private_key`, `private-key`, `licensekey`, `license_key`, `licence_key`, `credential`, `activation_key`, `auth_key`, `authkey`, `session_token`, `bearer`, `oauth`, `jwt`, `encryption`, `mail_key`, `capabilities`, `user_level`, `user_pass`, `smtp`, `webhook`;
- has a word, split at anything other than letters and digits, equal to one of: `pass`, `pwd`, `pw`, `key`, `keys`, `salt`, `nonce`, `hash`, `otp`, `totp`, `mfa`, `2fa`, `cookie`, `cvv`, `iban`;
- ends in `api` (for example `openaiapi`);
- or contains `license` or `licence`.

This hides some harmless values too, such as `license_status` or `rest_api`.

**GreenShift's API connector**, wherever its settings are saved:

- request headers keep their names and have their values masked;
- `apiBody` is masked whole;
- in an `apiUrl` text, a password in the address (`https://user:[redacted]@host`) and the value of each query parameter whose name matches the rules above are masked, for example `?key=[redacted]&format=json`.

**Block settings in post content** get the connector rules and the first list above only, so settings such as a query's `meta_key` stay visible. The content is checked only when it contains a connector setting name or a word from the first list.

**Not detected:**

- text inside a block's HTML, as opposed to its settings;
- a secret saved as JSON text or as serialized text inside another value;
- in post content, a header setting with another name, such as `customHeaders`, when nothing else in the content triggers the check.

`content_redacted: false` means no block setting needed masking, not that the content holds no secrets.

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_unknown_type` | `type` is not `post`, `term` or `option`. |
| `indigetal_assistant_missing_identifier` | Neither or both of `id` and `slug`, a post slug with no usable characters, or a term slug without `taxonomy`. |
| `indigetal_assistant_not_found` | No post or term matches. |
| `indigetal_assistant_ambiguous_slug` | Several posts share the slug. The error lists them. |
| `indigetal_assistant_unknown_taxonomy` | `taxonomy` is not registered. |
| `indigetal_assistant_ambiguous_term` | The term id belongs to several taxonomies. Ask again with `taxonomy`. |
| `indigetal_assistant_option_not_allowed` | The option is not on the allowlist. The error lists the allowed names. |
| `indigetal_assistant_option_not_array` | `keys` was given for an option that holds a single value. |

**Example:** `{"type": "option", "name": "theme_mods_my-child-theme"}` (values are placeholders):

```json
{
  "type": "option",
  "name": "theme_mods_my-child-theme",
  "exists": true,
  "value": null,
  "value_omitted": true,
  "value_bytes": 90000,
  "key_bytes": { "header_placements": 34000, "footer_placements": 6700, "custom_logo": 2 }
}
```

Then `{"type": "option", "name": "theme_mods_my-child-theme", "keys": ["custom_logo", "my_guessed_setting"]}` returns:

```json
{
  "type": "option",
  "name": "theme_mods_my-child-theme",
  "exists": true,
  "value": { "custom_logo": 12 },
  "value_omitted": false,
  "missing_keys": [ "my_guessed_setting" ]
}
```

## `indigetal/inspect-blocks`

In the WordPress block editor, select a block to see its settings in the sidebar. To ask how those settings are saved, give the AI the post or Content Block's id and ask it to inspect the blocks. The ability's output is returned to the AI; it is not a screen in wp-admin. The AI can compare the output with what you see in the editor and cite the post and block ids.

The ability reads the saved block tree of a post, Content Block, or pattern. It does not read unsaved editor changes or render the page. For a GreenShift block, you can also ask for its block id to narrow the result.

**Input:**

| Field | Required | Contents |
|---|---|---|
| `post_id` | yes | The post id, a positive integer. |
| `block_id` | no | A non-empty GreenShift block id. Returns all matches in depth-first order; copies can share an id. |
| `max_depth` | no | A non-negative integer limiting the returned tree's depth. Each returned root is depth 0. Without it, the tree is not cut by this setting. |

**Output:** `post_id` and `tree`, a list of blocks. When `block_id` is given, the list contains each matching node, with its original path. A missing post or a block id not found in it returns `indigetal_assistant_not_found`.

Each node has `path` (a chain of zero-based positions), `blockName`, `attrs` and `inner_blocks`. Freeform content is kept as a node with a null `blockName`. A block whose saved attribute JSON could not be parsed has `attrs: null`. Unknown block types are marked `unregistered`.

### Saved settings and defaults

For registered block types, `attrs` includes every registered attribute and every saved key, including saved keys absent from the schema. Each has a `source`:

- `saved`: the value is present in the saved block. The editor may have saved it automatically; it does not necessarily mean someone changed it deliberately.
- `schema_default`: the key was not saved and the block's server-side registered schema supplies the value.
- `unset`: the key was not saved and the schema supplies no non-null default. The editor may still show its own default.

A saved value can fail WordPress's schema validation when the block renders, in which case WordPress can use its default instead. The `saved` label describes storage, not a guarantee of rendered behavior. Editor defaults and render-time defaults can also differ from the registered schema.

**Example** (shortened, with placeholder ids):

```json
{
  "post_id": 123,
  "tree": [{
    "path": [0],
    "blockName": "greenshift-blocks/querygrid",
    "attrs": {
      "id": { "source": "saved", "value": "gsbp-example" },
      "show": { "source": "saved", "value": 20 },
      "offset": { "source": "schema_default", "value": "" },
      "align": { "source": "unset" }
    },
    "inner_blocks": []
  }]
}
```

### Patterns and depth

A `pattern_origin` comes from the block's saved pattern-origin marker. It says where a copy originated; it does not by itself mean the copy stays synced. Origin markers are not present on every copy.

For a `core/block` reference, the tree includes the referenced pattern's `id`, `title`, `status` and `sync_status`, and its blocks as children when the reference can render. An unsynced pattern can still be referenced. A missing, wrong-type, unpublished or password-protected reference is marked `renders_nothing`, as is a cycle. `core/pattern` slugs are looked up in WordPress's registered patterns; missing slugs and cycles are also marked. The ability reads registered pattern content without requesting patterns from the WordPress.org directory.

Expanded children have a `source` identifying the pattern post id or registered slug and their `path` within that source. Their regular `path` locates them in the returned tree. Overrides are reported by name and attribute, including unmatched names and empty values. The report distinguishes legacy shapes and gives a front-end effect for an empty value when it can determine one; an unknown effect is explicitly marked as not determined.

When `max_depth` cuts off children, the node has `children_truncated: true` and `truncation_reason: "max_depth"`; an actual leaf has no truncation marker. A separate pattern-expansion limit of 10 protects against deeply nested references and uses `truncation_reason: "pattern_depth_limit"`. This is a limit on the ability's output, not a claim that the front end renders nothing.

**What is masked:** saved block attributes and schema defaults use the block-attribute masking rules described under [What is masked](#what-is-masked). Keys remain visible and secret values are masked; settings such as `meta_key` and `custom_field_key` are not hidden merely because they contain `key`.

## `indigetal/search-usage`

Finds where something is used in the site's saved content: a block type, a GreenShift block id, a shortcode, a custom field (post meta key), a setting (option name) or a pattern.

Questions it answers: "Which pages use the query grid `gsbp-…`?", "Where is the `[contact-form]` shortcode used?", "Which posts have the `template_type` field?", "Where is my Hero Section pattern used, and do the copies still match it?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `kind` | yes | `block_name`, `block_id`, `shortcode`, `meta_key`, `option` or `pattern`. |
| `value` | yes | What to find, at least one character. For `pattern`, a pattern's numeric id (a `wp_block` post) or a registered pattern's name. |
| `include_revisions` | no | `true` also searches revisions and autosaves. Default `false`. |
| `limit` | no | Most hits to return, 1–500. Default 100. |

**Where it looks.** Post content of every post type in any status except trash and auto-draft. Revisions and autosaves are searched only with `include_revisions`; a revision hit has `post_type` `revision` and a `parent` (the post it belongs to). Pattern searches also read stored block widgets (**Appearance → Widgets**). Theme files are not searched, and settings only as described for `option` below.

**Output:** `kind`, `value`, and `content` with `total`, `truncated` and `items`. Each hit has `id`, `post_type`, `post_status`, `title` and `occurrences` (how many times the post contains the value), plus `parent` for revisions.

| Kind | What counts as a use |
|---|---|
| `block_name` | The block's opening comment in the saved content. A `core/` name is searched without its prefix, as WordPress saves it: `core/paragraph` finds `<!-- wp:paragraph`. |
| `block_id` | A saved block setting `"id":"VALUE"`, the way GreenShift saves its block ids. Copies of a block can share an id. |
| `shortcode` | `[VALUE` followed by the end of the shortcode name, as WordPress recognizes it, so `[gallery` does not match `[gallery-pro`. |
| `meta_key` | Mentions of `"VALUE"` in content, such as a block that reads the field. The output adds `meta`: for each post type, `row_count` (how many saved values use that exact key) and up to five `sample_post_ids`. The key must match exactly, including case. |
| `option` | Mentions of `"VALUE"` in content. The output adds `option`: `exists` and `autoload` (how the option is loaded). The option's value is never returned. |

The meta and option checks look at saved data only. A field that is registered but never saved, or a setting that only exists as a default in code, is not found.

### Pattern searches

A pattern search returns `content` (posts), `widgets` (block widgets) and a `note`. Each hit lists its `uses`: each block that uses the pattern, with its `path` (its position in the post's block tree, as in [`indigetal/inspect-blocks`](#indigetalinspect-blocks)) and `types`. `occurrences` is the number of such blocks, and `type_counts` counts each type.

| Type | What it is |
|---|---|
| `synced_use` | A reference to the synced pattern (a `core/block` whose `ref` is the pattern's id). It lists `override_keys`: the names and attribute names of the content overridden in this place, never the values. `shape` says how the overrides are stored: `content` (current), `overrides` (an older format) or `none`. |
| `marked_copy` | A copy of the pattern that carries WordPress's marker naming the pattern it came from. It reports whether it still matches the pattern (see below). |
| `pattern_block` | A pattern block (`core/pattern`) that inserts the registered pattern by its name. |

Other blocks that save a `ref` setting, such as navigation blocks, are not counted as pattern uses.

**`widgets`:** `stored`, `malformed`, `skipped`, `total`, `truncated` and `items`. Each item has `id` (`widget_block:` and the widget number), `widget_id` (as in a sidebar's widget list, for example `block-12`), `occurrences`, `uses` and `type_counts`. A widget hit shows that the block widget is stored, not whether it is placed in a widget area or shown. To see where it is placed, ask the AI to list the `sidebars` kind with [`indigetal/list-registry`](#indigetallist-registry). `malformed` and `skipped` report widget data that could not be read, as described under [Pattern usage](#pattern-usage).

#### Copies that cannot be found

Every pattern search ends with this `note`: "Copies inserted without a patternName marker (multi-block inserts, some insert paths) cannot be found." WordPress adds the marker only when the pattern is a single block and it is inserted in certain ways, for example from the patterns tab of the inserter. A copy of a pattern made of several blocks, or one inserted in another way, is saved as ordinary blocks with nothing linking it to the pattern. References to a synced pattern do not depend on the marker and are found wherever the search looks.

#### Do copies still match the pattern?

Each `marked_copy` use reports `matches_origin`:

- `true`: the copy's settings equal the pattern's.
- `false`: they differ, and `differing_keys` lists the setting names that differ or are present on only one side. `inner_blocks` in the list means the copy's inner blocks differ in number or block type.
- `null`, with a `reason`: `pattern_missing` when the pattern no longer exists, or "pattern has N top-level blocks" when the pattern is made of several blocks. A marked copy is always a single block, so it cannot be compared with such a pattern.

The comparison uses the copy's block and the pattern's single top-level block, as saved: settings filled in from defaults are not added, the block's `metadata` (its name and marker) is ignored, and inner blocks are compared by number and block type only. A registered pattern is compared with its content as registered now, so blocks that a plugin adds to it ("hooked blocks") after the copy was made show as differences. Secret values are masked on both sides before the comparison, so a copy that differs from the pattern only in a secret value is reported as matching.

A difference usually means the copy was edited after it was inserted, or the pattern was edited later; the saved data does not show which. `differing_keys` names the settings only. To see the values, ask the AI to inspect the blocks of the post at the use's `path` and of the pattern with [`indigetal/inspect-blocks`](#indigetalinspect-blocks).

**Example** (shortened; values are placeholders): `{"kind": "pattern", "value": "123"}` gives, in `content.items`:

```json
{
  "id": 456,
  "post_type": "page",
  "post_status": "publish",
  "title": "Home",
  "occurrences": 1,
  "uses": [ { "path": [2, 0], "types": ["marked_copy"], "matches_origin": false, "differing_keys": ["show"] } ],
  "type_counts": { "synced_use": 0, "marked_copy": 1, "pattern_block": 0 }
}
```

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_invalid_pattern_id` | A numeric pattern id is too large to be an id (larger than PHP's largest integer). |
| `indigetal_assistant_query_failed` | The content, a custom field, a setting, the pattern or the block widgets could not be read. |
| `indigetal_assistant_match_failed` | The found content could not be checked. |

A missing `kind` or `value`, an empty `value`, an unknown `kind` and a `limit` outside 1–500 are rejected before the search runs. A search that finds nothing is not an error: `total` is 0.

## `indigetal/inspect-hook`

Lists the code attached to one WordPress hook (an action or a filter), in the order WordPress runs it, with the file and line of each callback.

Questions it answers: "What changes the main query before it runs?" (`pre_get_posts`), "What runs before the template loads, and could redirect?" (`template_redirect`), "Which plugin filters this value?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `hook` | yes | The hook name, such as `pre_get_posts`. At least one character. |
| `priority` | no | A whole number. Lists only the callbacks at that priority. |
| `limit` | no | Most callbacks to return, 1–500. Default 100. |

**Output:** `hook`, `total` (callbacks found, counted after `priority`), `truncated`, and `items` in the order WordPress runs them: lowest priority first, and within one priority in the order they were added. Each item has:

- `priority`;
- `id`: the key WordPress stores the callback under. For a method of an object it starts with a number that can change from one request to the next;
- `accepted_args`: how many arguments the callback receives;
- the callback fields below.

### Callback fields

The same fields describe block render callbacks and shortcode callbacks in [`indigetal/list-registry`](#indigetallist-registry).

| Field | Contents |
|---|---|
| `kind` | `function`; `closure` (an anonymous function); `static_method` (`Class::method` called on the class); `instance_method` (a method called on an object); `invokable` (an object called as a function); or `unknown`, for a stored value that is none of these. |
| `name` | The function name, or `Class::method`. A closure is named `Closure`, so use its `file` and `line`. An anonymous class is named `class@anonymous`. For `unknown`, `name` is the PHP type of the stored value, such as `integer`. |
| `file` | The file the code is in, relative to the WordPress folder. |
| `line` | The line where the function or method starts. |
| `owner` | `plugin:<folder>` for code in the plugins folder; `theme:<folder>` for code in the themes folder (a child theme and its parent have different folders); `mu-plugin` for must-use plugins; `core` for `wp-includes` and `wp-admin`; `other` for everything else. |

Things to know when reading them:

- `file` and `line` are both `null` for a function built into PHP (such as `trim`), for a function, class or method that does not exist, and for code outside the WordPress folder.
- For an `instance_method`, `name` uses the object's own class, but `file` and `line` point to where the method is written, which can be a parent class's file.
- `other` covers files directly in `wp-content` (drop-ins such as `object-cache.php`), files in the WordPress folder itself (such as `wp-settings.php`), themes in an extra themes folder that a plugin registers, plugins installed as a symbolic link to a folder elsewhere, and callbacks with no file.
- `owner` is read from the file's full path, so it can be set when `file` is `null`, for example when the plugins folder is outside the WordPress folder.

### What it can't see

The ability lists what is attached at the moment it runs. When the AI calls it, that moment is an MCP request through the REST API: plugins and the theme are loaded, but no page is being shown and no admin screen is open.

- Callbacks that are added only while a page is shown, only in wp-admin, or from inside another hook that has not run yet are missing. For example, Blocksy attaches hook Content Blocks on the `wp` action, which runs for page views but not for REST or WP-CLI requests.
- When nothing is found, `total` is 0 and the result has a `note` saying that the list may be incomplete. An empty list does not mean the hook is unused.
- The ability never runs a callback. It reads the list WordPress keeps.

**Example** (shortened): `{"hook": "pre_get_posts", "priority": 10}` gives `total` 5, and among the items:

```json
{
  "priority": 10,
  "id": "4334set_orderby_menu_order",
  "accepted_args": 1,
  "kind": "instance_method",
  "name": "MBCPT\\PostTypeReorder::set_orderby_menu_order",
  "file": "wp-content/plugins/mb-custom-post-type/src/PostTypeReorder.php",
  "line": 277,
  "owner": "plugin:mb-custom-post-type"
}
```

### Errors

`indigetal/inspect-hook` has no errors of its own. A missing or empty `hook`, a `priority` that is not a whole number, a `limit` outside 1–500 and any other input field are rejected before it runs. An unknown hook is not an error: `total` is 0 and the result has the `note`.

## `indigetal/blocksy-content-blocks`

Lists Blocksy Content Blocks so the AI can explain hooks, popups, headers, archive and single replacements, and similar overlays. You see the same items on Blocksy's **Content Blocks** screen.

Questions it answers: "Which Content Block replaces the docs archive?", "Where does this hook run, and is it enabled?", "Why doesn't this single-template block ever show?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `template_type` | no | Only blocks of this type. One of: `hook`, `popup`, `404`, `header`, `footer`, `archive`, `single`, `nothing_found`, `maintenance`. |
| `id` | no | One Content Block id. |
| `limit` | no | Most items to return, 1–500. Default 100. |

A `limit` of 0 or more than 500 is rejected with an error. Asking for an `id` that exists but with a different `template_type` returns an empty list, not an error.

**Output:** `total`, `truncated` and `items`, newest first. Published and unpublished blocks are included; trash and auto-drafts are not. Each item:

| Field | Contents |
|---|---|
| `id`, `title`, `status`, `post_date` | The Content Block post. |
| `template_type` | The type saved on the block. |
| `conditions` | The display rules. Values are masked with the [custom-field rules](#what-is-masked). |
| `template_subtype` | How the block replaces the template. |
| `subtype_source` | `saved` when a subtype is stored, otherwise `default` (Blocksy's default: `canvas` for `single`, `card` for every other type). |
| `note` | `never matches`, only when a `single` or `archive` block has no conditions. |
| Hook fields | For `hook` blocks only: `location`, `priority`, `custom_location`, `additional_locations`, `is_hook_enabled`. Values are masked with the [custom-field rules](#what-is-masked). If a setting was never saved, Blocksy's default is used (`priority` `"10"`, `is_hook_enabled` `"yes"`, empty location strings, no extra locations). |

**Never returned:** the block's content (the layout you edit in the editor).

**Example** (values are placeholders):

```json
{
  "total": 1,
  "truncated": false,
  "items": [
    {
      "id": 12,
      "title": "Docs archive",
      "status": "publish",
      "post_date": "2026-01-15 10:00:00",
      "template_type": "archive",
      "conditions": [ { "id": 1, "type": "include", "rule": "post_type_archive_doc" } ],
      "template_subtype": "canvas",
      "subtype_source": "saved"
    }
  ]
}
```

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_not_found` | The `id` is missing, the post is not a Content Block, or it is in trash or auto-draft. |
| `indigetal_assistant_blocksy_inactive` | Content Blocks need the Blocksy theme and Blocksy Companion Pro, both active. Companion without Pro features also returns this. |

## `indigetal/metabox-content-model`

Lists the Meta Box field groups, fields and relationships registered for a post type, so the AI can tell which custom fields exist and how they are stored. You see the same definitions on Meta Box's **Custom Fields** and **Relationships** screens.

Questions it answers: "What custom fields does this post type have?", "Is this field cloneable?", "Which relationship connects docs to pages, and is that value a custom field?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `post_type` | yes | The post type slug, such as `page`. |
| `limit` | no | Most items to return in each list, 1–500. Default 100. |

A `limit` of 0 or more than 500 is rejected with an error.

**Output:** three lists, each with `total`, `truncated` and `items`. The same `limit` applies to each. A post type with no Meta Box setup returns empty lists (`total` 0), not an error. If MB Relationships is not active, `relationships` is empty.

**Fields.** Each item:

| Field | Contents |
|---|---|
| `id` | The meta key. |
| `type` | The field type, such as `text` or `group`. |
| `name` | The label shown in the editor. |
| `clone` | `true` when the field can have several rows. |
| `storage` | The PHP class that saves values. Ordinary fields use post custom fields. A relationship field reports MB Relationships' storage: its values live in that plugin's table, not in a custom field under this id. |

Nested fields stay inside their parent group and are not listed.

**Meta boxes.** Each item has `id` and `title`. Only boxes whose object type is a post and whose post types include the requested type.

**Relationships.** Included when either side is a post of the requested type. Each item:

| Field | Contents |
|---|---|
| `id` | The relationship id. |
| `from`, `to` | The post type of that side, or `user`, `term` or `model` when the side is not a post. |
| `field_id` | `{id}_to` on the from side and `{id}_from` on the to side. That id also appears in `fields` when that side registered a box. A reciprocal relationship registers only the from box, so `{id}_from` is listed here and not in `fields`. |

**Never returned:** saved field values (the numbers or text entered on a post). Use `indigetal/get-object` to read those.

**Example:** `{"post_type": "doc"}` (values are placeholders):

```json
{
  "fields": {
    "total": 2,
    "truncated": false,
    "items": [
      { "id": "doc_subtitle", "type": "text", "name": "Subtitle", "clone": false, "storage": "RWMB_Post_Storage" },
      { "id": "docs_to_pages_to", "type": "post", "name": "Pages", "clone": true, "storage": "MBR_Storage" }
    ]
  },
  "meta_boxes": {
    "total": 2,
    "truncated": false,
    "items": [
      { "id": "doc-details", "title": "Doc details" },
      { "id": "docs_to_pages_relationships_to", "title": "Connects To" }
    ]
  },
  "relationships": {
    "total": 1,
    "truncated": false,
    "items": [
      { "id": "docs_to_pages", "from": "doc", "to": "page", "field_id": "docs_to_pages_to" }
    ]
  }
}
```

`MBR_Storage` means the connections are in MB Relationships' table, not in a custom field named `docs_to_pages_to`.

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_unknown_post_type` | No post type with that slug is registered. |
| `indigetal_assistant_metabox_inactive` | Meta Box is not active. |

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

Each node has `path` (a chain of zero-based positions), `blockName`, `attrs` and `inner_blocks`. Freeform content is kept as a node with a null `blockName`. A block whose saved attribute JSON could not be parsed has `attrs: null`. Unknown block types are marked `unregistered`. A GreenShift block can also have `greenshift_bindings`, see [What GreenShift blocks read](#what-greenshift-blocks-read).

A saved number that is too large to return is replaced by a text such as `[number out of range: INF]`.

### Saved settings and defaults

For registered block types, `attrs` includes every registered attribute and every saved key, including saved keys absent from the schema. Each has a `source`:

- `saved`: the value is present in the saved block. The editor may have saved it automatically; it does not necessarily mean someone changed it deliberately.
- `html_not_checked`: the key was not saved with the block's settings, and the block's registered schema says that its value is kept in the block's HTML. Examples are the text of a button and the alternative text of an image. The content of a Custom HTML block has this label too. The label has no value, because this ability did not read the HTML. It does not say that the HTML contains a value. It comes before the labels below, so a default of such a key is not shown.
- `schema_default`: the key was not saved and the block's server-side registered schema supplies the value.
- `greenshift_render_default`: only for GreenShift's query grid and advanced listing. The key was not saved and the schema has no default, but GreenShift's code supplies this value when it builds the block. For example, a grid without a saved `data_source` uses `cat`.
- `unset`: the key was not saved, `html_not_checked` does not apply, and neither the schema nor, for those two blocks, GreenShift's code supplies a value. The editor may still show its own default.

To read a value labeled `html_not_checked`, the AI uses [`indigetal/get-object`](#indigetalget-object) with the id of the post in which the block is saved, and looks in the raw content. For a block inside a synced pattern, that is the pattern's post id, given in the block's own `source`. A pattern registered by a theme or plugin is not a post, so `indigetal/get-object` cannot read it.

For the **HTML anchor** setting, `unset` does not prove that the block has no anchor. A block's HTML can contain an `id` that is missing from its saved settings, and the registered schema of most blocks does not point to the HTML for it.

The `saved` label describes what is stored, not what the page uses. WordPress can reject a saved value when it builds the page, for example a number where the block expects text. Such a setting also has `renders_as`: what WordPress uses instead, with the label `schema_default`, `greenshift_render_default` or `unset`. So `"source": "saved", "value": 1` with `renders_as` `"0"` means that 1 is stored, but the block falls back to `"0"`.

- `renders_as` appears only for blocks that are built when the page is shown. Block bindings and other code can still change the value afterwards.
- `renders_as` is never `html_not_checked`, because WordPress does not read the HTML to replace a rejected value. The block's HTML can still contain another value.
- A masked value is not checked, so a rejected one has no `renders_as`.
- Editor defaults can also differ from the registered schema.

Two more keys can appear on a query grid or advanced listing:

- `defaults_unverified` is `true` when your version of the Greenshift Query and Meta Addon is not the one Site Assistant's copy of the defaults comes from. `defaults_copied_from` and `defaults_installed` give both versions.
- `render_defaults_error` says why GreenShift's defaults could not be worked out. No setting then has the label `greenshift_render_default`.

To see all settings of such a block with the defaults filled in, and the query they lead to, the AI uses [`indigetal/greenshift-query`](#indigetalgreenshift-query). The saved settings, such as the source chosen under **Data query**, do not show which posts the block lists, because that can depend on the page. The AI should therefore check the block's query for the page you ask about. Other code on the site can still change the posts that visitors see. To check the fields and options that the blocks read, it uses [`indigetal/greenshift-bindings`](#indigetalgreenshift-bindings).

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
      "cat_name": { "source": "greenshift_render_default", "value": "" },
      "align": { "source": "unset" }
    },
    "inner_blocks": []
  }]
}
```

### What GreenShift blocks read

`greenshift_bindings` lists the fields, options and other stored names that a GreenShift block reads. It shows names and settings, never the stored values. For example, an element that shows the title of the current post has:

```json
"greenshift_bindings": [{
  "kind": "post_field", "key": "post_title", "attribute": "dynamictext.dynamicPostData",
  "extra": { "type": "postdata", "data": "post_title", "source": "latest_item", "gate": "post_field" }
}]
```

- `kind`, `key`, `attribute` and `extra` mean the same as in `indigetal/greenshift-bindings`. See [What is read](#what-is-read) and [Details in `extra`](#details-in-extra).
- `gate` in `extra` names the GreenShift check that applies to the name. It does not say whether GreenShift allows the name.
- These are names only, not checked. To find out whether GreenShift allows a name, whether Meta Box knows the field, and whose value it is, ask the AI to use [`indigetal/greenshift-bindings`](#indigetalgreenshift-bindings).
- A block without `greenshift_bindings` can still be dynamic, because some settings are not covered. See [What an empty list does not prove](#what-an-empty-list-does-not-prove).
- When `max_depth` leaves out blocks, their bindings are left out too.
- With `block_id`, a `repeater_path` in `extra` can point to a repeater outside the returned blocks.
- If a block has `attrs: null`, its saved settings could not be read. It then has no `greenshift_bindings`, or, for a Meta block or a repeater, one with the problem `no_key`.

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

The same fields describe block render callbacks and shortcode callbacks in [`indigetal/list-registry`](#indigetallist-registry), and the callbacks in [`indigetal/describe-url`](#indigetaldescribe-url).

| Field | Contents |
|---|---|
| `kind` | `function`; `closure` (an anonymous function); `static_method` (`Class::method` called on the class); `instance_method` (a method called on an object); `invokable` (an object called as a function); or `unknown`, for a stored value that is none of these. |
| `name` | The function name, or `Class::method`. A closure is named `Closure`, so use its `file` and `line`. An anonymous class is named `class@anonymous`. For `unknown`, `name` is the PHP type of the stored value, such as `integer`. |
| `file` | The file the code is in, relative to the WordPress folder. |
| `line` | The line where the function or method starts. |
| `owner` | `plugin:<folder>` for code in the plugins folder; `theme:<folder>` for code in the themes folder (a child theme and its parent have different folders); `mu-plugin` for must-use plugins, whose code [`indigetal/read-code`](#indigetalread-code) refuses with the reason `outside`; `core` for `wp-includes` and `wp-admin`; `other` for everything else. |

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

## `indigetal/read-code`

Returns numbered lines of one code file installed on your site, at the version the site is running. The AI uses it to read the code that another ability pointed to, such as a callback's `file` and `line` from [`indigetal/inspect-hook`](#indigetalinspect-hook).

Questions it answers: "What does this `pre_get_posts` callback actually do?", "Which setting does GreenShift check before it lists a post's children?", "Which version of this plugin is installed?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `path` | yes | The file, relative to the WordPress folder, such as `wp-content/plugins/greenshiftquery/query.php`. At least one character. |
| `start_line` | no | First line to return. A whole number of 1 or more. Default 1. |
| `end_line` | no | Last line to return. A whole number of 1 or more. Default `start_line` + 199, so 200 lines. |

Line numbers above 2,097,152 and any other input field are rejected before it runs.

**Output:**

- `path`: the file's real path relative to the WordPress folder, after `..` and symbolic links are followed.
- `total_lines`: how many lines the file has.
- `start_line`, and `end_line`: the last line actually returned. Asking past the end of the file is fine: `end_line` is then the file's last line.
- `lines`: each with `line` (its number) and `text`. A line longer than 2,000 characters is cut to 2,000 and has `cut: true`. Bytes that are not valid UTF-8 are replaced with the character �.
- `truncated`: `true` when one of two limits stopped the result before `end_line`. One call returns at most 400 lines, and at most 100 KB (102,400 bytes) of line text. Reaching the end of the file is not truncation. To read on, call again from the line after `end_line`.
- `package`: the plugin or theme the file belongs to, with `type` (`plugin` or `theme`), `slug` (its folder), `name` and `version`, read from the plugin or theme header without running its code. It is `null` for `wp-includes` and `wp-admin`, and for a folder WordPress does not recognize as a plugin or theme.

### What can't be read

`indigetal/read-code` and [`indigetal/grep-code`](#indigetalgrep-code) open only:

- files under `wp-content/plugins`, `wp-content/themes`, `wp-includes` and `wp-admin`;
- of the types `.php`, `.js`, `.json`, `.css`, `.html`, `.txt` and `.md`;
- up to 2 MB.

Everything else is refused, including:

- must-use plugins (`wp-content/mu-plugins`), so a callback that `indigetal/inspect-hook` reports with owner `mu-plugin` can't be read;
- drop-ins and other files directly in `wp-content`, and files in the WordPress folder itself, such as `wp-settings.php`;
- `wp-config.php`, by name, in any folder and in any mix of upper and lower case;
- the uploads folder.

The path is resolved first: `..` and symbolic links are followed, and the rules apply to where the file really is. A plugin or theme installed as a symbolic link to a folder outside the four folders is refused.

**Secrets inside plugin and theme folders are not hidden.** If a plugin or theme stores a license key or another secret in a file inside its own folder, these abilities can read it. Unlike [`indigetal/get-object`](#what-is-masked), they mask nothing. Plugins shouldn't keep secrets there, because WordPress replaces a plugin's folder when it updates the plugin. If one of your plugins does, keep that in mind before you connect an AI.

A refused path returns `indigetal_assistant_path_denied` with the path and one of these reasons, checked in this order:

| Reason | When |
|---|---|
| `missing` | Nothing exists at the path. |
| `outside` | The path is not under one of the four folders. |
| `uploads` | The path is inside the uploads folder. You see this reason only if the uploads folder was moved inside one of the four folders; in its usual place, `wp-content/uploads`, the reason is `outside`. |
| `directory` | The path is a folder. `indigetal/read-code` needs a file; `indigetal/grep-code` accepts folders. |
| `wp_config` | The file is named `wp-config.php`. |
| `type` | The file type is not one of the seven listed above. |
| `size` | The file is larger than 2 MB. |
| `unreadable` | PHP can't read the file. |

Because `missing` is checked first, the reason tells the AI whether a path exists on the server, even outside the folders it can read. Nothing else about such a path is returned: no contents, size or type.

**Example** (shortened): `{"path": "wp-content/plugins/greenshiftquery/query.php", "start_line": 1017, "end_line": 1019}` gives:

```json
{
  "path": "wp-content/plugins/greenshiftquery/query.php",
  "total_lines": 1768,
  "start_line": 1017,
  "end_line": 1019,
  "truncated": false,
  "lines": [
    { "line": 1017, "text": "\t\t\t} elseif ($filter_args->data_source == 'currentchilds') {" },
    { "line": 1018, "text": "\t\t\t\t$args = array(" },
    { "line": 1019, "text": "\t\t\t\t\t'post_status' => 'publish'," }
  ],
  "package": { "type": "plugin", "slug": "greenshiftquery", "name": "Greenshift Query and Meta Addon", "version": "5.9.9.2" }
}
```

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_path_denied` | The path is refused. The data holds `path` and `reason` (see the table above). The path is checked before the line numbers. |
| `indigetal_assistant_invalid_range` | `end_line` is before `start_line` (the data holds both), or `start_line` is past the end of the file (the data holds `start_line` and `total_lines`). Reading an empty file from line 1 is not an error: `lines` is empty. |
| `indigetal_assistant_read_failed` | The file passed every check but could not be read. The data holds `path`. |

## `indigetal/grep-code`

Searches the code installed on your site for text or a regular expression, in one file or a whole folder, and returns each matching line with its file and line number. The AI uses it to find where a hook is added, where a setting is read, or which plugin defines a function, and then reads the code around it with [`indigetal/read-code`](#indigetalread-code).

Questions it answers: "Which code filters GreenShift's query grid?", "Where is this shortcode registered?", "Does any plugin call `remove_action` on this hook?"

**Input:**

| Field | Required | Contents |
|---|---|---|
| `pattern` | yes | The text to find, such as `gspb_module_args_query_id`. At least one character. |
| `path` | yes | A file or a folder, relative to the WordPress folder, such as `wp-content/plugins/greenshiftquery`. |
| `regex` | no | `true` to treat `pattern` as a regular expression. Default `false`. |
| `context` | no | Lines to return before and after each match, 0–3. Default 0. |
| `limit` | no | Most matches to return, 1–500. Default 100. |

A missing or empty `pattern` or `path`, a `regex` that is not `true` or `false`, a `context` outside 0–3, a `limit` outside 1–500 and any other input field are rejected before it runs.

The same files can be searched as read: see [What can't be read](#what-cant-be-read). A folder is searched with everything in it, including subfolders.

**Output:**

- `path`: the file or folder searched, as its real path relative to the WordPress folder.
- `files_searched` and `files_skipped`: see [Large folders](#large-folders).
- `file_limit_reached`: `true` when the folder held more than 20,000 files.
- `truncated` and `matches`, in sorted path order and then by line number. Each match has:
  - `file` and `line`, numbered the way `indigetal/read-code` numbers lines;
  - `text`: an excerpt around the first match on the line. It holds up to 200 characters before the match, the match itself (cut at 200 characters) and up to 200 characters after it. It has `cut: true` when anything was left out. A line with several matches appears once;
  - `before` and `after`, only when `context` is more than 0: the lines around the match, each with `line` and `text`, cut at 2,000 characters with `cut: true`. Near the start or end of a file these lists are shorter.

**`limit` and `truncated`.** There is no `total`. The search stops as soon as it finds more matches than `limit`, so it can't count them all, and `truncated` is `true` when more matches exist. The returned text (excerpts and context lines together) also stops at 100 KB. When that happens, `truncated` is `true` even with fewer than `limit` matches. In both cases, narrow the search: a smaller folder, a more specific pattern or less `context`.

### Literal and regular-expression search

By default `pattern` is matched exactly as written, and the match is case-sensitive: `GSPB` does not find `gspb`.

With `regex` `true`, `pattern` is a PCRE regular expression (the kind PHP's `preg_match` uses), written bare:

- No delimiters and no flags. `/foo/i` searches for the text `/foo/i`, slashes included. For a case-insensitive search, start the pattern with `(?i)`, as in `(?i)gspb_module_args_query_id`.
- The pattern matches bytes, not characters, so `(?i)`, `\w` and `.` work for ASCII characters only.
- Each line is searched on its own, so a match never spans two lines.

A pattern that is not a valid regular expression returns `indigetal_assistant_invalid_regex` with the reason. A pattern that fails partway through the search returns `indigetal_assistant_regex_failed` with the file and line where it failed, never an empty result. For example, a pattern can run past PHP's backtracking limit on a long line. Simplify the pattern and search again.

### Large folders

- **Skipped files.** Inside a folder, a file that can't be read is not searched and is counted in `files_skipped`. This covers other file types, files over 2 MB, `wp-config.php` and files PHP can't read. `files_searched` counts the files searched. Symbolic links to folders are not followed. Each one counts once in `files_skipped`.
- **The counts cover only the files reached.** A search that stops at `limit` or at 100 KB leaves the remaining files unsearched and uncounted.
- **The 20,000-file limit.** A search covers at most 20,000 files. In a larger folder, `file_limit_reached` is `true`. The 20,000 files searched are not the first 20,000 in alphabetical order, because which ones are included depends on the order the server lists them. Search a narrower folder, such as one plugin's folder, to cover everything.
- **Folders that can't be opened.** A subfolder PHP can't open is passed over and counted in neither number. `files_searched` and `files_skipped` both 0 for a folder that has files can mean the folder could not be opened. This case has not been tested.
- **Time.** In testing, a literal search of a plugins folder of about 16,000 files took about 4 seconds. A regular expression can take longer, and so can a slower server. A search through the AI runs as a web request, so a very large search can run into the server's PHP time limit. If a search is slow or reports `file_limit_reached`, search one plugin's folder.

**Example** (shortened to the first match): `{"pattern": "gspb_module_args_query_id", "path": "wp-content/plugins/greenshiftquery/blockrender/querygrid", "context": 1}` gives:

```json
{
  "path": "wp-content/plugins/greenshiftquery/blockrender/querygrid",
  "files_searched": 2,
  "files_skipped": 0,
  "file_limit_reached": false,
  "truncated": false,
  "matches": [
    {
      "file": "wp-content/plugins/greenshiftquery/blockrender/querygrid/block.php",
      "line": 366,
      "text": "\t\t\t$args = apply_filters('gspb_module_args_query_id', $args, $block_instance['attrs']['id']);",
      "before": [ { "line": 365, "text": "\t\t\t$args = apply_filters('gspb_module_args_query', $args);" } ],
      "after": [ { "line": 367, "text": "\t\t\tif($enableFacetWP){" } ]
    }
  ]
}
```

The full result also lists `block.php` line 525.

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_path_denied` | The file or folder given in `path` is refused. The data holds `path` and `reason` ([reasons](#what-cant-be-read)). A folder is accepted. A file given directly gets every file check, so a file PHP can't read is refused with `unreadable`. The path is checked before the pattern. |
| `indigetal_assistant_invalid_regex` | With `regex` `true`, the pattern is not a valid regular expression. The data holds `error`, the reason, such as `Compilation failed: missing closing parenthesis at offset 1`. |
| `indigetal_assistant_regex_failed` | With `regex` `true`, the pattern failed while searching. The data holds `file`, `line` and `error`. The search stops, and matches found before the failure are not returned. |

`indigetal/grep-code` never returns `indigetal_assistant_read_failed`.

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

**Never returned:** saved field values (the numbers or text entered on a post). Use `indigetal/get-object` to read those. To see which GreenShift blocks of a post read these fields, use [`indigetal/greenshift-bindings`](#indigetalgreenshift-bindings).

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

## `indigetal/describe-url`

Works out how WordPress reads one address on your site: which saved rewrite rule matches, what the page is about, which posts the main query finds, which theme file draws it, and whether a Blocksy Content Block or a GreenShift template takes that file's place. It simulates the request inside WordPress. The page is not opened or drawn.

Questions it answers: "Where does the layout of this page come from?", "Why does this address give a 404?", "Which Content Block replaces the docs archive?", "What could redirect this page?"

The output is data for the AI, not a report for you to read. Ask your question in plain words, and ask the AI which fields its answer rests on.

**Input:**

| Field | Required | Contents |
|---|---|---|
| `url` | yes | A path starting with `/`, such as `/docs/`, or a full URL on this site. A query string is used; a `#fragment` is ignored. |
| `limit` | no | Most items to return in each limited list, 1–500. Default 100. |

**Output:**

| Field | Contents |
|---|---|
| `path` | The path WordPress matches, without the slashes at either end. Empty for the home page. |
| `matched_rule`, `matched_query` | The saved rewrite rule that matches, and what it stands for. Both are `null` when no rule matches. |
| `query_vars` | The query variables WordPress gets from the address. |
| `applied` | `query_vars`: the callbacks attached to the `query_vars` filter, which the simulation does apply. |
| `not_simulated` | Callbacks that were not run, by hook. See [What it can't see](#what-it-cant-see-1). |
| `conditionals` | WordPress's template conditionals (`is_404`, `is_single`, `is_archive` and so on), each `true` or `false`, in the order WordPress checks them. Several can be `true`. |
| `queried_object` | What the page is about: `type`, `id` and `name`, or `null`. A post type has no `id`. An author has an `id` and no `name`. |
| `main_query` | `sql`, `status`, `post_count` and `post_ids`. See [The page and its main query](#the-page-and-its-main-query). |
| `global_post_id` | The post WordPress starts the template with, or `null`. |
| `template` | The [theme file](#the-template-file), with `blocksy`, `greenshift` and `blocksy_canvas_runs`. |
| `stopped` | Only for a REST API address. The fields from `conditionals` to `template` are then missing, because WordPress would answer with REST data instead of a page. |
| `note` | A warning that the real page may differ, only in two cases. If both apply, it holds both texts. When the address sets the `random` query variable, WordPress may redirect or return a 404. When `is_404` is `true`, WordPress [may redirect the address](#what-it-cant-see-1) instead of showing a 404. Neither is simulated. |

**Limits:** `limit` applies to each callback list, `template.candidates`, the Blocksy lists and the GreenShift lists. Each has `total`, `truncated` and `items`. `post_ids` holds at most the first 20 posts, whatever the `limit`.

**Never returned:** the page's HTML, post content, and an author's name, login, email or roles. Two things to know:

- If the address you ask about contains an author's name, the output repeats that address.
- A GreenShift template can be limited to authors with certain roles. The roles are not shown, but whether such a template applies can hint at them.

**Example** (shortened; values are placeholders): `{"url": "/docs/"}`

```json
{
  "path": "docs",
  "matched_rule": "docs/?$",
  "matched_query": "post_type=doc",
  "queried_object": { "type": "WP_Post_Type", "id": null, "name": "doc" },
  "main_query": { "sql": "SELECT …", "status": "ok", "post_count": 10, "post_ids": [ 48, 47, 46 ] },
  "template": {
    "tag": "is_post_type_archive",
    "file": "wp-content/themes/blocksy/archive.php",
    "blocksy": { "block": { "id": 12, "template_type": "archive", "subtype": "canvas" } },
    "greenshift": { "replaces_theme_template": false },
    "blocksy_canvas_runs": true
  }
}
```

In plain words: `/docs/` is the archive of the `doc` post type. WordPress picks the theme's `archive.php`, and Blocksy shows Content Block 12 in place of that file's content. To see why block 12 applies, the AI reads its conditions with [`indigetal/blocksy-content-blocks`](#indigetalblocksy-content-blocks).

### How the URL is read

- An address without `https://`, such as `example.com/docs/`, is read as a path on your site, so it usually looks like a 404. Start with `/` or give the full URL.
- The home page normally matches no rule, so `matched_rule` is `null`. WordPress treats `/0/` the same way. If the site has saved rewrite rules, any other path without a match gets `error` `404` in `query_vars`.
- The saved rewrite rules are used as they are and never rebuilt.
- Values in `query_vars` are shown as WordPress holds them, with a backslash before quotes. Bytes that are not valid text show as `�`.
- Callbacks on the `request` filter are listed and not applied. WordPress uses one of its own there for post format archives, so those addresses may resolve differently on the real site.
- An address with more path after `index.php`, such as `/index.php/docs/`, may also be read differently, because the server information WordPress uses for it is not simulated.
- Files that exist on the server, such as `wp-login.php`, are not detected.

### The page and its main query

Everything is worked out for a logged-out visitor. A private page therefore looks the way it does to the public, not the way you see it when logged in.

`main_query.status` says what happened to exactly the SQL shown:

| Status | Meaning |
|---|---|
| `ok` | The database ran it. |
| `failed` | The database returned an error. `post_count` is `null` and `post_ids` is empty. |
| `unknown` | A plugin changed the SQL, or its result could not be seen. The count and ids may come from other SQL. |

- `post_count` counts the posts on this page of results, not all posts that match.
- After a failed query, `global_post_id` can still be set, because WordPress adds sticky posts with a separate query. The conditionals also stay as WordPress set them.
- For a comment feed, `status` covers the query for posts, not WordPress's separate query for comments.

### The template file

| Field in `template` | Contents |
|---|---|
| `file` | The file WordPress finds, before plugins can replace it through `template_include`. `null` when there is none or it is outside the WordPress folder. |
| `tag` | The conditional that gave the file. `null` for the index template. |
| `candidates` | The file names WordPress looks for, in order. It stops at the first one that exists, so later names may not have been checked. An author's name in a file name shows as `{nicename}`. |
| `page_template` | The template saved for a single post or page (`slug`, `in_theme`), or `null` when none is saved. When `in_theme` is `false`, a plugin may supply the file. `slug` is `null` when the saved value is not text; a real page may log a warning or fail on it. |
| `block_templates` | `true` when the theme supports block templates. Those were not looked up, so `file` is only the PHP fallback. |
| `non_template` | `robots`, `favicon`, `feed` or `trackback` for a request that has no template file, otherwise `null`. |

### Blocksy blocks on the page

`template.blocksy` needs the Blocksy theme and Blocksy Companion Pro. Without them its fields are still there, with `block` `null` and empty lists. That looks the same as "no block applies"; [`indigetal/get-environment`](#indigetalget-environment) shows whether both are active.

- `block` is the Content Block for the whole page, the single post content, the 404 page or an empty listing (`id`, `template_type`, `subtype`), or `null`.
- `cards` lists the blocks that would draw the post cards of a listing, each with its `post_ids`. Only the first 20 posts are checked, so a later post that is missing here may still use one.
- `block` and `cards` apply only when the Blocksy theme's own template is used. A template from a child theme or a plugin may never ask for them.
- `failed_block` is a block whose check did not finish. Later blocks were not checked: `block` is `null` and `cards` is empty, which then means "unknown", not "none". A block with more than 1,000 condition entries is usually reported this way too. On a development copy where Xdebug limits nested calls, deeply nested conditions can fail although they work on the live site.
- `warned_blocks` lists blocks that caused PHP warnings or notices while they were checked.
- `request_rule_blocks` lists blocks with conditions on the visitor's URL, referer or cookies. Blocksy tests those against the AI's own request, not the address you asked about, so a real visitor may get another result.

**Hook blocks.** `template.blocksy.hooks` has its own `failed_block`, `warned_blocks` and `request_rule_blocks`, and `blocks`: the hook blocks eligible for this address, newest first. When its `failed_block` is set, `blocks` is empty. Each block has `id` and `locations`:

| Field | Contents |
|---|---|
| `location` | The place chosen in Blocksy. |
| `hooks` | The WordPress hooks the block is attached to. |
| `priority` | The priority on those hooks. |
| `count` | Only for places counted by content block, heading or card: the number at which the block is placed. A count of 0 never matches. |
| `repeat` | Only for cards: `true` means after every `count` cards. With a count of 0, this causes a PHP error when cards are drawn. |

- Being listed does not mean the block is displayed. The hook also has to run on that page, and for an ordinary location Blocksy then tests the block's card conditions again. An empty `locations` list means the block is attached nowhere.
- Locations are in the order Blocksy attaches them, not the order in which they run.
- Popup blocks are not listed. Use [`indigetal/blocksy-content-blocks`](#indigetalblocksy-content-blocks) to find them.

### GreenShift Template Builder

`template.greenshift` says whether a template saved in GreenShift's Template Builder, part of the Greenshift Query and Meta Addon, would replace the theme's template. It can also replace a feed or an embed.

| Field | Contents |
|---|---|
| `active` | `false` when the addon's template check is not attached, for example because the addon is inactive. The saved entries are then not read. |
| `option_status` | How reading the saved entries went: `read`, `warned` (a PHP warning or notice) or `failed`. `null` when `active` is `false`. |
| `entries` | How many entries are saved. `null` when they were not read or are not a list. |
| `replaces_theme_template` | `true` when an entry wins, `null` when the answer is unknown. |
| `block` | The id of the post whose content GreenShift uses instead, or `null`. |
| `stale` | Entries that match this address and come before the winner, but whose post is `missing`, `not_published` or `not_enabled` as a template (`reason`). |
| `failed_entry` | The entry whose check failed, or `null`. A real page would probably end there. Later entries were not checked. |
| `warned_entries` | Entries that caused PHP warnings or notices. |

- An entry is named by `position` (from 1, in saved order) and `id` (its saved key, or `null` when that is not a whole number).
- GreenShift deletes stale entries when a visitor opens the page. The simulation deletes nothing.
- A winner replaces the page only if the request gets that far. Another callback can redirect or end the request first.
- With a classic theme, GreenShift shows the content once, between the theme's header and footer.
- With a block theme, GreenShift prints its own page, without the theme's header and footer, and prints the content once for each post in the main query. A listing repeats it. When the main query has no posts, none of the content is printed. A 404 page often has no posts, but not always: a page number past the end of an existing post is a 404 that still has its post.

`template.blocksy_canvas_runs` combines the two. It is `true` when Blocksy shows a block in place of the theme template's content, `false` when GreenShift replaces the template or no such block applies, and `null` when that is unknown. `true` assumes that the file in `template.file` loads Blocksy's own template part, as `single.php` and `archive.php` in the Blocksy theme do.

### What it can't see

Plugins can change a request at many points. The simulation leaves out the callbacks on the hooks that decide the request, the main query, the template and Blocksy's conditions, and lists them under `not_simulated` instead. A listed callback is not a problem: it means "this code could change the answer, and it was not run". Each one has a `priority` and the [callback fields](#callback-fields), so the AI can read its code with [`indigetal/read-code`](#indigetalread-code).

- `do_parse_request`, `request` and `parse_request` are always listed, even when empty. Other hooks are listed only when they have callbacks.
- `template_redirect` callbacks are in the order they run, before the template is chosen. Any of them may redirect or end the request, so the real page can differ from everything reported under `template`.
- An address reported as a 404 may be a redirect on the real site. WordPress can send an address such as `/?p=ID` to the post's own address, and can guess an address when the end of it is missing. The `note` says so when WordPress's own redirect callback, `redirect_canonical`, is attached. It does not say whether a redirect will happen, or where to. Open the address in a browser to be sure.
- With permalinks turned on, WordPress also redirects shortcuts such as `/login/` and `/admin/`, through another callback, `wp_redirect_admin_locations`. They are reported as a 404 too.
- A sitemap address may look like an ordinary page, with `is_home` `true`, when a plugin serves the sitemap from a callback that was not run. It can also still become a 404 on `template_redirect`.
- Callbacks on ordinary reads of terms, custom fields and options do run, and are not listed. Site Assistant itself writes nothing to your database, but it cannot stop another plugin's callback there from doing so.
- Callbacks that are added only while a real page is shown may be missing from the lists, as with [`indigetal/inspect-hook`](#what-it-cant-see).
- If a Blocksy block that comes after the winning one has a broken type or title, the real page can fail. That is not reported.
- Blocksy also looks up one card before it starts a listing. That is not reported either; it affects only layout attributes, not which blocks are shown.

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_foreign_url` | The URL is on another host, or cannot be read as a URL. |
| `indigetal_assistant_rewrite_rules_empty` | The site uses pretty permalinks but has no saved rewrite rules. WordPress rebuilds them on the next visit, so open any page of the site and ask again. |
| `indigetal_assistant_invalid_query_var` | The query string gives a list that can't be simulated: for a variable that takes one value (such as `?page[]=2`), a list inside a list, or a list whose keys are not valid text. |

A missing or empty `url`, a `limit` outside 1–500 and any other input field are rejected before it runs.

## `indigetal/greenshift-query`

Explains which posts a GreenShift query block lists on a given page, and why. It reads the block's saved settings, fills in GreenShift's defaults, and lets GreenShift's own query code turn them into a query for that page. The page is not opened or drawn. When you ask for it, the query is also run and its posts are listed.

It works with the Query Loop Builder, called the query grid here (`greenshift-blocks/querygrid`) and the Advanced Query Listing Builder, called the advanced listing (`greenshift-blocks/advanced-listing`). Both belong to the Greenshift Query and Meta Addon, which must be active.

Questions it answers: "Why does this grid list every doc instead of only the top level?", "Why is this list empty when I'm logged out?", "Which posts does this grid show on this page?"

Name the page and the grid in your question, for example: "On `/docs/`, why does the grid in the Docs Archive template show child docs?" The AI needs the block's id and the post, template or pattern that holds the block. It can find both with [`indigetal/describe-url`](#indigetaldescribe-url) and [`indigetal/inspect-blocks`](#indigetalinspect-blocks).

**Input:**

| Field | Required | Contents |
|---|---|---|
| `post_id` | yes | The post, template or pattern that holds the block. |
| `block_id` | yes | The GreenShift block id, such as `gsbp-example`. Blocks inside synced patterns are found too. |
| `occurrence` | no | Which block to use when several share the id, counted from 1 in the order `indigetal/inspect-blocks` lists them. Default 1. |
| `url` | for some posts | The page the block is shown on: a path starting with `/`, or a full URL on this site. Defaults to the post's own address. Required for Content Blocks, patterns and other posts without a page of their own. |
| `run_query` | no | `true` also runs the query and returns its posts. Default `false`. |
| `limit` | no | Most posts to return in `query_run`, 1–500. Default 20. |

**Output:**

| Field | Contents |
|---|---|
| `context` | The page used: `url`, `main_query_status`, `is_404`, `is_singular`, and `current_post_id`, the post GreenShift treats as the current one, or `null`. |
| `branch`, `note` | The way GreenShift picks the posts, and what that means on a single page, on an archive and in the editor preview. `branch` is normally the block's data source. It is `else` for the category and tag source, for an unknown source, and for a list of ids that is empty. |
| `build_args` | The block's settings with GreenShift's defaults filled in. Settings that look secret are masked. |
| `final_args` | The query GreenShift makes of those settings on this page, or `null` when it was not built. |
| `refusal` | Why the query was not built, or `null`. See [When no query is built](#when-no-query-is-built). |
| `constructor_args` | What the query grid adds afterwards: always `gs_query`, and settings for FacetWP or WP Grid Builder if the block uses them. Empty for the advanced listing, which adds nothing. |
| `not_applied` | Callbacks that could change the query and were not run, by hook. The two hooks that only the query grid uses are left out for the advanced listing. |
| `flags` | Things to keep in mind about this result, each with `code`, `setting` and `message`. |
| `query_run` | Only with `run_query`. See [The posts a query finds](#the-posts-a-query-finds). |
| `defaults_unverified` | Only when your version of the addon is not 5.9.9.2, the one Site Assistant's copy of the defaults comes from. `defaults_copied_from` and `defaults_installed` give both versions. The defaults may then be out of date. |

**Example** (shortened; values are placeholders): `{"post_id": 12, "block_id": "gsbp-example", "url": "/docs/"}`

```json
{
  "context": { "url": "/docs/", "main_query_status": "ok", "is_404": false, "is_singular": false, "current_post_id": 48 },
  "branch": "auto_no_children",
  "note": "Follows the page. A post-type archive lists that post type at every level, child posts included. …",
  "build_args": { "data_source": "auto_no_children", "post_type": "doc", "show": 200, "order": "asc" },
  "final_args": {
    "posts_per_page": 200, "order": "asc", "post_type": ["doc"], "post_status": "publish",
    "tax_query": { "relation": "AND", "0": { "taxonomy": "doc-category", "field": "id", "terms": [ 5, 6 ] } }
  },
  "refusal": null,
  "constructor_args": { "gs_query": true },
  "flags": []
}
```

In plain words: on `/docs/` this grid lists published docs from two categories, up to 200, child docs included. Despite its name, `auto_no_children` does not hide child posts.

### The page matters

- The same block can list different posts on different pages. If an answer looks wrong, check that the AI used the right `url`.
- Everything is worked out for a logged-out visitor without cookies. A grid of the logged-in user's own posts is therefore empty here, and that is not a fault.
- The GreenShift editor preview does not know the page. It can list other posts than the real page does; `note` says how for each data source.
- On an archive, "the current post" is the first post of that archive's main query.

### The posts a query finds

`query_run` has `status`, `reason`, `message`, `limit`, `truncated`, `posts` and `callbacks_not_run`. Each post has `id`, `title`, `status` and `post_type`. Drafts and private posts are included if the query asks for them.

| Status | Meaning |
|---|---|
| `ran` | The query ran, and `posts` is what it found. An empty list means that this query finds nothing. |
| `not_run` | There was no query, or it was one Site Assistant does not run: a Meta Box relationship, or a comment feed. |
| `failed` | The query, or a database lookup around it, failed. |
| `unknown` | Nothing proves that the query ran, some of its posts could not be loaded, or other code stopped with an error. |

- With any status other than `ran`, `posts` is `null`. That means "unknown", not "none", and `message` explains it.
- `truncated` is `true` when there are more posts on this page of the query than `limit`. It says nothing about further pages.
- For a Meta Box relationship, `final_args` shows which relationship is configured, but not which posts are related.
- The real page can still show other posts, because the callbacks in `not_applied` and `callbacks_not_run` were not run. Sticky posts are not moved to the top or added either; a flag says so when that can matter.

### When no query is built

Sometimes GreenShift's code would write to your site, read private data, or need something that exists only while a page is shown. Site Assistant then does not build the query. The answer still has the settings, `branch` and `note`, and `refusal` gives a `code`, a `reason`, the `setting` it comes from (`null` when that is not known) and a `message`. A refusal does not mean that the block is broken; it means that its posts are unknown here.

| Reason | When |
|---|---|
| `writes_wishlist` | A wishlist on a single post or page. GreenShift can save a cleaned-up list. |
| `writes_cache` | Products on sale or related products. WooCommerce can store that list. |
| `needs_woocommerce` | The result depends on what WooCommerce sets up only while it shows a product or shop page. |
| `sensitive_field`, `sensitive_property` | The value looks secret, or cannot be checked. |
| `all_metadata` | A field name is missing, so GreenShift would read every custom field. Check that setting in the block. |
| `user_data` | GreenShift would read data about an author. |
| `renders_content` | GreenShift would run a post's whole content, with every block in it. |
| `unsupported_placeholder` | A placeholder that Site Assistant cannot fill in, or a page that other code changed in the meantime. |
| `masked_setting` | A filter contains `[redacted]`, so the saved value is not known. |
| `query_failed` | GreenShift, or a check around it, stopped with an error. If GreenShift caused it, the block can fail on the real page too. |

### Flags

| Code | Meaning |
|---|---|
| `depends_on_visitor` | Another visitor, for example a logged-in one, can get other posts. |
| `depends_on_query_string` | A URL parameter can change the query. Give the AI an address that has the parameter. |
| `placeholder_left_as_text` | A placeholder was not filled in, and a plugin might fill it in on the real page. |
| `random_sample` | The query has a random value. The real page can use another one. |
| `term_meta_by_object_id` | A `{{TERM_META:…}}` placeholder without a taxonomy reads the term that happens to have the same number as the page's post. |
| `object_name_is_field` | `{{CURRENT_OBJECT_NAME}}` gives a custom field called `name` here, not the post's title. |
| `searches_current_title` | The block searches for the current post's title. Titles with accents or apostrophes may not be found. |
| `core_version_unchecked` | Site Assistant's way of filling in placeholders was compared with GreenShift 13.2.5 and 13.3.0, not with your version, so values that come from placeholders may differ. |
| `sticky_posts_not_applied` | Sticky posts can change which posts the page shows, or their order. |
| `report_failed` | One part of the output is `null` because other code stopped with an error. That part is unknown, not empty. |

### What it can't see

- Callbacks on the hooks in `not_applied` are listed and not run. A listed callback is not a problem: it means "this code could change the query". The AI can read it with [`indigetal/read-code`](#indigetalread-code). Callbacks that are added only while a real page is shown may be missing.
- Callbacks on ordinary reads of terms, custom fields and options do run. Site Assistant itself writes nothing to your database, but it cannot stop another plugin's callback there from doing so.
- It explains the query, not the display. A card template, a filter panel, or a condition that hides the block is not taken into account. To see which fields the cards read, use [`indigetal/greenshift-bindings`](#indigetalgreenshift-bindings).
- It does not check that the block is shown at `url`. Use [`indigetal/describe-url`](#indigetaldescribe-url) to see which Content Block applies there.

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_not_found` | No post has that id, or no block with that id and occurrence is in it or its synced patterns. |
| `indigetal_assistant_unsupported_block` | The block is of another type. The message names it. |
| `indigetal_assistant_url_required` | The post has no page of its own, and no `url` was given. |
| `indigetal_assistant_rest_url` | The URL is a REST address, which shows no page. |
| `indigetal_assistant_greenshift_internal_changed` | The Greenshift Query and Meta Addon is inactive, or has changed in a way Site Assistant does not know. |
| `indigetal_assistant_greenshift_prepare_failed` | GreenShift's code could not process the block's saved values. |

The [URL errors of `indigetal/describe-url`](#errors-7) can occur as well. A missing `post_id` or `block_id`, a `limit` outside 1–500 and any other input field are rejected before it runs.

## `indigetal/greenshift-bindings`

Lists the fields, options and other stored names that the GreenShift blocks of a post read, also inside synced patterns. For each one it says where the value comes from, whose value it is, and whether GreenShift, Meta Box and MB Relationships know the name. It returns names and settings, never the stored value itself.

Questions it answers: "Which custom field does this block read, and does that field exist for docs?", "Does this text come from the card's post, the page, the author or the visitor?", "Does this grid's relationship fit the post types it lists?" For "Why is this text empty?" it gives possible causes, not proof, because it does not look at the value. The AI can read a post's values with [`indigetal/get-object`](#indigetalget-object).

Name the post, template or pattern in your question, for example: "In the Docs Archive template, which fields do the cards read?" The AI reads what is saved, so save your changes in the editor first.

**Input:**

| Field | Required | Contents |
|---|---|---|
| `post_id` | yes | The post, template or pattern that holds the blocks. |
| `block_id` | no | A GreenShift block id, such as `gsbp-example`. Returns the bindings of all blocks with this id and of the blocks inside them. |
| `limit` | no | Most bindings to return, 1–500. Default 100. |

**Output:**

| Field | Contents |
|---|---|
| `post_id`, `post_type` | The post that was read. |
| `bindings` | `total`, `truncated` and `items`. Each item is one name that one block setting reads, so a block can have several. |
| `notes`, `owners`, `meta_box`, `relationship`, `context_basis` | The meaning, in plain words, of each code with that name in the returned items. `context_basis` explains `basis`. When `truncated` is `true`, codes of the items left out are not explained. |
| `patterns_not_read` | The paths of patterns that are nested too deep to read. If it is not empty, the list of bindings is incomplete. |

Each item in `bindings`:

| Field | Contents |
|---|---|
| `path`, `block`, `gs_id` | Where the block is, its type, and its GreenShift id or `null`. `path` is the same as in [`indigetal/inspect-blocks`](#indigetalinspect-blocks). |
| `kind`, `key`, `attribute` | What is read, the name to look up, and the block setting it comes from. `key` is `null` when no usable name is saved, and for API requests. |
| `extra` | Details of the setting. See [Details in `extra`](#details-in-extra). |
| `context`, `listed_posts` | The post types that are read. See [Whose value it is](#whose-value-it-is). |
| `owners`, `notes` | Codes for whose value it is, and for things to keep in mind. |
| `gate` | What GreenShift's own check says about the name. See [GreenShift's own check](#greenshifts-own-check). |
| `meta_box` | Only for the kind `post_meta`. See [Meta Box fields](#meta-box-fields). |
| `relationship` | Only for the kind `relationship`. See [Relationships](#relationships). |

**Example** (shortened; values are placeholders): `{"post_id": 123, "block_id": "gsbp-example"}`

```json
{
  "bindings": {
    "total": 1,
    "truncated": false,
    "items": [{
      "path": [0, 0], "block": "greenshift-blocks/meta", "gs_id": "gsbp-example",
      "kind": "post_meta", "key": "doc_subtitle", "attribute": "field",
      "extra": { "type": "custom", "source": "latest_item", "gate": "post_meta" },
      "context": { "post_types": ["doc"], "basis": "grid_type_may_change" },
      "owners": ["current_post"],
      "notes": [],
      "gate": "allowed",
      "meta_box": { "context": {
        "field": "doc_subtitle", "status": "registered",
        "registered_for": { "doc": { "type": "text", "clone": false, "storage": "RWMB_Post_Storage" } }
      } }
    }]
  },
  "context_basis": { "grid_type_may_change": "This is the post type saved in the grid, but the grid follows the page. …" }
}
```

In plain words: this block is inside a grid of docs. It reads the custom field `doc_subtitle` of each card's post, GreenShift allows that name, and Meta Box has the field for docs. If the text is still empty, check whether the field is filled in on that doc.

### What is read

| Kind | What the block reads |
|---|---|
| `post_meta` | A custom field of a post. |
| `post_field` | A built-in field of a post, such as its title or excerpt. |
| `user_meta`, `user_field` | A custom or a built-in field of a user's profile. |
| `term_meta` | A custom field of a term, such as a category. |
| `taxonomy` | A taxonomy, whose terms are shown or compared. |
| `option`, `transient` | A site option or a field on an options page, or a value that WordPress stores for a limited time. |
| `query_string` | The part of the page's address after `?`. |
| `relationship` | A relationship from MB Relationships. |
| `repeater_row` | A part of the row that a repeater is showing. |
| `remote_request` | An API request. Its address, headers and body are not shown. |

### Details in `extra`

| Field | Contents |
|---|---|
| `type`, `source`, `data`, `data_source` | Choices saved in the block. `source` `latest_item` means the current post, not the newest one. |
| `base_key`, `trimmed_key` | The name before a part in brackets, and the name without spaces around it. |
| `post_id`, `term_id`, `newest_of`, `fallback`, `fallback_post_id`, `post_type` | The chosen post or term, the type whose newest post is read, what is used if there is no such post, the post used if there is no current one, and the type in a page list. |
| `read_from`, `side` | Whose value it is in grids, page lists and visibility blocks, and the side of a relationship where the current post is. |
| `terms`, `terms_on_term_archive` | Which terms a repeater shows, and which ones it shows on a term archive instead. |
| `match` | `contains` or `regex`: `key` is text or a pattern that a visibility block searches for in the whole query string, not the name of a parameter. |
| `repeater_path`, `repeater_field`, `used_when`, `without_row`, `also_read`, `depends_on` | How a repeater's row is used. See [Repeaters and API requests](#repeaters-and-api-requests). |
| `remote_http_at_render`, `url`, `cache` | For an API request only. |
| `gate` | Which of GreenShift's checks applies, or `none`. The result is in the item's own `gate`. |
| `problem` | What is missing or unusable. See the next table. |

Most of these problems can be fixed in the editor: open the post or template, select the block and check its dynamic settings.

| Problem | Meaning |
|---|---|
| `no_key` | No name is saved. GreenShift counts `0` as empty too, except as a relationship id. |
| `invalid_key` | What is saved cannot be used as a name. |
| `no_post`, `no_term` | The setting needs a post or a term, and has none that it can use. |
| `plugin_missing` | A repeater reads an options page of ACF or ASE, and that plugin is not active. |
| `no_url`, `invalid_url` | No address is saved for an API request, or it cannot be used. |
| `no_repeater`, `row_not_passed` | The block reads a repeater's row, but no repeater is around it, or the block has no saved `repeaterField`, so GreenShift gives it no row. |

### Whose value it is

- `context.post_types` lists the types of the post that is read. `null` means that the type is unknown. An empty list means that no post is read, for example for an option. `basis` says how the type was found.
- `listed_posts` appears when both the current post and the posts of a grid matter. It is the same information for the grid's posts.
- `owners` lists whose value it is, in the order GreenShift reads them, for example `current_post`, `visitor` or `current_term`. Inside a grid, the current post is the card's post.
- Where these texts say "grid", an advanced listing is meant too.

The ability does not know the page's address, so the type can depend on where the blocks are shown: `pattern_placement` is a pattern, `block_conditions_unclear` a Content Block whose conditions do not settle the type, `grid_type_may_change` a grid that follows the page, and `nested_grid` a grid with another grid inside it. To see the posts of one grid on one page, ask about it with [`indigetal/greenshift-query`](#indigetalgreenshift-query).

These notes most often explain a wrong or empty value:

- `term_archive_only`: the block reads the term of the current query, not the terms of the post or card.
- `term_instead_of_post`: on a term archive, the terms of that archive are used instead of the post's.
- `missing_sub_key`: if the row lacks the part in brackets, the result can be a larger value than intended.
- `saved_href_kept`: a link with a saved address keeps it, even when its dynamic value is found.
- `api_address_elsewhere`: no API address is saved where this block looks for it.
- `key_escaped`: the name has a character such as `&`, which GreenShift changes before it looks the name up. `allowed` and `blocked` are then not certain.

### GreenShift's own check

| `gate` | Meaning |
|---|---|
| `allowed` | GreenShift accepts this name. It does not mean that the field exists or has a value. |
| `blocked` | GreenShift refuses to read this name. |
| `not_gated`, `not_checked` | GreenShift has no such check for this setting, or there is no usable name to check. |
| `greenshift_inactive`, `check_failed` | The GreenShift function that checks this is not available, for example because the Greenshift Query and Meta Addon is not active, or the check stopped with an error. The name may be allowed or not. |

`blocked` has several causes. `gate` in `extra` says which check was used. Code on your site can change most of these checks.

- `post_meta`, `user_meta`: the name looks secret, for example because it contains `token` or `password`, or it is one of WordPress's internal profile fields.
- `post_field`, `user_field`: the name is not on GreenShift's list of built-in fields.
- `option`, `transient`: the name looks secret, or GreenShift does not have it on its list. For options, the list holds some WordPress and WooCommerce settings; fields of an ACF or ACPT options page are accepted too. For transients it is empty. A developer can add names with the filters `greenshift_dynamic_allowed_options` and `greenshift_dynamic_allowed_transients`.
- `acpt_option`: GreenShift could not find out under which option name the value is stored, so it reads nothing. ACPT may not be active, the name may be empty, incomplete or not registered in ACPT, or ACPT may have stopped with an error. The result does not say which. Check first that ACPT is active, then the name.

### Meta Box fields

`meta_box.context`, and `meta_box.listed_posts` if the field is also read from a grid's posts, each have `field` (the name looked up), `status` and `registered_for`: the post types that have the field, each with its `type`, `clone` and `storage`.

| Status | Meaning, and what to check |
|---|---|
| `registered`, `registered_for_some` | Meta Box has the field for every post type read here, or only for some of them. It may still be empty on a post. |
| `other_types_only` | It has the field, but not for a type read here. In wp-admin, open Meta Box's **Custom Fields** and check which post types the field group is for. |
| `not_registered` | Meta Box has no post field with this name. Check the spelling, but this is not proof of a mistake: WordPress, your theme or another plugin can own the name. A field inside a group is not found under its own name, and term fields are not checked. |
| `context_unknown` | It has the field, but the type read here is unknown. Compare it with `registered_for`. |
| `no_key`, `no_post_read`, `metabox_inactive` | Nothing was compared: there is no usable name, no post is read, or Meta Box is not active. |

If `storage` is not `RWMB_Post_Storage`, or `type` is `taxonomy`, the value is normally saved elsewhere, and GreenShift may not find it. The AI can list all fields of a post type with [`indigetal/metabox-content-model`](#indigetalmetabox-content-model).

### Relationships

For a grid that lists related posts, `relationship` has the `id` and its `status`:

| Status | Meaning, and what to check |
|---|---|
| `registered` | MB Relationships has this relationship. |
| `not_registered`, `no_id` | It has no relationship with this id, or no usable id is saved. On the real page MB Relationships then stops with a PHP error when the grid's query runs. In wp-admin, compare the id in the block with Meta Box's **Relationships**. |
| `relationships_inactive` | MB Relationships is not active, so the grid lists posts of its type without this filter. |

A `registered` one also has `from` and `to` (each with `object_type`, and `post_type` for posts), `reciprocal`, and a code for the current post (`context`) and for the grid's posts (`listed_posts`):

| Code | Meaning |
|---|---|
| `type_fits`, `some_types_fit` | The relationship connects this type on that side, or some of these types. It does not show that any posts are connected. |
| `other_type`, `not_posts` | It connects another post type there, or something else, such as users or terms, so no match is expected. A match can still happen: MB Relationships compares only id numbers. |
| `side_unclear`, `type_unknown` | It does not name a usable type there, or the type of these posts is unknown, so they could not be compared. |

### Repeaters and API requests

- `used_when` `row_not_empty` reads the row of the repeater at `repeater_path`. `row_empty` is the block's own source, used only if the row is empty.
- `without_row` says what happens without a row: the block's own setting is used (`own_source`, `saved_type`), it prints nothing (`prints_nothing`) or an empty marker (`prints_empty_marker`), or there is no link (`no_link`) or link title (`no_title`). `permalink` is where the link points if the block prints. `main_condition_true` means that a visibility block's main condition counts as met; its extra conditions can still hide it.
- `also_read` `before_rows`: WordPress also renders blocks inside a repeater before its rows exist, and GreenShift drops that output. Their own source can be read, or an API called, even if the repeater shows nothing.
- `remote_http_at_render` `possible` means that GreenShift may make an API request when the page is shown, not that it does. Site Assistant makes no request.

### What an empty list does not prove

An empty list means that Site Assistant found none of the settings it knows. It does not prove that the post has no dynamic content.

- With `block_id`, it covers only that block and the blocks inside it. Other blocks of the post can still have bindings.
- It covers one saved post, not a whole page. The header, the template and other Content Blocks on the same page are separate posts or files. Ask about them separately.
- It covers GreenShift's settings only, not those of WordPress's own blocks or other plugins.
- A block whose saved settings are damaged is read as if it had none. It can be missing here without a warning, is not found by its id, or shows `no_key`. In [`indigetal/inspect-blocks`](#indigetalinspect-blocks) such a block has `attrs: null`.

These GreenShift settings are not covered:

- **Text:** site name, archive titles, and generated dates such as today or the current year (saved post dates are covered); the dynamic title and image blocks; `{CUSTOM:}` placeholders outside a page list, and `{{...}}` placeholders.
- **Media and controls:** dynamic images and backgrounds, button and container links, button labels, counters, galleries, 360 images, 3D models, Spline scenes, progress bars, countdowns and videos.
- **Grids and products:** a grid's `query_filters`, `tax_name` and `meta_key`; product attributes.
- **Repeaters:** the sources `comments` and `ce`, some `users` sources, and the `meta_key` and `cross_` settings of the source `taxonomy`.
- **Visibility blocks:** the checks `by_cookie` and `post_type` (with its `tax_name`), and extra conditions of type `repeater`, which count as true.

Two things are not known, so check the page itself: where ASE looks for the option of a repeater that reads an ASE options page, and what ACF and ASE return when a repeater has no post to read from, for example because no post of the chosen type is published.

### Errors

| Code | When |
|---|---|
| `indigetal_assistant_not_found` | No post has that id, or no block with that id was found in the post or its synced patterns. A block in a pattern that is nested too deep to read gives this error too. |

A post without bindings is not an error; it returns an empty list. A missing `post_id`, an empty `block_id`, a `limit` outside 1–500 and any other input field are rejected before it runs.

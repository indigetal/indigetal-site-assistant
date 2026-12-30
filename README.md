# Indigetal Site Assistant

Indigetal Site Assistant is a WordPress plugin that lets an AI assistant read how your site is configured, so it can explain your setup and help you troubleshoot it. It adds read-only abilities through the WordPress Abilities API and offers them as tools on its own MCP server, which AI clients such as Claude Code connect to. The AI explains and recommends; you decide and make the changes.

## Status

Version 0.1.0 is an early release with thirteen abilities: `indigetal/get-environment`, `indigetal/list-registry`, `indigetal/get-object`, `indigetal/blocksy-content-blocks`, `indigetal/metabox-content-model`, `indigetal/inspect-blocks`, `indigetal/search-usage`, `indigetal/inspect-hook`, `indigetal/read-code`, `indigetal/grep-code`, `indigetal/describe-url`, `indigetal/greenshift-query` and `indigetal/greenshift-bindings`. The recommended client is Claude Code. Web apps such as claude.ai cannot connect to the MCP Adapter today.

## Requirements

- WordPress 7.2 or later (tested on 7.2).
- PHP 8.1 or later (tested on 8.2).
- The [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, to connect an AI client (tested with 0.7.3). Site Assistant's abilities register without it, but there is no MCP endpoint until it is active.
- Application passwords. WordPress offers them on sites served over HTTPS or whose environment type is `local`, and other plugins can turn them off.
- Optional, only for the matching ability: the [Blocksy](https://wordpress.org/themes/blocksy/) theme with Blocksy Companion Pro (tested 2.1.65) for `indigetal/blocksy-content-blocks`; [Meta Box](https://wordpress.org/plugins/meta-box/) (tested 5.15.7) for `indigetal/metabox-content-model`; [MB Relationships](https://wordpress.org/plugins/mb-relationships/) (tested 1.14.1) for that ability's relationship list; the Greenshift Query and Meta Addon (tested 5.9.9.2) for `indigetal/greenshift-query`. Without them, those abilities return an inactive error or an empty relationships list. `indigetal/describe-url` also reads Blocksy and that addon, and works without either: the fields for an inactive one are still in the output, and report no replacement. `indigetal/greenshift-bindings` reads the saved blocks without any of these plugins, and reports what it could not check.

## Install

1. In wp-admin, go to **Plugins → Add Plugin**, search for **MCP Adapter**, install it and activate it.
2. Download Site Assistant from [github.com/indigetal/indigetal-site-assistant](https://github.com/indigetal/indigetal-site-assistant) (**Code → Download ZIP**), upload it under **Plugins → Add Plugin → Upload Plugin**, and activate it.

[Getting started](docs/getting-started.md) gives each step in detail.

Activating Site Assistant:

- creates the role `indigetal_assistant` ("Indigetal Site Assistant") with the capabilities `read` and `indigetal_assistant_review`, and gives administrators `indigetal_assistant_review`. It does not create a user: you create the review user yourself (see [Getting started](docs/getting-started.md)).
- turns off the MCP Adapter's default server for as long as Site Assistant is active. If you use the default server for anything else, it will no longer be available.

Activating the MCP Adapter also opens any MCP servers that your other active plugins create. See [Getting started](docs/getting-started.md).

## Connect an AI client

Connect as a dedicated user, `indigetal-assistant`, with the role `indigetal_assistant` and its own application password. Never connect as an administrator. Administrators also hold `indigetal_assistant_review`, so the server accepts them, while the review user has only `read` and `indigetal_assistant_review`.

The MCP endpoint is `https://<your-site>/wp-json/indigetal-site-assistant/mcp`. A request without credentials gets 401, and a user without `indigetal_assistant_review` gets 403. [Getting started](docs/getting-started.md) walks through creating the user and password and connecting Claude Code.

Claude Code stores the connection header on your computer. The header is your username and application password in Base64, which anyone can decode, so treat it like the password itself. Never paste an application password into a chat with the AI, into a project file, or into any config that is shared or committed.

## Documentation

- [Getting started](docs/getting-started.md): the review user, the application password, and connecting Claude Code.
- [Abilities](docs/abilities.md): what each ability returns, its inputs and its limits.

## License

GPL-2.0-or-later.

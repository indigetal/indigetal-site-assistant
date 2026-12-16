# Getting started

This guide installs Indigetal Site Assistant, creates the user an AI client connects as, and connects Claude Code. Everything except the Claude Code step happens in wp-admin. Check the [requirements](../README.md#requirements) first.

## 1. Install the MCP Adapter

1. In wp-admin, go to **Plugins → Add Plugin** and search for **MCP Adapter**.
2. Click **Install Now**, then **Activate**.

Activating the MCP Adapter also opens any MCP servers that your other active plugins create. Review your plugins with that in mind. If you use WP-CLI, `wp mcp-adapter list` lists every server.

## 2. Install Site Assistant

1. On [github.com/indigetal/indigetal-site-assistant](https://github.com/indigetal/indigetal-site-assistant), click **Code → Download ZIP**.
2. In wp-admin, go to **Plugins → Add Plugin → Upload Plugin**, choose the ZIP file, and click **Install Now**, then **Activate Plugin**.

Activating Site Assistant:

- creates the role **Indigetal Site Assistant** (`indigetal_assistant`) with the capabilities `read` and `indigetal_assistant_review`, and gives administrators `indigetal_assistant_review`. It does not create a user (see step 3).
- turns off the MCP Adapter's default server for as long as Site Assistant is active.

## 3. Create the review user

1. Go to **Users → Add User**.
2. Enter the username `indigetal-assistant` and an email address.
3. Set **Role** to **Indigetal Site Assistant**, and click **Add User**.

Never connect as an administrator. Administrators also hold `indigetal_assistant_review`, so the server accepts them, while this user has only `read` and `indigetal_assistant_review`.

## 4. Create an application password

WordPress offers application passwords on sites served over HTTPS or whose environment type is `local`. Other plugins can turn them off.

1. Go to **Users**, and edit `indigetal-assistant`.
2. Under **Application Passwords**, enter a **New Application Password Name** (for example, the computer you will connect from) and click **Add Application Password**.
3. WordPress shows the password once. Store it in a password manager.

Never paste an application password into a chat with the AI, into a project file, or into any config that is shared or committed. Create one password per computer, and click **Revoke** next to any you no longer use.

## 5. The endpoint

Site Assistant's MCP endpoint is:

```
https://<your-site>/wp-json/indigetal-site-assistant/mcp
```

A request without credentials gets 401. A user without `indigetal_assistant_review` gets 403.

## 6. Connect Claude Code (local site)

The recommended client for a local site is Claude Code in your IDE. This is the one step that uses a terminal: Claude Code is set up from the command line, not from WordPress.

Your computer must trust the local site's HTTPS certificate. If Claude Code reports `UNABLE_TO_VERIFY_LEAF_SIGNATURE`, it does not; steps for this will be added to this guide. Never turn off certificate checking.

In your IDE's terminal, run these three lines. They are tested in zsh, the default shell on macOS; other shells are not yet tested. Choose any server name in place of `indigetal-site-assistant`.

```zsh
read -rs "P?indigetal-assistant app password: "; echo
B=$(printf '%s' "indigetal-assistant:$P" | base64); unset P
claude mcp add --transport http indigetal-site-assistant https://<your-site>/wp-json/indigetal-site-assistant/mcp --header "Authorization: Basic $B"; unset B
```

- The first line asks for the application password without showing it, so it stays out of the screen and the shell history. Don't change it to `read -p`, which fails in zsh.
- The second line builds the header value: the username and password in Base64.
- The third line adds the server in Claude Code's default local scope. Don't add `--scope project`; the server is meant for you alone, not for a project's shared config.

Claude Code stores the header in your user config, `~/.claude.json`, under the project. Base64 is an encoding, not encryption, so treat that file's header like the password itself.

To check the connection, start a new Claude Code session in your IDE and run `/mcp`. The server is listed with its tools, such as `indigetal-get-environment` (not yet tested in an IDE).

## 7. Other sites (not yet tested)

For a site that is not local, follow the MCP Adapter's [site-owner guide](https://github.com/WordPress/mcp-adapter/blob/trunk/docs/getting-started/site-owners.md). Use Site Assistant's endpoint from step 5 in place of the adapter's default server address, and connect as `indigetal-assistant`. That guide notes that web apps such as claude.ai cannot connect to the MCP Adapter today.

## Troubleshooting

- **401 `rest_forbidden`:** the password was empty or mistyped, or the username is wrong. Run the three lines in step 6 again. The adapter's site-owner guide also covers hosts that strip the Authorization header.
- **403 `rest_forbidden`:** the user does not have `indigetal_assistant_review`. Check that its role is Indigetal Site Assistant (step 3).
- **404 `rest_no_route` at the endpoint:** check that the MCP Adapter is active.
- **`UNABLE_TO_VERIFY_LEAF_SIGNATURE`:** your computer does not trust the site's certificate (step 6).

## Removing Site Assistant

1. On **Plugins**, deactivate Site Assistant. Deactivating keeps its role and capabilities, so users keep their role.
2. Click **Delete**. Deleting runs Site Assistant's uninstall, which removes the role, both Site Assistant capabilities from every role, and its option.
3. The `indigetal-assistant` user and its application passwords remain. Revoke the passwords, then delete the user under **Users**.
4. Remove the server from Claude Code with `claude mcp remove <server name>` (not yet tested).

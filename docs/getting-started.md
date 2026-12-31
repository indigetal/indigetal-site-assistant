# Getting started

This guide installs Indigetal Site Assistant, creates the user an AI client connects as, and connects Claude Code. Everything except the Claude Code step happens in wp-admin. Check the [requirements](../README.md#requirements) first.

## 1. Install the MCP Adapter

1. In wp-admin, go to **Plugins → Add Plugin** and search for **MCP Adapter**.
2. Click **Install Now**, then **Activate**.

Activating the MCP Adapter also opens its own default server, unless another plugin turns that off, and any MCP servers that your other active plugins create. Review your plugins with that in mind. If you use WP-CLI, `wp mcp-adapter list` lists every server.

## 2. Install Site Assistant

1. On [github.com/indigetal/indigetal-site-assistant](https://github.com/indigetal/indigetal-site-assistant), click **Code → Download ZIP**.
2. In wp-admin, go to **Plugins → Add Plugin → Upload Plugin**, choose the ZIP file, and click **Install Now**, then **Activate Plugin**.

Activating Site Assistant:

- creates the role **Indigetal Site Assistant** (`indigetal_assistant`) with the capabilities `read` and `indigetal_assistant_review`, and gives administrators `indigetal_assistant_review`. It does not create a user (see step 3).

Site Assistant has its own MCP server. It leaves the MCP Adapter's default server and other plugins' servers as they are, and its abilities are not available through the default server.

## 3. Create the review user

1. Go to **Users → Add User**.
2. Enter the username `indigetal-assistant` and an email address. Use one that no other user on the site has and that you control, because password resets go there.
3. If you don't need the email to the new user, clear **Send the new user an email about their account**.
4. Set **Role** to **Indigetal Site Assistant**, and click **Add User**.

Never connect as an administrator. Administrators also hold `indigetal_assistant_review`, so the server accepts them, while this user has only `read` and `indigetal_assistant_review`.

What this user can do:

- **Site Assistant's tools only read.**
- **Its role does not let it** create posts, upload files or change its own role.
- **It can edit its own account,** like every WordPress user. That includes its email address and password, and creating application passwords for itself.
- **It can reach the MCP Adapter's default server,** if that is on. There it can use what other plugins offer to any logged-in user. Each plugin decides that for its own abilities. For example, if you register Meta Box custom fields for users, this user may be able to change those fields on its own account.

## 4. Create an application password

WordPress offers application passwords on sites served over HTTPS or whose environment type is `local`. Other plugins can turn them off.

1. Go to **Users**, and edit `indigetal-assistant`.
2. Under **Application Passwords**, enter a **New Application Password Name** (for example, the computer you will connect from) and click **Add Application Password**.
3. WordPress shows the password once. Store it in a password manager.

Never paste an application password into a chat with the AI, into a project file, or into any config that is shared or committed. Create one password per computer, and click **Revoke** next to any you no longer use.

If a password may have leaked, revoking it is not enough, because someone could have used it to create another one. Delete the `indigetal-assistant` user, then repeat steps 3 and 4.

## 5. The endpoint

Site Assistant's MCP endpoint is:

```
https://<your-site>/wp-json/indigetal-site-assistant/mcp
```

A request without credentials gets 401. A user without `indigetal_assistant_review` gets 403.

## 6. Connect Claude Code

The recommended client is Claude Code in your IDE. The steps are the same for a local site and for a site on the internet. This is the one step that uses a terminal: Claude Code is set up from the command line, not from WordPress.

In your IDE's terminal, go to the project you open in the IDE and run these three lines. They are tested in zsh, the default shell on macOS; other shells are not yet tested. Choose any server name in place of `indigetal-site-assistant`.

```zsh
read -rs "P?indigetal-assistant app password: "; echo
B=$(printf '%s' "indigetal-assistant:$P" | base64); unset P
claude mcp add --transport http indigetal-site-assistant https://<your-site>/wp-json/indigetal-site-assistant/mcp --header "Authorization: Basic $B"; unset B
```

- The first line asks for the application password without showing it, so it stays out of the screen and the shell history. Don't change it to `read -p`, which fails in zsh.
- The second line builds the header value: the username and password in Base64.
- The third line adds the server in Claude Code's default local scope: for you alone, and only for this project. In a Git repository, that is the whole repository. Outside Git, it is only the folder in which you ran the command, not its subfolders. Don't add `--scope project`, which puts the server in a project's shared config.

Claude Code stores the header in your user config, `~/.claude.json`, under the project. Base64 is an encoding, not encryption, so treat that file's header like the password itself.

To check the connection, start a new Claude Code session in your IDE and run `/mcp`. The server is shown as connected, with its tools, such as `indigetal-get-environment`.

To connect more than one site, run the three lines once for each site, each time with that site's address and application password. Give every connection a name that tells the sites apart, such as `my-site-local` and `my-site-live`, and name the one you mean in your question.

### If Claude Code does not trust the certificate

You need this only if Claude Code reports `UNABLE_TO_VERIFY_LEAF_SIGNATURE`. Local sites often use a certificate that the local site tool made itself, and Claude Code can refuse it even when your browser accepts it.

1. Find the site's certificate file. Your local site tool's documentation says where it is. Use the certificate, never the private key, which is often a `.key` file beside it.
2. Open `~/.claude/settings.json`, or create it. Add the setting below with the full path of your certificate file; a path that starts with `~` does not work. Keep everything else that is in the file. If it already has an `env` part, add the line there.

   ```json
   {
     "env": {
       "NODE_EXTRA_CA_CERTS": "/full/path/to/your-site.crt"
     }
   }
   ```

3. Start a new Claude Code session and run `/mcp` again.

Claude Code then trusts this certificate as well, and still checks every certificate. Never turn off certificate checking.

## 7. Web apps such as claude.ai (not yet tested)

This guide covers Claude Code. Connecting a web app such as claude.ai has not been tested. The MCP Adapter's [site-owner guide](https://github.com/WordPress/mcp-adapter/blob/trunk/docs/getting-started/site-owners.md) describes other clients. With any client, use Site Assistant's endpoint from step 5 in place of the adapter's default server address, and connect as `indigetal-assistant`.

## Troubleshooting

- **401 `rest_forbidden`:** the password was empty or mistyped, or the username is wrong. Run the three lines in step 6 again. The adapter's site-owner guide also covers hosts that strip the Authorization header.
- **403 `rest_forbidden`:** the user does not have `indigetal_assistant_review`. Check that its role is Indigetal Site Assistant (step 3).
- **404 `rest_no_route` at the endpoint:** check that the MCP Adapter is active.
- **`UNABLE_TO_VERIFY_LEAF_SIGNATURE`:** Claude Code does not trust the site's certificate. See "If Claude Code does not trust the certificate" in step 6.
- **`ERR_TLS_CERT_ALTNAME_INVALID`:** the certificate is for another site name. Check the address you entered. If it is right, the site needs a certificate for that name. Trusting the certificate, as in step 6, does not help.
- **The server is missing from `/mcp`:** you probably added it in another project. Run the three lines in step 6 again in the project you have open.

## Removing Site Assistant

1. On **Plugins**, deactivate Site Assistant. Deactivating keeps its role and capabilities, so users keep their role.
2. Click **Delete**. Deleting runs Site Assistant's uninstall, which removes the role, both Site Assistant capabilities from every role, and its option.
3. The `indigetal-assistant` user and its application passwords remain. Revoke the passwords, then delete the user under **Users**.
4. Remove the server from Claude Code: in the project where you added it, run `claude mcp remove <server name>`.

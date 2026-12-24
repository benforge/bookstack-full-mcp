# Connect a client

Use this page to connect an MCP client to BookStack with your BookStack account.

## Before you start

- Get the MCP URL from your BookStack administrator: `BOOKSTACK_URL/mcp`.
- Make sure that your BookStack role has the **Access system API** permission.
- Make sure that the administrator [allowed your client](install.md#allow-a-client).

## Add the server

### Claude Code

```sh
claude mcp add --transport http bookstack BOOKSTACK_URL/mcp
```

Start Claude Code, enter `/mcp`, select `bookstack`, and sign in.
If the administrator gave you a client ID, add `--client-id CLIENT_ID --callback-port CALLBACK_PORT` to the command.
See [Claude Code MCP](https://code.claude.com/docs/en/mcp).

### Codex CLI

```sh
codex mcp add bookstack --url BOOKSTACK_URL/mcp
codex mcp login bookstack --scopes mcp:read
```

See [Codex MCP](https://learn.chatgpt.com/docs/extend/mcp?surface=cli).

### Other clients

Add a custom MCP server or connector with the MCP URL and OAuth sign-in. See the documentation of your client:

- [Claude Desktop and Claude on the web](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
- [Codex in the ChatGPT desktop app](https://learn.chatgpt.com/docs/extend/mcp?surface=desktop#configure-in-the-chatgpt-desktop-app)
- [ChatGPT](https://developers.openai.com/api/docs/guides/custom-mcp-server)

## Sign in

The client opens the BookStack sign-in page in your browser.

1. Check the BookStack address, then sign in.
2. On the consent page, check the account and the client name.
3. Approve the access that you need:
   - `mcp:read` lets the client list, read, search, and export pages.
   - `mcp:write` also lets the client create, change, and delete pages.

## Give write access

When you ask for a change with read access only, the module refuses the call and asks the client for `mcp:write`.
If your client supports this request, it opens the consent page again. Approve the new access only if you want the client to change pages.

With Codex CLI, sign in again with both scopes:

```sh
codex mcp login bookstack --scopes mcp:read,mcp:write
```

## Stop access

Remove the saved sign-in from the client:

```sh
claude mcp logout bookstack
```

```sh
codex mcp logout bookstack
```

For other clients, disconnect the connector or the server in the client settings.

To stop all MCP access of an account at once, ask the BookStack administrator to remove **Access system API** from its role.

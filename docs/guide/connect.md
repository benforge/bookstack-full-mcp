# Connect a client

The CLI checks covered command syntax only, with Claude Code 2.1.352 and Codex CLI 0.179.0.
End-to-end checks for the local clients still need to cover OAuth, tool use, and export retrieval.
Use the deferred procedures as reference.
See [installation and registration](install.md) for the full MCP URL and network requirements.

## Sign in and make a first read

1. Ask the BookStack administrator for a test account with **Access system API** and view access to a sample page.
2. Start OAuth from your client. Check the BookStack address before you sign in.
3. On the consent page, check the account and client name. Approve a request for `mcp:read` alone for the first read.
4. Return to the client. Ask it to call `bookstack_pages_list` and then `bookstack_pages_read` for the known page ID.
5. Compare the result with what the same account sees in BookStack.

If the client requests read and write together on the first attempt, choose **Deny** for the read-only test.
Use the client's scope controls if available. Record the result if you cannot obtain a read-only grant.

## Choose write access

A write needs both `mcp:read` and `mcp:write`, plus the applicable BookStack permission.
A client prompt to confirm a tool call is separate from the OAuth consent page.

1. With read access only, ask the client to change a sample page. Check that the request has no effect.
2. If the client requests more access, review the new consent page. Approve both scopes only if you intend to write.
3. If the page does not open, use the client's reauthorization procedure. It must request both scopes.
4. Check the target page ID and intended change before you repeat the tool call.

To test a refusal, choose **Deny** and check the page in BookStack.
For a client without a way to request the scopes, record that the write path needs validation.

## Revoke access

Use the client's revocation control if it sends a server revocation request.
The module has no BookStack screen for revocation in 0.1.

For a client integration with access to the current token pair, read `revocation_endpoint` from the issuer's OAuth metadata.
Send a form-encoded POST with `client_id`, the current refresh token as `token`, and `token_type_hint=refresh_token`.
This revokes that refresh token and its paired access token. Keep the token inside the integration.
Check that the old access token fails and that a refresh with the revoked token fails.
HTTP 200 from revocation alone does not establish that the token was valid.

Disconnect or clear the saved sign-in in the client after server revocation.
If the client only clears local credentials, ask the BookStack administrator to remove **Access system API** for immediate MCP access removal.
This affects all MCP connections for that account. Test API access removal separately from token revocation.
To return to read-only access, sign in again with `mcp:read` only.

## Claude Code CLI

**End-to-end verification pending for 0.1.**

1. In a test project, add the direct HTTP server. Replace the sample URL with the full MCP URL.

```sh
claude mcp add --transport http bookstack https://bookstack.example.com/mcp
```

2. Start Claude Code in the same project. Open `/mcp`, select `bookstack`, and start OAuth.
3. Do the first read. Record the CLI version and the negotiated MCP protocol.
4. If Claude offers to add the server-requested write scope, check the consent page before you approve it.
5. To clear the local OAuth sign-in, run `claude mcp logout bookstack`.

Claude Code supports `--client-id` and `--callback-port` for an approved preregistered setup.
See [Claude Code MCP and OAuth setup](https://code.claude.com/docs/en/mcp).

## Claude Desktop

**Untested and deferred for 0.1.**

1. Sign in to Claude Desktop with an account that can use the remote custom connector.
2. If the connector is absent, add it with the Claude web procedure.
3. Start a new desktop chat. Open **+**, then **Connectors**, and enable BookStack.
4. Complete OAuth and do the first read from the desktop chat.
5. Record the desktop app version and operating system.

See [Claude Desktop and web connectors](https://support.claude.com/en/articles/11725091-when-to-use-desktop-and-web-connectors).

## Claude web

**Untested and deferred for 0.1.**

1. Open **Connectors** on claude.ai. Select **Add custom connector**.
   For a managed organization, ask a person with connector setup rights to add it in **Organization settings**.
2. Enter the full MCP URL. Select **OAuth** and **Claude's OAuth client (CIMD)**.
3. Select **Connect** and complete OAuth with the BookStack test account.
4. In a new web chat, enable BookStack from **+ → Connectors**. Do the first read.
5. Record the plan and the browser. Use the connector controls to disconnect when the test ends.

See [Claude custom connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).

## Codex CLI

**End-to-end verification pending for 0.1.**

1. Add the direct HTTP server. Replace the sample URL with the full MCP URL.

```sh
codex mcp add bookstack --url https://bookstack.example.com/mcp
```

2. If sign-in is still required, run `codex mcp login bookstack --scopes mcp:read`.
3. Start Codex. Use `/mcp` to check the connection. Do the first read.
4. For the write test, try `codex mcp login bookstack --scopes mcp:read,mcp:write` if automatic reauthorization is unavailable.
5. To clear the local OAuth sign-in, run `codex mcp logout bookstack`.

Record the CLI version and negotiated MCP protocol.
See [Codex CLI MCP setup](https://learn.chatgpt.com/docs/extend/mcp?surface=cli).

## Codex desktop in local mode

**End-to-end verification pending for 0.1.**

1. Open a local Codex session in the ChatGPT desktop app.
2. Open **Settings → MCP servers**. Select **Add server** if BookStack is absent.
3. Enter a name, select **Streamable HTTP**, and enter the full MCP URL. Save and restart.
4. Select **Authenticate** if the app asks. Complete OAuth and use `/mcp` to check the connection.
5. Do the first read from the local desktop session. Record the app version and operating system.

See [Codex desktop MCP setup](https://learn.chatgpt.com/docs/extend/mcp?surface=desktop#configure-in-the-chatgpt-desktop-app).

## Codex Cloud on the web with a private plugin

**Untested and deferred for 0.1.**

1. In ChatGPT on the web, open **Plugins** in a test workspace that permits private MCP plugins.
2. Select **+ → Add custom MCP server**. Enter the full MCP URL. Select **OAuth** and choose CIMD when available.
3. Select **Create as a plugin**. Keep the plugin private.
4. Install and enable it for the test account in the same workspace. Connect the BookStack test account.
5. Open a new Codex Cloud task on the web. Check that the BookStack tools appear and do the first read there.
6. If the tools are absent, check **Plugins → Installed** and the workspace and Cloud environment permissions.
7. Disconnect the app and disable the plugin when the test ends.

Record the workspace type and Cloud mode. Use a call from the Cloud task for the result.
See [custom MCP plugins](https://developers.openai.com/api/docs/guides/custom-mcp-server)
and [plugins in Codex Cloud](https://learn.chatgpt.com/docs/plugins#check-a-plugin-in-an-existing-codex-cloud-chat).

## Troubleshoot a connection

| Symptom | Check |
| --- | --- |
| The client cannot reach the server. | Check the full MCP URL, DNS, and TLS. For a hosted client, check reachability from the provider. |
| OAuth fails. | Check the BookStack address and account. Ask the administrator to check OAuth discovery, the issuer, client registration, and the callback. |
| The client shows no tools. | Enable the server, connector, or plugin for the session. Check client or workspace permissions. Open a new session. |
| A read succeeds but a write fails. | Check both scopes, the account's rights, and the page or parent ID. |
| A session expires or the account loses a right. | Sign in again if the client prompts you. Check permissions in BookStack before you repeat an action. |

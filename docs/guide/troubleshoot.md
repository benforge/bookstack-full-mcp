# Troubleshoot

Use this page to find the cause of a common error and the action that removes it.

| Symptom | Action |
| --- | --- |
| The client cannot reach the server. | Check the MCP URL and the HTTPS certificate. For a hosted client, see [allow a hosted client](install.md#allow-a-hosted-client). |
| The sign-in fails before the consent page. | Ask the administrator to [allow your client](install.md#allow-a-client). When the module refuses a client, it writes the reason in the BookStack log at the `info` level. |
| `The BookStack account has no API access.` | Ask the administrator to add **Access system API** to your role. |
| The client shows no BookStack tools. | Turn on the server or the connector for the session, then start a new session. |
| `BookStack returned HTTP 403` or `HTTP 404` | Check the names in your request. Then check that you have the [permissions that this request needs](use.md) in BookStack. |
| `The token does not grant the mcp:write scope.` | [Give write access](connect.md#give-write-access). |
| `BookStack returned HTTP 429` | BookStack limits the API calls of each account. Wait one minute, or ask the administrator to increase `API_REQUESTS_PER_MIN` in the BookStack `.env` file. |
| `The BookStack export exceeds 1048576 bytes.` | Use the export menu in BookStack. See [Export](use.md#export). |
| `BookStack has no export link for this page.` | The page is a draft. [PDF and ZIP links](use.md#export) exist only for a published page. |
| An export link opens the BookStack sign-in page. | Sign in to the same BookStack site in this browser, then [open the link](use.md#export) again. |
| The session expires, or your permissions change. | Sign in again when the client asks. Check your permissions in BookStack before you repeat a change. |

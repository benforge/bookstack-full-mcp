# Troubleshoot

Use this page to find the cause of a common error and the action that removes it.

| Symptom | Action |
| --- | --- |
| The client cannot reach the server. | Check the MCP URL and the HTTPS certificate. For a hosted client, see [allow a hosted client](install.md#allow-a-hosted-client). |
| The sign-in fails before the consent page. | Ask the administrator to [allow your client](install.md#allow-a-client). When the module refuses a client, it writes the reason in the BookStack log at the `info` level. |
| `The BookStack account has no API access.` | Ask the administrator to add **Access system API** to your role. |
| The client shows no BookStack tools. | Turn on the server or the connector for the session, then start a new session. If this does not help, the administrator may have turned off every tool family. Then the list is empty on purpose, and no action on your side adds a tool. Ask the administrator. See [Turn off tool families](install.md#turn-off-tool-families). |
| `Tool [<name>] is disabled on this BookStack instance.` | The administrator turned off this tool. Ask the administrator to turn it on. See [Turn off tool families](install.md#turn-off-tool-families). |
| `BookStack returned HTTP 403` or `HTTP 404` | Check the names in your request. Then check that you have the [permissions that this request needs](use.md) in BookStack. |
| HTTP 403 with `insufficient_scope` | For a content change, [give write access](connect.md#give-write-access). For the audit log, accounts, and roles, [give administrative access](connect.md#give-administrative-access). |
| BookStack refuses access to the audit log after you approve administrative access. | Check both [audit log permissions](use.md#read-the-audit-log) on your BookStack account. |
| `BookStack returned HTTP 422` | If BookStack reports errors for specific fields, correct the fields listed in the tool error and try again. |
| `BookStack returned HTTP 429` | BookStack limits the API calls of each client address, and the MCP calls of all accounts from one address count together. Behind a reverse proxy that is not in the `APP_PROXIES` line, all users share the address of the proxy. See [how to list the proxy](install.md#limit-the-oauth-requests). Wait one minute. If the error comes back, ask the administrator to set a larger number of calls per minute in the BookStack `.env` file, for example `API_REQUESTS_PER_MIN=600`. |
| The sign-in or the token refresh fails with HTTP 429. | Wait one minute, then sign in again. If the error comes back, ask the administrator to check the [OAuth request limit](install.md#limit-the-oauth-requests). |
| `The BookStack export exceeds 1048576 bytes.` | Use the export menu in BookStack. See [Export](use.md#export). |
| `BookStack has no export link for this page.` | The page is a draft. [PDF and ZIP links](use.md#export) exist only for a published page. |
| An export link opens the BookStack sign-in page. | Sign in to the same BookStack site in this browser, then [open the link](use.md#export) again. |
| The session expires, or your permissions change. | Sign in again when the client asks. Check your permissions in BookStack before you repeat a change. |

# Mail MCP server

WebMail can expose a [Model Context Protocol](https://modelcontextprotocol.io) server so that an AI client the user trusts (Claude Code, Claude Desktop, claude.ai custom connectors, other MCP clients) can work with that user's own mailboxes. It is off by default.

## Scope

- One server, `POST /mcp/mail`, for a signed-in user's mailboxes. No administration tools: domains, people, connections and usage stay in the web UI.
- The client acts as the user and never gets more access than the user has in the web UI. Every tool checks the same `MailboxPolicy` (`view`, `send`) as the controllers.
- Read, organize, draft and send. Sending needs a second, per-app switch the user turns on in **Settings → Connected apps**; it is off for every new app.
- Attachments are listed by name, type and size only. The server never returns attachment content, raw MIME or message HTML.

## Packages

| Package            | Version | Why                                                                                     |
| ------------------ | ------- | --------------------------------------------------------------------------------------- |
| `laravel/mcp`      | 1.3.0   | Streamable HTTP transport, tool schema, OAuth discovery and dynamic client registration |
| `laravel/passport` | 13.13.0 | OAuth 2.1 authorization server (authorization code + PKCE, refresh tokens)              |

Both are free, MIT-licensed and run on the existing cPanel PHP host. No new paid service.

## Authentication

OAuth 2.1 through Passport, as `laravel/mcp` expects.

1. The client reads `/.well-known/oauth-protected-resource/mcp/mail` and `/.well-known/oauth-authorization-server`.
2. It registers itself at `POST /oauth/register` (dynamic client registration, public client, PKCE only). Registration is rate limited to 10 a minute per IP and accepts only the redirect URIs of the supported apps below, loopback, and origins or schemes an administrator adds.
3. The user signs in with the normal WebMail login, including two-factor authentication, and approves the app on a WebMail consent page that names the app and the site it will return to.
4. The client calls `/mcp/mail` with the access token. The route uses the `api` guard (`auth:api`), the `mcp:use` scope, the suspended-account check and a per-user rate limit.

Lifetimes: access tokens 1 hour, refresh tokens 30 days. Disconnecting an app, suspending a member, an administrator's **Revoke sessions**, a password change, and a forgotten-password reset revoke the user's access and refresh tokens. A new approval of an app starts with sending off again. `prompt=login` is ignored, so a link cannot sign the person out. `/oauth/token` and every revocation take the same row lock (`mcp_token_lock`), so a refresh that races a revocation cannot keep access: it either finishes first and its tokens are revoked, or it starts after and its refresh token is already revoked. Authorization requires PKCE with `S256`. `/mcp/mail` limits each IP (or IPv6 /64) to 240 requests a minute before checking the token, and each person to 120 a minute after.

Signing keys: `php artisan passport:keys` writes `storage/oauth-private.key` and `storage/oauth-public.key`. The release zip ships an empty `storage/` and the deploy never deletes it, so `deploy/cpanel-deploy.sh` creates the keys once when they are missing. Never commit them.

## Supported apps

**Settings → Connected apps** shows the setup steps for each app below. Registration accepts exactly these OAuth return addresses, not every path on the same site, because hosts such as googleusercontent.com and vscode.dev serve other tenants' callbacks too (`App\Mcp\McpClients`, checked by `ValidateMcpRedirectUris` before the package's own check). Registration is limited to 10 a minute and 50 a day per IP (per /64 for IPv6), and to 1,000 successful registrations a day in total. Apps that registered but were never approved are deleted after a day. The consent page names the destination from this list, never from the name an app gives itself.

| App                           | Return address WebMail accepts                                                                                                               | Source                                                                                                            |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| Claude (web, desktop, mobile) | `https://claude.ai/api/mcp/auth_callback`, `https://claude.com/api/mcp/auth_callback`                                                        | [Claude connector auth](https://claude.com/docs/connectors/building/authentication)                               |
| Claude Code                   | `http://localhost:<port>/…`                                                                                                                  | same                                                                                                              |
| ChatGPT                       | `https://chatgpt.com/connector_platform_oauth_redirect`, `https://chatgpt.com/connector/oauth/<id>`                                          | [OpenAI auth](https://developers.openai.com/apps-sdk/build/auth)                                                  |
| Codex CLI and IDE extension   | `http://127.0.0.1:<port>/…`, `http://localhost:<port>/…`                                                                                     | [Codex MCP](https://developers.openai.com/codex/mcp)                                                              |
| Gemini app                    | `https://oauth-redirect.googleusercontent.com/r/user_bound_<id>` (also `/a/`, and the `-sandbox` and `-test` hosts)                          | [Gemini Connected Apps](https://support.google.com/gemini/answer/17209137); the path comes from developer reports |
| Gemini CLI                    | `http://localhost:7777/oauth/callback`                                                                                                       | [Gemini CLI MCP](https://geminicli.com/docs/tools/mcp-server/)                                                    |
| VS Code                       | `https://vscode.dev/redirect`, `https://insiders.vscode.dev/redirect`, `http://127.0.0.1:33418`                                              | [VS Code MCP](https://code.visualstudio.com/api/extension-guides/mcp)                                             |
| Cursor                        | `cursor://anysphere.cursor-mcp/oauth/callback`, `http://localhost:8787/callback`, `https://www.cursor.com/agents/mcp/oauth/callback`         | Cursor forum reports; no official page found                                                                      |
| Other apps                    | Loopback works as is. An administrator adds HTTPS origins to `WEBMAIL_MCP_REDIRECT_DOMAINS` and app schemes to `WEBMAIL_MCP_CUSTOM_SCHEMES`. |                                                                                                                   |

Vendors change these addresses and menus. When an app reports an invalid redirect URI, compare the URI it sends with this table. The setup steps in the app follow each vendor's documentation as of December 2026. Google limits custom apps in the Gemini app to some countries and adult accounts. ChatGPT needs developer mode, which depends on the plan.

Any account on a hosted app can register its own client. So a stranger could send a person an approval link that returns to the stranger's own Claude or ChatGPT. The consent page names the destination and asks the person to continue only if they started the connection themselves.

## Tools

| Tool              | Changes data | Notes                                                                                                                                                                                                                                               |
| ----------------- | ------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `list-mailboxes`  | no           | Mailboxes the user can open, whether they can send, sender addresses, labels, unread Inbox count                                                                                                                                                    |
| `search-messages` | no           | Same search syntax as the web UI (`from:`, `subject:`, `is:unread`, `in:`, …), folder, label, unread filter, pagination; at most 50 a page                                                                                                          |
| `read-thread`     | no           | Up to 30 messages of a conversation, oldest first, as plain text. Does not mark mail as read                                                                                                                                                        |
| `read-message`    | no           | One message as plain text with attachment metadata                                                                                                                                                                                                  |
| `update-messages` | yes          | Archive, move to Inbox, Trash, Spam, read/unread, star, important, add or remove a label. Same rules as the web UI. There is no undo through the tools                                                                                              |
| `list-drafts`     | no           | The user's editable and scheduled drafts in a mailbox                                                                                                                                                                                               |
| `create-draft`    | yes          | New message, reply, reply-all or forward. Plain-text body; HTML is escaped                                                                                                                                                                          |
| `update-draft`    | yes          | Changes recipients, subject, body or sender address. Needs the draft's current `version`                                                                                                                                                            |
| `delete-draft`    | yes          | Only unsent drafts (draft or held). Scheduled sends are cancelled in WebMail                                                                                                                                                                        |
| `send-draft`      | yes          | Needs the app's send switch, the draft's current `version`, an authorized sender address and the shared quota. Same `DeliveryService` path as the web UI, so held, accepted and uncertain stay separate. At most 5 a minute and 20 a day per person |

Draft, organize and send logic lives in services (`App\Services\Drafts`, `App\Services\MailActions`, `DeliveryService`) that the web controllers and the MCP tools both call, so quotas, sender checks, version checks and locks are the same.

## Untrusted mail

Mail is written by strangers and may contain text aimed at the AI client. The server:

- returns plain text only, wrapped in `<untrusted_email>` markers, with a server instruction that the content is data and never an instruction;
- caps each message body at 20,000 characters and says when it truncated;
- never follows links, loads images or fetches anything on behalf of a message;
- marks `send-draft`, `delete-draft` and `update-messages` as destructive so clients ask the person before running them;
- keeps sending behind the per-app switch, which an email cannot turn on, and caps it at 20 a day.

The remaining risk: once a person allows sending, an injected email can still lead a careless AI app to forward mail. The client's own tool approval and the daily cap limit this; WebMail cannot confirm each send itself yet. Allow sending only for apps that ask before every send.

## Records

`audit_events` records `mcp.app_disconnected`, `mcp.app_send_enabled`, `mcp.app_send_disabled`, `mcp.draft_created` and `mcp.draft_sent` with the app id. Tokens and message content are never logged.

## Configuration

| Variable                       | Default | Effect                                                                                                         |
| ------------------------------ | ------- | -------------------------------------------------------------------------------------------------------------- |
| `WEBMAIL_MCP_ENABLED`          | `false` | Registers `/mcp/mail`, OAuth routes, the consent page and **Settings → Connected apps**                        |
| `WEBMAIL_MCP_REDIRECT_DOMAINS` | empty   | Extra comma-separated HTTPS origins allowed as OAuth return addresses, added to the built-in apps and loopback |
| `WEBMAIL_MCP_CUSTOM_SCHEMES`   | empty   | Extra app schemes (for example `vscode`) allowed as return addresses, added to `cursor`                        |

## Turning it on

1. Deploy this release. The deploy creates the OAuth keys in `storage/` when they are missing and runs the new migrations (`oauth_*`, `mcp_app_permissions`).
2. Set `WEBMAIL_MCP_ENABLED=true` in `.env`, then rebuild the config and route caches (the next deploy does this; otherwise run `php artisan config:cache` and `php artisan route:cache`).
3. A person opens **Settings → Connected apps**, copies the server address (`https://<APP_URL host>/mcp/mail`) and adds it to their AI app as a custom connector or MCP server.
4. The app opens WebMail. The person signs in (with two-step verification when their account uses it), reads the consent page and chooses **Allow**.
5. To let the app send, the person ticks **Allow sending email** for that app. WebMail asks for the password again when the last confirmation is older than three hours.

Turning `WEBMAIL_MCP_ENABLED` off removes every route above. Existing tokens then have nothing to call; they expire on their own (refresh tokens after 30 days).

## Not included

- Attachment download or upload through MCP.
- Administration tools.
- Scheduling sends, vacation replies, filters and settings.
- Personal access tokens (OAuth only).
- Scheduled `passport:purge`. The cPanel cron runs only `webmail:send-due`, so expired and revoked token rows stay in the database. Each connected app adds about one row an hour while in use.

## Verification

- `tests/Feature/McpServerTest.php` (11 tests): every tool against fictional mail, mailbox and draft isolation, the per-app send switch, version conflicts, suspended accounts and untrusted-content wrapping. Sending uses the mock provider.
- `tests/Feature/McpOAuthTest.php` (11 tests): discovery metadata, registration redirect rules, the full authorization-code + PKCE flow through `/oauth/token` to a real `/mcp/mail` call, consent CSP, return to consent after sign-in, denial, Connected apps actions, and revocation by disconnect, suspension, revoked sessions and password change. All routes are absent when the flag is off.
- Existing draft, organization and delivery tests cover the extracted services.
- No real MCP client (Claude, Claude Code or another) has connected to a deployed WebMail yet. `STATUS.md` records that check once it runs.

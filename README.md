# WebMail by Hookstack — Open-source Laravel Webmail

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="public/brand/webmail-logo-dark.png">
  <img src="public/brand/webmail-logo-light.png" width="360" height="96" alt="WebMail by Hookstack — connected W and envelope logo">
</picture>

**A private, self-hosted webmail application for small teams, built with Laravel 13, React, Inertia and PostgreSQL.** WebMail by Hookstack combines a Gmail-inspired desktop inbox with a distinct mobile interface, administrator-managed accounts, Cloudflare Email Routing for incoming mail and Resend for outgoing mail. Ordinary users do not need provider accounts.

[Get started](#run-locally-with-docker-and-postgresql) · [Architecture](#architecture) · [Documentation](#documentation) · [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [MIT license](LICENSE)

**New here? Read [Set up WebMail](docs/CONFIGURATION.md)** for local startup, personal themes, owner bootstrap, Cloudflare/Resend configuration, mailboxes, troubleshooting and backups. The same guide is available at `/help/setup` before sign-in and from Help, Settings and Connections. **Settings → Themes** includes six account-saved color palettes with independent Light, Dark and System modes.

[![CI](https://github.com/RishadAlam/webmail/actions/workflows/ci.yml/badge.svg)](https://github.com/RishadAlam/webmail/actions/workflows/ci.yml)

**Local milestone, not a deployed mail service.** Provider adapters and deterministic simulators are implemented. External sending is disabled by default. No live email, DNS, provider account or paid resource has been changed. See [STATUS.md](STATUS.md) for executed tests and remaining release gates, and [the UI evidence report](docs/UI_REPORT.md) for the supplied acceptance checklist.

## Desktop and mobile previews

Desktop uses a full-width mailbox and conversation route with an optional reading pane. Phones use a drawer, full-screen search, reader and composer. Both layouts share authorized mailbox access and versioned server drafts. WebMail has its own branding and is not affiliated with Google or Gmail.

![WebMail desktop inbox with the connected W-and-envelope identity, search, folders and message labels](docs/ui-evidence/branding/manual/inbox-light.jpg)

<details>
<summary>Mobile inbox and composer</summary>

<p>
  <img src="docs/review/final/chromium-inbox-390.png" width="300" alt="WebMail mobile inbox with touch-friendly message rows and a Compose button">
  <img src="docs/ui-evidence/mobile/chromium-compose.png" width="300" alt="WebMail full-screen mobile composer with recipient fields and draft status">
</p>

</details>

These screenshots use fictional messages and browser-emulated viewports. They do not establish physical-device, offline draft or live-delivery support.

## Why WebMail

- **Your team's mail, in your application.** Manage people, aliases, shared mailbox memberships and quotas without giving members provider accounts.
- **Familiar email workflows.** Search, conversations, labels, reply/reply-all, forwarding, keyboard controls, light/dark appearance and shared autosaving drafts.
- **Durability before acceptance.** Store inbound MIME before accepting it; retain drafts and ambiguous send outcomes so failures do not silently lose work.
- **Server-enforced access.** Administrator MFA, explicit mailbox permissions, permitted sender identities, encrypted credentials and bounded quota reservations.
- **Strict-free safeguards.** No paid extensions, R2 activation, automatic overages or artificial keep-alives. Unknown usage remains unknown.

Bounded attachment upload/download, labels and incoming filters, snooze, contacts, signatures, templates and full mail preferences are implemented. Complete provider provisioning and the other [release gates](STATUS.md) remain unfinished. This is a pilot for evaluation and development, not a production availability promise.

## Architecture

```mermaid
flowchart LR
    Incoming[Incoming email] --> CF[Cloudflare Email Routing]
    CF --> Worker[TypeScript Worker]
    Worker --> D1[(D1 durable spool)]
    D1 -->|Leased import| App[Laravel + React / Inertia]
    App -->|Commit before acknowledgement| DB[(PostgreSQL)]
    App -->|Authorized send + quota reservation| Resend[Resend]
    Resend -->|Signed delivery events| Worker
```

Laravel **13.39.0** is pinned in `composer.lock`; frontend and Worker dependencies are pinned in `package-lock.json`. The database (MySQL or MariaDB on cPanel; PostgreSQL remains supported) is the application source of truth. The intended hosting profile is the owner's cPanel account with its MySQL database; neither a deployment nor live provider delivery is implied by this diagram. See [verified sources](SOURCES.md) for versions, endpoints and plan limitations.

## Run locally with Docker and PostgreSQL

Docker Compose is the production-compatible database profile. Its database lives in the `webmail-db` named volume; the PHP development server is local-only. These setup commands are for a new checkout. Keep an existing `.env` and `APP_KEY`; replacing the key makes encrypted stored mail unreadable.

```sh
git clone https://github.com/RishadAlam/webmail.git
cd webmail
cp -n .env.example .env
docker compose build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate
docker compose run --rm app php artisan db:seed --class=DemoSeeder
docker compose run --rm app npm ci
docker compose run --rm app npm run build
docker compose up -d
```

Open [WebMail locally](http://localhost:8082). Normal restarts only need `docker compose up -d`. Do not use `down -v` unless you intend to delete the local database. This is not the production deployment.

For local review of the inbox tabs, `php artisan db:seed --class=CategoryDemoSeeder` adds fictional Promotions, Social, Updates and Forums mail to that mailbox.

The fictional demo member is `mira@webmail.test`, password `password`. The fictional owner is `owner@webmail.test`, with the same password and the local-only authenticator seed `JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP`. The demo recovery code is `fictional-recovery-code`. These are public fixtures, never production credentials. The seed refuses to run outside local/testing mock mode. The owner cannot read Mira's mailbox.

## Direct local profile

Requires PHP 8.4+, Composer 2, Node 22.18+ or 24.11+, and a MySQL 8+ server. The verified local Node release was 22.23.4. Install the PHP extensions required by `composer check-platform-reqs`, including PDO MySQL.

```sh
cp -n .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan db:seed --class=DemoSeeder
npm ci
npm run build
php artisan serve --no-reload --host=127.0.0.1 --port=8000
```

Local development uses MySQL. Production startup refuses non-PostgreSQL storage. `npm run dev` is available for development; browser/security evidence uses the built assets and the normal CSP. No paid editor extension or external font service is needed.

The local and test servers use `--no-reload` so Laravel preserves inherited database and security settings when starting PHP. Restart the server after changing environment configuration; PHP source changes still apply on the next request. Without this flag, the server can silently fall back to `.env` instead of the Compose or Playwright database.

## Verification

```sh
php artisan test
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress
npm run check
npm run types:check
npm run types:worker
npm run test:worker
npm run test:frontend
npm run build
npx playwright install chromium firefox webkit
npm run test:e2e
WEBMAIL_BROWSER=firefox npm run test:e2e
WEBMAIL_BROWSER=webkit npm run test:e2e
```

Playwright owns only the disposable `webmail_e2e` MySQL database, seeds fictional messages, starts port 8010, and applies a deliberately small two-recipient daily test cap. It does not reset the normal application database. The guarded acceptance seeder adds a separate mailbox with 79 messages for paging, long conversations, newsletter/details and incoming attachment checks, plus a dedicated sign-in test identity; the original 17-message inbox remains intact. Browsers may require OS libraries (`npx playwright install-deps`); physical devices remain a separate gate. Traces and authentication state are ignored by source control. Screenshots in `docs/ui-evidence` and `docs/review/final` contain fictional data only. Do not rebuild shared frontend assets while browser tests are running.

On macOS 27, the pinned Firefox 157 test binary can fail before loading a page with “Profile missing.” The verified local workaround gives the test process its own ignored application-data directories; it does not touch a personal Firefox profile:

```sh
mkdir -p storage/app/firefox-test-data/{app-data,local-data}
MOZ_APP_DATA="$PWD/storage/app/firefox-test-data/app-data" \
MOZ_LOCAL_APP_DATA="$PWD/storage/app/firefox-test-data/local-data" \
WEBMAIL_BROWSER=firefox npm run test:e2e
```

See the [upstream references](SOURCES.md#macos-browser-verification--november-1-2026) and [current verification report](docs/UI_REPORT.md). This is a test-launch workaround, not an application or browser security-policy change.

For PostgreSQL checks, first create **dedicated disposable** databases `webmail_test`, `webmail_concurrency`, and `webmail_auth_e2e` in the local container. The concurrency and HTTP authentication scripts each enforce their own database name and testing environment:

```sh
docker compose exec -T postgres createdb -U webmail webmail_test
docker compose exec -T postgres createdb -U webmail webmail_concurrency
docker compose exec -T postgres createdb -U webmail webmail_auth_e2e
docker compose exec -T -e APP_ENV=testing -e DB_DATABASE=webmail_test app php artisan test
docker compose exec -T -e APP_ENV=testing -e DB_DATABASE=webmail_concurrency app php scripts/verify-concurrency.php
docker compose exec -T -e APP_ENV=testing -e DB_DATABASE=webmail_auth_e2e app php artisan migrate --force
docker compose exec -T -e APP_ENV=testing -e DB_DATABASE=webmail_auth_e2e app php scripts/verify-auth-runtime.php
```

## Implemented boundaries

- Authentication without signup, owner/admin MFA session verification, server mailbox policies, no implicit administrator access to mail, original WebMail by Hookstack branding. Managed email identities cannot be self-edited; suspension/password changes invalidate other sessions and remembered logins. Self-service account deletion is disabled to preserve accepted mail.
- Authorized all-mail metadata search with labeled sender/recipient/subject/label/date fields, folder/category/unread/attachment controls and bounded `from:`, `to:`, `subject:`, `in:`, `is:`, `has:attachment`, `before:`, `after:` and `label:` operators. Existing terms survive reopening; submission is explicit and invalid queries remain editable. Paginated conversations, Reply-To-aware reply/reply-all, forward drafts, star/read/archive/spam/trash, manual importance, snooze, additive colored labels and version-checked Undo are integrated. Incoming filters match sender, recipient and subject; blocked senders move retained mail to Spam. Categories are assigned manually or by explicit rules, not inferred by AI.
- One shared autosaving composer with permitted From identities, recipient suggestions from private contacts, encrypted plain-text signatures/templates, and preserved draft/recipient state across responsive layouts and navigation. Full mail settings synchronize with Quick settings and Appearance: three densities, right/below reading panes, page size, inbox order, default reply, snippets, hover actions, browser spellcheck, opt-in shortcuts, unread tab count and auto-advance.
- User creation/suspension, session revocation, member password reset, bounded aliases/shared mailboxes/memberships/storage quotas and usage/delivery/audit views inside WebMail. New receiving addresses remain **pending directory synchronization** until an acknowledged versioned snapshot; deterministic local sync is labeled simulated.
- Owner-only encrypted connection save/rotation/clear, masked state and bounded read-only access checks. Credential changes require current MFA and recent password confirmation; ordinary users need no provider accounts. Connection checks do not prove live delivery.
- Transactional recipient reservations, immutable send intents, ambiguous outcomes kept separate from acceptance/delivery, recipient-level signed event processing, retained drafts on failure. Definite failures can be copied. Unattempted queued intents can resume using their original immutable payload, idempotency key and reservation; uncertain sends cannot be blindly retried.
- Bounded MIME persisted in D1 before acceptance; leased imports acknowledge only after database commit. Raw MIME is retained; active HTML is sanitized and sandboxed, remote images blocked. Authorized users can download the original `.eml` and bounded individual incoming attachments. Composer uploads support PDF, PNG, JPEG, GIF and TXT, at most 10 files and 128 KiB combined raw bytes, within the 256 KiB encoded whole-message limit. Files are encrypted, authorized on every request, forced to download with safe response headers, and excluded from private caches. Inline attachment preview is not implemented. Complex or oversized MIME parsing fails safely while retaining the original.
- Explicit permanent deletion of selected Trash mail requires typed confirmation. Import tombstones, send evidence and reservations survive deletion; storage accounting retains all saved and immutable reference drafts. No automatic purge of unimported accepted mail.
- Public-static-only service-worker cache, public offline explanation and private history/session checks. No durable offline draft, push, background send or native keyboard claim.

The default application budgets are 5 people, 25 MiB per mailbox, 350 MiB logical organization content, a 50 MiB accounted D1 spool, 256 KiB encoded MIME and a 750 MiB physical PostgreSQL admission ceiling. These are **application safeguards**, not provider plan guarantees. Unknown provider usage stays unavailable; stale outbound usage blocks admission. Quota reconciliation intentionally errs toward holding mail.

## Provider bootstrap and deployment

The Worker is in `worker/`, with D1 schema, signature verification and local runtime tests. Existing D1 databases need `worker/migrations/0002_acknowledged_payload_retention.sql`; fresh databases use the current schema only. Acknowledged raw payloads are retained for a bounded 24-hour default recovery window (configurable 1–24 hours) and still count toward spool usage. Pending accepted mail is never expired. Mail the Worker cannot store goes to an optional backup inbox (`FALLBACK_FORWARD`) or gets a temporary failure so the sender retries, and the cron emails that inbox when mail is at risk. See [delivery recovery](docs/DELIVERY_RECOVERY.md) and [import recovery](docs/IMPORT_RECOVERY.md). `worker/wrangler.jsonc` deliberately contains undeployed placeholders. Its scheduled wake occurs only for an actual pending backlog, with backoff; there are no keep-alive pings.

The current control plane supports in-app encrypted connections, bounded read-only Cloudflare zone/DNS inspection, versioned recipient-directory synchronization and routine supported mailbox administration. Delivery now exposes redacted import incidents and a bounded, MFA-protected pending-import retry. The complete resumable domain/DNS/routing/Worker/webhook provisioning wizard, role/ownership transfer and broader provider-reconciliation UI remain unfinished. No DNS mutation is implemented or silently attempted.

Publishing a GitHub release runs `.github/workflows/deploy.yml`: it builds `build/release.zip` with `deploy/build-zip.sh`, uploads it to the cPanel site directory over FTPS, and a per-minute cron job runs `deploy/cpanel-deploy.sh` to check the configuration, migrate and go live. `composer build-zip` builds the same zip for a manual upload. `Dockerfile` remains a hardened PHP/Apache image for local production checks and recovery drills. See [deployment and recovery](docs/DEPLOYMENT.md), [recipient-directory protocol](docs/RECIPIENT_DIRECTORY.md) and [administration/retention](docs/ADMINISTRATION_AND_RETENTION.md). Local TLS/container, simulated cPanel deploy and PostgreSQL restore drills have passed; they are not proof of a live cPanel/Neon deployment. The cPanel account is owner-supplied hosting outside the $0 service-bill budget unless it is free, and shared hosting remains a limited pilot without an availability guarantee.

Provider account creation/authorization, initial hosting/database deployment, application master-key creation and the single-use interactive `webmail:bootstrap-owner` command are owner bootstrap exceptions. The current implementation has no browser installation-claim wizard. Billing, account verification/appeals, inaccessible Free metrics and offline disaster recovery remain provider/owner responsibilities. Before changing DNS or routing, generate an exact diff and obtain explicit approval. Do not activate R2, paid Workers, overages, extra quota-evasion accounts or keep-alives.

Go-live still needs the unfinished provisioning/reconciliation work, actual free-account verification, real Cloudflare/Resend mail tests, Worker Free CPU measurement, off-machine database backup/restore, hosted cold-start observation and physical-device acceptance. See [PLAN.md](PLAN.md), [SOURCES.md](SOURCES.md) and [STATUS.md](STATUS.md). The [Gmail comparison](docs/GMAIL_COMPARISON.md) explains the UI choices and their evidence limits.

Existing configuration keys, database names, protocol headers, source directories and fictional `webmail.test` identities retain their legacy names to preserve compatibility. They are internal identifiers, not the displayed product name.

## Documentation

| Guide                                                            | What it covers                                                           |
| ---------------------------------------------------------------- | ------------------------------------------------------------------------ |
| [Set up WebMail](docs/CONFIGURATION.md)                          | Local startup, personal themes, provider connections and troubleshooting |
| [Logo-agent prompt](docs/LOGO_PROMPT.md)                         | Original brand concepts and export requirements                          |
| [Brand assets](docs/BRANDING.md)                                 | Approved logo, theme colors, icons and reproducible exports              |
| [Status and release gates](STATUS.md)                            | Executed checks, known gaps and next steps                               |
| [Implementation plan](PLAN.md)                                   | Product scope and phased delivery                                        |
| [Deployment and recovery](docs/DEPLOYMENT.md)                    | Runtime, owner bootstrap, strict-free limits and restore procedures      |
| [Mailbox administration](docs/ADMINISTRATION_AND_RETENTION.md)   | Accounts, membership, quotas and permanent deletion                      |
| [Recipient directory](docs/RECIPIENT_DIRECTORY.md)               | Worker synchronization protocol and failure handling                     |
| [Desktop design](DESIGN.md) / [mobile UX](MOBILE_UX.md)          | Layouts, interactions, accessibility and draft preservation              |
| [UI acceptance evidence](docs/UI_REPORT.md)                      | Browser results, screenshots and untested device behavior                |
| [Screenshot feature comparison](docs/GMAIL_SCREENSHOT_REVIEW.md) | Implemented Gmail-inspired workflows and explicit scope limits           |
| [Official sources](SOURCES.md)                                   | Verified provider documentation and pinned dependencies                  |

## Contributing and support

WebMail is created by **Hookstack**. Read [CONTRIBUTING.md](CONTRIBUTING.md) before proposing changes. Use [GitHub issues](https://github.com/RishadAlam/webmail/issues) for reproducible bugs and feature proposals, and follow [SECURITY.md](SECURITY.md) for private vulnerability reports. Never post credentials, recovery codes, real messages or database exports.

## License and acknowledgements

WebMail is available under the [MIT license](LICENSE). It builds on the Laravel React starter kit and other open-source dependencies; see [third-party notices](THIRD_PARTY_NOTICES.md). Provider accounts and services retain their own terms and limits.

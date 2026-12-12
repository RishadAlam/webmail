# WebMail by Hookstack: deployment and recovery

For the step-by-step first-time workflow, start with [Set up WebMail](CONFIGURATION.md). This runbook covers the hardened runtime and recovery commands. Its `rtk proxy` prefix is a development command wrapper; if RTK is not installed, run the command following that prefix directly.

WebMail runs on the owner's cPanel hosting account, with the cPanel MySQL or MariaDB server as its database. A GitHub release builds a zip, uploads it over FTPS, and a cron job on the server installs it. The server needs no shell, Node or Composer. The cPanel account is owner-supplied hosting: it is outside the $0 service-bill budget unless the account itself is free. Cloudflare and Resend stay on their Free plans. Shared hosting gives no availability guarantee, so this remains a limited private pilot. A successful local build or simulated deploy is not evidence of a live deployment or reliable business mail.

## How a deploy works

1. `composer build-zip` (or the GitHub workflow) runs `deploy/build-zip.sh`. It copies the tracked files into `build/stage`, installs the Composer packages without the dev packages, builds the frontend assets and collects only the runtime paths into `build/release.zip`. The zip has `app`, `bootstrap`, `config`, `database/migrations`, `public`, `resources/views`, `routes`, `vendor`, the four guides that `/help` serves, `artisan`, the Composer files and `deploy/cpanel-deploy.sh`. It has no `.env`, tests, seeders, factories, frontend source, Worker or development packages. The build stops if an environment, database or key file is in the release.
2. `release.zip` goes into the site directory, for example `/home/<user>/webmail`. The file `deploy.ready`, which holds the release tag, goes into the same directory last.
3. Each minute, cron runs `deploy/cpanel-deploy.sh`. It does nothing until `deploy.ready` exists. Then it puts the site in maintenance mode, extracts the zip with PHP `ZipArchive` in parts of 4 seconds (some hosts stop a long PHP process), deletes the stale files and runs, in this order: `webmail:check-production`, `migrate:status`, `migrate --pretend`, `migrate --force`, `config:cache`, `route:cache`, `view:cache` and `up`. Last, it writes `live <tag>` to `deploy.log`.

The script never seeds, never generates `APP_KEY`, never creates an owner and never clears the application cache, so login throttles survive a deploy. Production refuses `migrate:fresh`, `migrate:reset`, `migrate:refresh` and `db:wipe`.

If a step fails, the script renames the marker to `deploy.failed`, writes `failed <tag>` to the log and stops. Cron does not run that deploy again. If the extract had started, the site stays in maintenance mode: new code on a half-migrated database must not serve mail. Read the log, correct the cause, and rename `deploy.failed` to `deploy.ready`. The zip is already extracted, so the retry runs only the checks, migrations and caches.

An extract does not remove the files that a new release deleted. A stale migration would still run, and a stale class would still autoload. For this reason, the zip has `release.manifest`, a list of each file under `app`, `config`, `database/migrations`, `docs`, `public/build`, `resources/views` and `routes`. After the extract, the script deletes each file under those paths that the list does not have and writes `pruned <file>` to the log. It does not touch `.env`, `storage`, `vendor` or the rest of `public`.

Migrations run automatically on each deploy. The plan goes to `deploy.log` first, but nothing waits for approval. Review each new migration in the release diff before you publish the release, and take a database backup first when the release changes the schema. See the backup procedure below.

## Step-by-step setup: cPanel and GitHub

Do these steps once, in this order. Replace `<user>` with the cPanel user name and `mail.example.org` with the real host name of the application.

### A. cPanel

1. **PHP.** In **MultiPHP Manager**, set PHP 8.4 for the domain. In **Select PHP Version → Extensions** (or ask the host), enable `pdo_mysql`, `mbstring`, `dom`, `xml`, `xmlwriter`, `zip`, `fileinfo` and `opcache`. In **MultiPHP INI Editor**, set `display_errors=Off`, `memory_limit=96M`, `max_execution_time=30`, `post_max_size=2M`, `upload_max_filesize=1M` and `max_file_uploads=3`.
2. **Database.** In **MySQL® Databases**, create a database, for example `<user>_webmail`. Create a user, for example `<user>_webmail`, with a long random password. Add the user to the database with **ALL PRIVILEGES**. The server must be MySQL 8.0.13 or later, or MariaDB 10.6 or later; **phpMyAdmin** shows the version.
3. **Site directory.** In **File Manager**, create `/home/<user>/webmail`. It must be outside `public_html`, because only its `public` folder may be served.
4. **Domain.** In **Domains**, create the domain or subdomain, for example `mail.example.org`. Set its document root to `/home/<user>/webmail/public`. Serve WebMail on this one host name only; another alias gets a 400 response.
5. **HTTPS.** In **SSL/TLS Status**, run AutoSSL for the domain, or install a certificate. `APP_URL` must be HTTPS.
6. **Environment file.** Generate an application key on your own machine with `php artisan key:generate --show` in a checkout. Keep it in your password manager: without it, stored mail cannot be decrypted. In File Manager, create `/home/<user>/webmail/.env` with the values below. The deploy script sets its mode to `0600`.

```
APP_NAME="WebMail by Hookstack"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://mail.example.org
APP_KEY=base64:<the key from step 6>
MAIL_DOMAIN=example.org

# Use DB_CONNECTION=mariadb on a MariaDB server.
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=<user>_webmail
DB_USERNAME=<user>_webmail
DB_PASSWORD=<the database password>

SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
CACHE_STORE=database
QUEUE_CONNECTION=database
LOG_CHANNEL=daily
LOG_LEVEL=warning

STRICT_FREE_MODE=true
WEBMAIL_PROVIDER=resend
EXTERNAL_SENDING_ENABLED=false
MAIL_MAILER=array
WEBMAIL_DATABASE_STOP_BYTES=786432000
```

Set `WEBMAIL_DATABASE_STOP_BYTES` below the disk space that the cPanel plan leaves for this database. Do not leave a line with an empty value for a setting you do not use; remove the line. 7. **FTP account.** In **FTP Accounts**, create an account whose directory is `/home/<user>/webmail`. GitHub uses it to upload the release. Note the FTP server name that cPanel shows under **Configure FTP Client**. 8. **Cron job.** In **Cron Jobs**, add a job with the common setting **Once Per Minute** (`* * * * *`) and this command. Use the PHP path of the host; on CloudLinux it is usually `/opt/alt/php84/usr/bin/php`.

```
PHP=/opt/cpanel/ea-php84/root/usr/bin/php bash /home/<user>/webmail/deploy/cpanel-deploy.sh >> /home/<user>/webmail/deploy.log 2>&1
```

The job does nothing until the first release uploads `deploy/cpanel-deploy.sh`. Between deploys, the same job runs `php artisan webmail:send-due` once a minute. It sends scheduled messages that are due and pending vacation replies, and makes no provider call when nothing is due. It is skipped while a deploy runs, after a failed deploy and in maintenance mode, and a lock file (`send-due.lock`) stops two runs from overlapping. A deploy waits up to 110 seconds for a running send pass before it replaces files. Add no `queue:work` or `schedule:run` job, and no keep-alive. Due mail also goes out whenever someone's open WebMail tab checks for new mail.

### B. GitHub

1. Open the repository, then **Settings → Environments → New environment**. Name it `production`. Optional: under **Required reviewers**, add yourself, so each deploy waits for your approval.
2. In the `production` environment, under **Environment secrets**, add these secrets:

| Secret         | Value                                                                                                |
| -------------- | ---------------------------------------------------------------------------------------------------- |
| `FTP_HOST`     | The FTP server name from step A7. Use the server host name if the certificate is for that name.      |
| `FTP_USER`     | The FTP account from step A7, for example `deploy@example.org`.                                      |
| `FTP_PASSWORD` | The password of that FTP account.                                                                    |
| `FTP_PORT`     | Optional. The default is 21 (explicit FTPS).                                                         |
| `FTP_TARGET`   | The path from the FTP account's own directory. For an account rooted at the site directory, use `.`. |

3. Make sure the **CI** workflow passed on the `main` commit that you will release. Pull requests run the browser checks in Chromium only and skip the PostgreSQL pass; the push to `main` runs Chromium, Firefox, WebKit and PostgreSQL, so wait for that run before you publish.

### C. First release

1. In GitHub, open **Releases → Draft a new release**. Create a tag such as `v0.1.0` on `main` and select **Publish release**.
2. Open **Actions → Deploy**. Approve the run if you set a reviewer. The run builds the zip and uploads `deploy/cpanel-deploy.sh`, `release.zip` and `deploy.ready` over FTPS (`--ssl-reqd`); the password goes to curl in a temporary netrc file, not on the command line.
3. Within two minutes, open `/home/<user>/webmail/deploy.log` in File Manager. Wait for `live v0.1.0`. On `failed`, read the lines above it, correct the cause, and rename `deploy.failed` to `deploy.ready`.
4. Open `https://mail.example.org/up`. It must return 200.

### D. First owner account

1. Open **Terminal** in cPanel, or connect with SSH. The command needs an interactive terminal; if the host has neither, ask the host to enable SSH for this one step.
2. Run `cd ~/webmail && /opt/cpanel/ea-php84/root/usr/bin/php artisan webmail:bootstrap-owner` and answer the questions. The password needs 16 or more characters with mixed case, a number and a symbol.
3. Sign in at `https://mail.example.org/login`. Open **Settings → Security**, enroll an authenticator and store the recovery codes. Sign out and sign in again with the code before you open Administration.

### E. Each later release

Wait for the full CI run on the `main` commit, then publish a new GitHub release. Review new migrations in the release diff first, and back up the database (below) when the release changes the schema: the deploy script migrates without waiting. After you change `.env` on the server, upload an empty `deploy.ready` file to the site directory; the script then rebuilds the config cache.

## Deploy from GitHub

`.github/workflows/deploy.yml` runs when you publish a release, in the `production` environment. It builds the zip on a clean runner and uploads three files over FTPS in this order: `deploy/cpanel-deploy.sh` (so the first deploy has the script), `release.zip`, and `deploy.ready` (last, so cron starts only after the zip is complete).

## Deploy by hand

1. Run `composer build-zip`.
2. In File Manager, upload `build/release.zip` into the site directory. Do not extract it.
3. Upload `build/deploy.ready` into the site directory.
4. Open `deploy.log`. Wait for `live <tag>`.

For the first deploy by hand, also upload `deploy/cpanel-deploy.sh` into `<site directory>/deploy/`.

## Container runtime

`Dockerfile` remains a hardened PHP 8.4 Apache image for local production checks, the runtime smoke test and the recovery drill. It is not the hosted runtime. It does not contain Node, Composer, PHPUnit, tests, source frontend, `.env` or development dependencies, and its entrypoint never migrates, seeds, generates a key or provisions an owner. [Laravel deployment](https://laravel.com/framework/docs/13.x/deployment)

The `/up` route checks that Laravel can boot. It deliberately does not query the database or providers on every health probe. It does not prove database connectivity, receiving, sending or mailbox readiness. Those are separate release checks.

## Configuration before the first deployment

Keep a protected environment file outside the repository on the owner's machine; use filesystem permissions equivalent to `0600`. The examples below use `/secure/webmail/production.env` as a path to be replaced. Never paste its values into an issue, log, screenshot or command argument. Upload the same values as `.env` in the site directory on the server, outside `public`. Docker daemon administrators can inspect container environment variables, so run these commands only on a trusted machine.

| Setting                                       | Requirement                                                                                                                                                                       |
| --------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `APP_ENV` / `APP_DEBUG`                       | `production` / `false`                                                                                                                                                            |
| `APP_URL`                                     | The exact HTTPS origin that users and health checks will use, with no credentials, path, query or fragment                                                                        |
| `APP_KEY`                                     | One owner-generated valid Laravel encryption key, preserved across every restart, redeploy and restore                                                                            |
| `MAIL_DOMAIN`                                 | The owner's main public receiving domain; local/example/reserved names, including the `webmail.test` fallback, fail production boot. Add more domains in Administration → Domains |
| `DB_CONNECTION`                               | `mysql` (MySQL 8.0.13+) or `mariadb` (MariaDB 10.6+); `pgsql` remains supported                                                                                                   |
| `DB_HOST` / `DB_DATABASE` / `DB_USERNAME`     | `localhost` and the cPanel database and user. A remote MySQL host also needs `MYSQL_ATTR_SSL_CA`; the guard then verifies the server certificate                                  |
| `DB_SSLMODE`                                  | PostgreSQL only: `verify-full`; the guard also checks the resolved URL options and rejects any downgrade                                                                          |
| `SESSION_DRIVER` / `SESSION_ENCRYPT`          | `database` / `true`                                                                                                                                                               |
| `SESSION_SECURE_COOKIE` / `SESSION_HTTP_ONLY` | Both `true`                                                                                                                                                                       |
| `SESSION_SAME_SITE` / `SESSION_DOMAIN`        | `lax` or `strict`; leave domain unset for host-only cookies                                                                                                                       |
| `CACHE_STORE` / `QUEUE_CONNECTION`            | `database` / `database`; WebMail queues no jobs, so no worker runs                                                                                                                |
| `LOG_CHANNEL` / `LOG_LEVEL`                   | `daily` / `warning` on cPanel (`storage/logs`, outside `public`); `stderr` in the container image                                                                                 |
| `DB_SSLROOTCERT` (PostgreSQL only)            | The host's CA bundle for `verify-full`, usually `/etc/pki/tls/certs/ca-bundle.crt` on cPanel; `system` with libpq 16 or later                                                     |
| `EXTERNAL_SENDING_ENABLED` / `MAIL_MAILER`    | `false` / `array` until explicit live-provider checks are complete                                                                                                                |
| `WEBMAIL_PROVIDER`                            | `resend` on the hosted pilot; `mock` only for clearly marked local tests                                                                                                          |
| `TRUSTED_PROXIES`                             | Optional comma-separated verified ingress IPs or bounded CIDRs; unset means trust none                                                                                            |

On cPanel, `DB_SSLROOTCERT` names the CA bundle; without it libpq looks for `~/.postgresql/root.crt` and `verify-full` fails. The container image supplies the system CA bundle through `PGSSLROOTCERT` and sets a 10-second libpq connection timeout. Verify Neon TLS using the actual endpoint before release; local test-CA TLS does not exercise Neon's certificate chain. Database credentials are not needed to build the image. The receiving-domain guard validates syntax and excludes special-use/private namespaces; it performs no DNS lookup and does not prove domain ownership or mail routing. [libpq environment variables](https://www.postgresql.org/docs/current/libpq-envars.html), [IANA special-use domains](https://www.iana.org/assignments/special-use-domain-names)

`webmail:check-production` checks configuration without opening a database/provider connection. Boot rejects debug mode, a resolved database driver other than MySQL, MariaDB or PostgreSQL (including a URL driver override), a MySQL connection that is neither on this server nor over verified TLS, a PostgreSQL connection without `sslmode=verify-full`, non-database or unencrypted/insecure sessions, missing/invalid encryption keys, non-HTTPS origins, reserved receiving domains and wildcard proxy trust. Provider credentials are not demanded merely to install the app. Passing this command does not authorize sending or prove infrastructure readiness.

The production host allowlist is the exact `APP_URL` hostname. Forwarded host headers are never trusted. Only explicitly configured proxies can supply forwarded client address, scheme and port; generated URLs use the configured HTTPS origin. Do not set wildcard proxy trust to fix a deployment. If ingress addresses are unknown, leave trust disabled, confirm canonical HTTPS links/cookies and accept that IP-based throttling may see the proxy address. Serve WebMail on one host name only. A second domain or alias on the same document root gets a 400 response, because its host is not `APP_URL`'s host.

## Owner-controlled installation

The first deploy creates the schema. To check the production environment before that, from an owner-controlled machine, build the container image from the reviewed source:

```sh
rtk proxy docker build --tag webmail:reviewed --file Dockerfile .
rtk proxy docker run --rm --env-file /secure/webmail/production.env --entrypoint php webmail:reviewed artisan webmail:check-production --no-interaction
```

Verify the intended database name and host, and back up any existing data. The deploy script migrates automatically, so inspect the migration plan before you publish a release that changes the schema. Never use `migrate:fresh`, `db:wipe`, `--seed`, the demo seeder or a new `APP_KEY` on an existing installation.

```sh
rtk proxy docker run --rm --env-file /secure/webmail/production.env --entrypoint php webmail:reviewed artisan migrate:status
rtk proxy docker run --rm --env-file /secure/webmail/production.env --entrypoint php webmail:reviewed artisan migrate --pretend --force
rtk proxy docker run --rm --env-file /secure/webmail/production.env --entrypoint php webmail:reviewed artisan migrate --force --no-interaction
```

After the first deploy, for an empty installation only, the owner runs the bootstrap command in a private interactive terminal: cPanel **Terminal** (`cd ~/webmail && php artisan webmail:bootstrap-owner`) if the host has it, or the container image on the owner's machine. Verify ownership of the entered email address first; the CLI records it as owner-verified and sends no verification message. The password is hidden, has no command-line/environment option, and requires at least 8 characters and rejects passwords known from data breaches. There is no public installation-claim route or default production password.

```sh
rtk proxy docker run --rm -it --env-file /secure/webmail/production.env --entrypoint php webmail:reviewed artisan webmail:bootstrap-owner
```

The command locks a singleton installation row and creates one owner in a transaction. It refuses an existing user population, noninteractive input or a previously consumed bootstrap latch. Removing the owner does not reopen bootstrap; it is not an account-recovery backdoor. It creates no mailbox, provider account, sender address or MFA exemption.

After sign-in, open `/settings/security`, confirm the password, enroll and confirm an authenticator, and store recovery codes separately. Sign out and sign in with password plus TOTP before using Administration. Owners/admins cannot use passkey login because the installed passkey login flow does not establish the required Fortify TOTP session marker. Member passkey login and authenticated passkey confirmation retain their existing flows. Policy tests are not physical-device passkey certification.

Publish the first release only after reviewing these gates. Each release deploys when it is published; leave the `production` environment reviewer on if you want a second approval. Confirm the cPanel plan's disk, process and bandwidth limits and its renewal cost in the current account. Never add quota-evasion accounts or artificial wake traffic. Provider accounts, initial secrets, hosting billing, verification issues and unavailable-host recovery are explicit owner responsibilities.

## Backup and restore procedure

### MySQL on cPanel

**Daily automatic backup.** The deploy cron (`deploy/cpanel-deploy.sh`, every minute) also runs `php artisan webmail:backup` once a day, between deploys. It needs no extra cron entry. The command:

- runs `mysqldump --single-transaction` with the database password in a temporary `0600` options file, never on the command line;
- writes `storage/app/private/backups/webmail-<UTC time>.sql.gz` (mode `0600`, folder `0700`, outside the web root) and keeps the newest `WEBMAIL_BACKUP_KEEP` copies (default 14, at most 60) whose total stays within `WEBMAIL_BACKUP_MAX_BYTES` (default 1 GiB; the newest copy is always kept). Stored mail is encrypted and barely compresses, so each copy is close to the database size;
- keeps no file when `mysqldump` fails or its output lacks the final `-- Dump completed` line;
- logs to `storage/logs/backup.log`. A failed run is tried again the next day.

Set `WEBMAIL_MYSQLDUMP` if the host's `mysqldump` is not on the cron `PATH`. Backups on the same server do not survive losing the server: download the newest file regularly (for example weekly) over FTPS or **File Manager** to encrypted storage you control. Each copy uses disk space on the cPanel plan: set `WEBMAIL_BACKUP_MAX_BYTES` well below the plan's free space, leaving room for one more copy while a backup is written. A deploy waits for a running backup before it replaces files.

**Manual backup.** Before each release that changes the schema, also export the database by hand. In cPanel, use **Backup → Download a MySQL Database Backup**, or in Terminal:

```sh
mysqldump --single-transaction --routines --no-tablespaces --default-character-set=utf8mb4 -u <user>_webmail -p <user>_webmail | gzip > ~/webmail-$(date +%F).sql.gz
```

`mysqldump` asks for the password, so it does not appear in the shell history. Move the file to encrypted storage off the server, then delete it from the server. Keep `APP_KEY` with it, but in a separate secure store: a dump without that key cannot decrypt mail. To restore, create an empty database in **MySQL® Databases**, import the file with **phpMyAdmin → Import** or `gunzip -c <file> | mysql -u <user> -p <database>`, point `.env` at it, and upload `deploy.ready`.

The PostgreSQL procedure below applies only to an installation that uses `pgsql`.

The database backup must include encrypted original MIME, drafts and versions, send intents and provider IDs, quota reservations, ingress receipts, provider event IDs, directory revision state, encrypted provider settings and the installation latch. A database dump without the original `APP_KEY` cannot recover encrypted content. Preserve any configured previous encryption keys as well. Keep keys and MFA recovery material in a separate owner-controlled secure store.

Use a compatible PostgreSQL client on the owner's machine and its protected service/password files (`PGSERVICEFILE` and `PGPASSFILE`, password file mode `0600`). Do not put a connection URL/password in the command line. The service entries below are examples: `webmail_source` must resolve to the verified source; `webmail_restore_disposable` must resolve to a separately created, empty database. Confirm both with `current_database()` before any operation. [PostgreSQL connection service files](https://www.postgresql.org/docs/current/libpq-pgservice.html), [pg_dump](https://www.postgresql.org/docs/current/app-pgdump.html), [pg_restore](https://www.postgresql.org/docs/current/app-pgrestore.html)

```sh
rtk proxy env PGSERVICE=webmail_source psql --no-psqlrc --command 'select current_database(), current_user;'
rtk proxy env PGSERVICE=webmail_source pg_dump --format=custom --no-owner --no-privileges --file /secure/webmail/backup-before-change.dump
rtk proxy sha256sum /secure/webmail/backup-before-change.dump
rtk proxy env PGSERVICE=webmail_restore_disposable psql --no-psqlrc --command 'select current_database(), current_user;'
rtk proxy env PGSERVICE=webmail_restore_disposable pg_restore --exit-on-error --single-transaction --no-owner --no-privileges --dbname service=webmail_restore_disposable /secure/webmail/backup-before-change.dump
```

A PostgreSQL custom-format archive is not itself encrypted. Place real dumps in owner-controlled encrypted storage outside the ephemeral host, restrict local permissions, record checksum/schema/image revision/time, retain an independent copy, and verify that copy can be read. Do not store the sole backup beside the running service or assume a provider's short restore window is a full backup policy. Choose a backup frequency and retention policy with the owner; no scheduled backup or cloud transfer has been activated here.

Restore first into a new isolated database with external sending disabled and the original encryption key. Do not use `--clean` against the live database or switch application traffic before validation. Compare row counts and integrity manifests, decrypt representative original MIME and drafts, check draft versions and attachments where present, and confirm all ingress/event/idempotency IDs and uncertain sends survived. Preserve accepted D1 spool data; do not clear it to make a restore appear synchronized. Reconcile directory revision state before publishing another snapshot. A restored uncertain send must remain uncertain until provider evidence resolves it; never reset its idempotency key or blindly resend outside the provider's supported window.

An older database restore also rolls back import receipts, quotas, session state and directory revisions. Reconcile the restore point with retained D1/provider evidence, preserve original keys/IDs, and invalidate restored browser sessions before re-enabling access. Record and approve the actual recovery/cutover plan. Any DNS change requires a concrete reviewed diff and explicit approval. An inaccessible application cannot perform its own recovery; this procedure runs from the owner's trusted machine.

## Executed local recovery drill

On November 1, 2026, the following completed successfully against local PostgreSQL 17 and fictional records only:

```sh
rtk proxy sh docker/recovery-drill.sh /tmp/webmail-recovery-drill-20261101-final
```

The script creates only `webmail_recovery_source` and `webmail_recovery_restored`, refuses preexisting databases/evidence directories, bounds each operation with a timeout, and drops only the databases it created. It migrated the disposable source, inserted fictional encrypted content, made a custom-format dump, restored into the empty target in one transaction, and compared source/restored manifests byte-for-byte. The main `webmail` database was untouched. The test retained exactly one row in each of ten checked tables, equal MIME/draft plaintext and ciphertext hashes, draft version 7, stable draft/send/receipt/event IDs, an `uncertain` send, its quota reservation and the consumed owner latch. A wrong encryption key failed to decrypt MIME. Evidence and a separate fictional fixture key remain in the named local directory; the key is not committed.

This is an application-schema PostgreSQL recovery drill. It does not verify a live Neon backup, D1 disaster recovery, real attachments, provider reconciliation, off-machine backup transport or actual outage recovery.

## Release evidence and remaining gates

Executed on November 1, 2026: the full PHP suite passed on both in-memory SQLite and dedicated local PostgreSQL `webmail_test`, each with 201 passed, 16 disabled-feature skips and 1,045 assertions. The 54 focused production/owner/passkey/password-session/auth-throttle tests also passed with 159 assertions; scoped Pint passed; PHPStan reported zero errors; both shell scripts passed syntax checks; the blueprint parsed as one Free Docker web service with automatic deploys off, an explicit mail domain and no database service. The final isolated image built successfully, including 2,356 frontend modules. Docker reports its local image ID as `sha256:01312e5ca676fa94c90a8646b027d5266fa77a372754d038962300cc6b815852` (the OCI manifest-list digest in this Docker store).

This image includes the final composer save-state and serialization fixes, Trash draft-accounting fix, enlarged-text row spacing and HTML-table readability changes. A 276-file application/frontend/runtime input manifest stayed identical before and after the build and after its smoke test; all 108 copied runtime source files matched the image. The full PHP suites ran after the final backend changes; only the composer frontend changed afterward. The [source manifest](review/production-source.json) and [command/result evidence](review/production-runtime.json) record the exact snapshot and checks. The shared development `public/build` was not modified by the isolated image build.

The final container smoke test passed with its own PostgreSQL 17 container, internal Docker network, temporary database `webmail_runtime_review`, one-day test CA and server certificate. It confirmed TLS via `pg_stat_ssl`, rejected a wrong hostname and untrusted CA, and verified `/up` and `/login` return 200, private response headers, secure HttpOnly cookies, blocked private files, host/proxy handling, non-root permissions, absent development tools/dependencies, rejected unsafe startup configuration and graceful exit 0 without an OOM at 0.1 CPU / 512 MiB. It removed its own containers, volatile database and network; it never contacted the existing Compose database. The fixture scripts are not included in the production image.

Run this smoke script on a Linux Docker host with direct access to its private bridge. Docker omits published host ports on an internal network, so the harness inspects the test container's private address and probes it directly with HTTP proxies disabled. The check does not open a public port or relax production TLS/host validation.

```sh
rtk php artisan test --compact tests/Feature/ProductionRuntimeTest.php tests/Feature/OwnerBootstrapTest.php tests/Feature/Auth/ThrottleResponseTest.php tests/Feature/Auth/PasskeyLoginPolicyTest.php tests/Feature/Settings/PasswordSessionTest.php
rtk proxy docker build --tag webmail-production-review:local --file Dockerfile .
rtk proxy python3 docker/runtime-smoke.py
```

Executed on November 28, 2026: `deploy/build-zip.sh` and `deploy/cpanel-deploy.sh` ran in a local Docker simulation of the cPanel flow against PostgreSQL 17 with `verify-full` and a test CA: first deploy, no-op run, prune of stale files, a blocked unsafe configuration that kept maintenance mode, and recovery by renaming `deploy.failed`. No FTP upload, cPanel account or hosted database was used. See `STATUS.md`.

Still required before real mail: review final checks in `STATUS.md` and `UI_ACCEPTANCE.md`; verify the cPanel account's PHP extensions, MySQL/MariaDB version and disk limits, HTTPS/canonical host, a live deploy through the workflow, owner MFA and recovery possession, external backup retention/restore, provider permissions and domain authorization, Cloudflare/D1 ingress durability and Free CPU limits, Resend idempotency/delivery behavior, quota enforcement, and physical-device acceptance. Use a controlled test mailbox before any migration. Keep external sending disabled until those checks and the owner's intended release are explicit. No live-provider, DNS, hosted database or hosted uptime success is claimed by the local evidence.

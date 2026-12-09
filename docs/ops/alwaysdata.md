# Alwaysdata deployment preparation

This is a runbook only; no remote server or production database was accessed.
The deployment remains sandbox-only: `PAYMENT_GATEWAY=legacy` is the default
and the PawaPay gateway accepts only `https://api.sandbox.pawapay.io`.

## 1. PHP site

In the Alwaysdata control panel, set the PHP site's document root to
`$HOME/transito/Transito-api/public` (never the project root). Use the PHP
version required by `composer.json` (`>=8.2`) and keep CLI PHP on the same
version.

Enable and verify `gd`, `intl`, `pdo_mysql`, `openssl`, `curl`, `mbstring`,
`fileinfo`, `ctype`, `iconv`, `PDO`, `filter`, `hash`, `json`, `sodium`, and
`xml`:

```sh
php -m
php -r 'foreach (["gd","intl","pdo_mysql","openssl","curl","mbstring","fileinfo"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "$e missing\n"); exit(1); } }'
```

`composer check-platform-reqs --no-dev` checks the extensions declared by the
project; the explicit command above also checks the required native extensions.
The current local PHP CLI lacks `gd` and `intl`, so its platform check fails
for those two extensions. The server must provide both natively.

## 2. Environment variables

Copy `docs/ops/env.prod.example` to an uncommitted server-side `.env.local`, or
set the same variables in the Alwaysdata service environment. Never commit
actual credentials. If using a compiled environment, run `composer dump-env
prod` only after setting the production values.
Set `DEFAULT_URI` to the canonical HTTPS origin of the API; this is required
for URL generation from console commands and production cache warmup.

`DATABASE_URL`'s `serverVersion` **must match the database server**. Read the
server family and version using `SELECT VERSION()` in its SQL client, then use
the matching Doctrine value (for example, `mariadb-10.4.32` for MariaDB 10.4
or `8.0.32` for MySQL 8.0). `transito:ops:check --database-platform-only`
compares the configured family and major version with `SELECT VERSION()`
before the deployment script runs migrations. The example in
`env.prod.example` is not a substitute for checking the Alwaysdata database.

The callback example is
`https://ubu.alwaysdata.net/api/payments/pawapay/callback`; set
`PAWAPAY_CALLBACK_URL` to that exact value and register the identical string in
the PawaPay **sandbox** dashboard. The health endpoint example is
`https://ubu.alwaysdata.net/api/health`. Keep the callback host configurable
in the server environment; do not hard-code it in application code.

For `PAWAPAY_SIGNATURE_PRIVATE_KEY`, use a protected environment variable
containing the PEM with newline characters, or a quoted multi-line value
supported by the server's environment manager. Do not write it into a tracked
file. Keep the token and key material out of logs.

## 3. JWT keys

Create `$HOME/private/transito/jwt` outside `public/`, restrict it to the
service account, and generate the keypair on the server:

```sh
mkdir -p "$HOME/private/transito/jwt"
chmod 700 "$HOME/private/transito/jwt"
APP_ENV=prod php bin/console lexik:jwt:generate-keypair --env=prod
chmod 600 "$HOME/private/transito/jwt/private.pem" "$HOME/private/transito/jwt/public.pem"
```

Set `JWT_PRIVATE_KEY_PATH`, `JWT_PUBLIC_KEY_PATH`, and `JWT_PASSPHRASE` to
those server-only values. The configured paths must remain outside `public/`.

## 4. CORS

Set `CORS_ALLOW_ORIGIN` to an anchored regular expression containing only the
exact HTTPS origins of the admin dashboard, partner dashboard, and app web
origin. Do not use a wildcard in production.

## 5. Database

If the database has the old schema, take a `mysqldump` backup **before** any
schema action. Recreate an empty deployment database only after confirming the
backup is readable:

```sh
mkdir -p "$HOME/backups"
mysqldump --single-transaction --routines --triggers -u "$DB_USER" -p "$DB_NAME" \
  > "$HOME/backups/transito-before-baseline-$(date +%Y%m%d-%H%M%S).sql"
mysql -u "$DB_USER" -p -e "DROP DATABASE \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

Then apply the baseline `Version20261207212541`, followed by
`Version20261208090000`, `Version20261208110000`, and
`Version20261208120000`. The baseline is only for
an empty database. Never run its `down()`. Do not point the deployment at a
database containing legacy data and do not try to repair it by applying the
baseline. Replace the shell placeholders only on the server; do not put real
credentials in the runbook.

On disposable MariaDB 10.4.32, `serverVersion=8.0.32` was incorrect: schema
validation failed and `schema:update --dump-sql` proposed 41 statements. With
`serverVersion=mariadb-10.4.32`, after clearing the stale test cache, all four
migrations through `Version20261208120000` completed, `schema:validate` passed,
`schema:update --dump-sql` produced no statements, and
`doctrine:migrations:diff` reported “No changes detected in your mapping
information.” (Doctrine returns exit code 1 for an empty diff). The temporary
databases were removed. The initial post-migration discrepancy disappeared
after clearing the test cache, indicating stale cached metadata; no baseline
or migration was changed to conceal it. The deployment script checks the
database platform before migrations and validates the resulting schema; it
never executes `schema:update`.

## 6. Deploy after `git pull`

From the API project directory, set `APP_ENV=prod` and run:

```sh
APP_ENV=prod bash scripts/deploy.sh
```

The script installs with `--no-dev`, clears and warms the production cache,
checks the configured database platform before migrations, applies migrations
without dropping data, validates the schema, fixes `var/` permissions, then
runs `transito:ops:check`. Review its exit status before enabling traffic.

## 7. Callback worker

Use one of these two modes.

**Monitored service:** create an Alwaysdata monitored service that restarts on
exit. Use this exact command:

```sh
php $HOME/www/Transito-api/bin/console transito:pawapay:process-callbacks --time-limit=3600 --sleep=2 --env=prod --no-debug
```

**Scheduled fallback:** if no monitored service is available, run this command
every minute and configure Alwaysdata to skip a new execution while the previous
one is still running:

```sh
php $HOME/www/Transito-api/bin/console transito:pawapay:process-callbacks --time-limit=55 --sleep=2 --env=prod --no-debug
```

The worker exits successfully at its time or memory limit, when the queue is
empty, or when `var/pawapay-worker.stop` exists. It finishes the current event,
removes the stop file, and exits with code 0. It does not require `pcntl`.

## 8. Scheduled jobs

Configure Alwaysdata scheduled tasks at a one-minute minimum interval and
enable its "skip if the previous execution is still running" behavior. Use
`$HOME/transito/Transito-api` as the working directory. Run each of these
commands every minute:

```sh
cd "$HOME/transito/Transito-api" && php bin/console transito:bookings:expire-pending --env=prod --no-debug
cd "$HOME/transito/Transito-api" && php bin/console transito:momo:poll-payments --env=prod --no-debug
cd "$HOME/transito/Transito-api" && php bin/console transito:pawapay:reconcile --env=prod --no-debug
cd "$HOME/transito/Transito-api" && php bin/console transito:reschedules:expire-quotes --env=prod --no-debug
```

Run callback retention daily:

```sh
cd "$HOME/transito/Transito-api" && php bin/console transito:pawapay:purge-callbacks --days=30 --env=prod --no-debug
```

The commands use `JobReportRecorder`; `transito:ops:check` checks the latest execution
and reports overdue heartbeats. On a new installation, run each scheduled task
once before the first final readiness check so the heartbeat table is seeded.
Minute jobs and the worker have a five-minute silence threshold; the daily
callback purge uses a 26-hour threshold to match its schedule.

## 9. Rollback

Check out the previous tagged release and restore the matching pre-deploy
database dump. Do not run the baseline migration's `down()`. Keep the callback
event table and its data when rolling back application code unless a reviewed
database recovery procedure explicitly says otherwise.

## 10. Sandbox restriction

This public host must remain on PawaPay sandbox credentials and the sandbox
base URL. Do not enter real customer data or enable production payment
credentials in this deployment.

## Public routes reviewed

| Route | Methods | Reason for public access |
| --- | --- | --- |
| `/api/login_check`, `/api/auth/login`, `/api/auth/register`, `/api/auth/refresh`, `/api/auth/request-otp`, `/api/auth/verify-otp`, `/api/auth/complete-profile` | `POST` | Authentication, registration, and OTP onboarding |
| `/api/payments/pawapay/callback` | `POST` | Provider callback; signature verified before storage |
| `/api/health` | `GET` | Liveness/readiness only; returns no deployment details |
| `/api/faqs`, `/api/public/cities`, `/api/public/cities/{id}/image` | `GET` | Public site content |
| `/api/public/enrollment` | `POST` | Partner application submission |
| `/api/public/enrollment/status/{reference}` | `GET` | Application status lookup |
| `/api/public/enrollment/document-types`, `/api/public/enrollment/requirements` | `GET` | Application requirements |
| `/api/public/enrollment/{reference}/documents` | `POST` | Requires a 256-bit random token in `X-Enrollment-Upload-Token`, expires after 24 hours, is IP-rate-limited, and accepts only content-verified PDF/JPEG/PNG files |
| `/api/public/contact` | `POST` | Public contact form |
| `/api/public/payment-config`, `/api/public/site-config`, `/api/public/pages/{home\|agences\|contact\|confidentialite}` | `GET` | Public app/site configuration and pages |

New enrollment documents are stored under `var/private/application-documents`,
outside `public/`; there is no public read route. Only an authenticated
moderation administrator can download one through
`/api/admin/application-documents/{id}/file`. Before deployment, inspect the
legacy `public/uploads/applications` directory and the corresponding database
paths. If old files exist, back them up, move them to the private storage root,
update each `file_path` to its private relative path, verify administrator
downloads and that no public copy remains, then remove public copies only after
a reviewed backup. This documentation does not inspect or migrate those files.
`/api/docs` and `/api/contexts/*` are not public; they require `ROLE_ADMIN`.
No profiler or debug toolbar should be enabled with production `APP_DEBUG=0`.
Set PHP/application error logs to a directory outside `public/` (for example
`$HOME/logs/transito`) and enable Alwaysdata log rotation. Login is rate limited
by IP and normalized identifier; payment confirmation also has a per-user
limiter.

The proposed staging build files for the three front ends are
`Transito/src/environments/environment.staging.ts`,
`transito-admin-dashboard/src/environments/environment.staging.ts`, and
`transito-partner-dashboard/src/environments/environment.staging.ts`. They are
not created by this change; approval is required first.

## Composer security audit

The pre-update lock (`270eff6`) produced 64 advisory records. The severity
column below reflects Composer's advisory feed; `not supplied` means that
record had no severity value. The versions shown are the patched versions now
locked in `composer.lock`, not a recommendation to upgrade beyond current
constraints. A fresh `composer audit --locked` reports no advisories.

| Package | Advisories | Severity in feed | Patched lock version |
| --- | ---: | --- | --- |
| `grpc/grpc` | 1 | not supplied | 1.86.0 |
| `guzzlehttp/guzzle` | 6 | 1 high, 5 medium | 7.17.4 |
| `phpmailer/phpmailer` | 8 | not supplied | 7.5.0 |
| `symfony/config` | 1 | 1 low | 7.4.24 |
| `symfony/doctrine-bridge` | 1 | not supplied | 7.4.24 |
| `symfony/expression-language` | 2 | not supplied | 7.4.25 |
| `symfony/filesystem` | 1 | not supplied | 7.4.25 |
| `symfony/framework-bundle` | 4 | not supplied | 7.4.24 |
| `symfony/http-client` | 6 | 1 high, 1 low, 4 not supplied | 7.4.25 |
| `symfony/http-foundation` | 6 | 1 high, 5 not supplied | 7.4.25 |
| `symfony/http-kernel` | 2 | 1 low, 1 not supplied | 7.4.25 |
| `symfony/mailer` | 2 | not supplied | 7.4.24 |
| `symfony/mime` | 1 | 1 medium | 7.4.24 |
| `symfony/routing` | 3 | 1 medium, 2 not supplied | 7.4.24 |
| `symfony/security-core` | 1 | not supplied | 7.4.25 |
| `symfony/security-http` | 3 | 1 high, 1 low, 1 not supplied | 7.4.24 |
| `symfony/serializer` | 5 | 1 high, 1 medium, 3 not supplied | 7.4.25 |
| `symfony/validator` | 1 | 1 medium | 7.4.25 |
| `symfony/yaml` | 2 | 1 high, 1 not supplied | 7.4.25 |
| `twig/twig` | 8 | not supplied | 3.31.1 |

This is 6 high, 9 medium, 4 low, and 45 without severity metadata. The
updates stayed within the existing major-version constraints. The only newer
direct major reported by `composer outdated --direct` is API Platform 5.0.11
(current 4.4.11); it was not applied because the major transition may require
API/resource metadata and integration changes. No other direct major upgrade
was reported by that command.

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
`ctype`, `iconv`, `PDO`, `filter`, `hash`, `json`, `sodium`, and `xml`:

```sh
php -m
php -r 'foreach (["gd","intl","pdo_mysql","openssl","curl","mbstring"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "$e missing\n"); exit(1); } }'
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

Set `DATABASE_URL` with the server's MariaDB version in `serverVersion`.
`PAWAPAY_CALLBACK_URL` must be exactly
`https://<API-host>/api/payments/pawapay/callback`; register that identical
string in the PawaPay **sandbox** dashboard. Do not hard-code a real host in
the application.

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
`Version20261208090000` and `Version20261208110000`. The baseline is only for
an empty database. Never run its `down()`. Do not point the deployment at a
database containing legacy data and do not try to repair it by applying the
baseline. Replace the shell placeholders only on the server; do not put real
credentials in the runbook.

**Deployment is currently blocked by schema drift.** On the disposable MariaDB
verification database, all three migrations ran, but
`doctrine:schema:validate` reported that the database schema is not in sync.
`doctrine:schema:update --dump-sql` showed column-definition/default drift
across the baseline tables. `doctrine:migrations:diff` also failed with
`The metadata storage is not up to date` even after
`doctrine:migrations:sync-metadata-storage`. Do not deploy until the baseline
and migration metadata/schema differences are resolved and both validation
commands pass. The deploy script now runs schema validation and stops on this
condition; it never alters schema through `schema:update`.

## 6. Deploy after `git pull`

From the API project directory, set `APP_ENV=prod` and run:

```sh
APP_ENV=prod bash scripts/deploy.sh
```

The script installs with `--no-dev`, clears and warms the production cache,
applies migrations without dropping data, fixes `var/` ownership permissions,
then runs `ops:check`. Review its exit status before enabling traffic.

## 7. Callback worker

Create an Alwaysdata monitored service that restarts on exit. Use this exact
command from `$HOME/transito/Transito-api`:

```sh
php bin/console transito:pawapay:process-callbacks --sleep=2 --time-limit=3600 --memory-limit=128M --env=prod --no-debug
```

The worker processes the current event before honoring SIGTERM, then exits
successfully at its time or memory limit so the supervisor can restart it.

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

The commands use `JobReportRecorder`; `ops:check` checks the latest execution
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
| `/api/public/enrollment/{applicationId}/documents` | `POST` | Currently needed for onboarding, but numeric ID is not a sufficient capability |
| `/api/public/contact` | `POST` | Public contact form |
| `/api/public/payment-config`, `/api/public/site-config`, `/api/public/pages/{home\|agences\|contact\|confidentialite}` | `GET` | Public app/site configuration and pages |

The enrollment document-upload route should gain an unguessable, scoped
enrollment capability before real applicant documents are accepted.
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

# PawaPay sandbox

PawaPay is disabled by default. This integration is restricted in code to
`https://api.sandbox.pawapay.io`; a production host is rejected at service
construction. Payouts and provider refunds remain on their existing paths.

## Environment

Set these values in the process environment or an uncommitted `.env.local`:

| Variable | Value |
| --- | --- |
| `PAYMENT_GATEWAY` | `legacy` by default; `pawapay` selects PawaPay for new deposits |
| `PAWAPAY_BASE_URL` | `https://api.sandbox.pawapay.io` |
| `PAWAPAY_API_TOKEN` | Sandbox Merchant API token |
| `PAWAPAY_SIGNATURE_PRIVATE_KEY` | Optional PEM signing key; required if signed requests are enabled |
| `PAWAPAY_SIGNATURE_KEY_ID` | Key ID paired with the private key |
| `PAWAPAY_CALLBACK_URL` | Exact public HTTPS callback URL, including any query string |
| `PAWAPAY_REQUEST_TIMEOUT_SECONDS` | HTTP timeout; defaults to `10` |
| `PAWAPAY_SANDBOX_TEST` | Set to `1` only to opt in to a real sandbox deposit test |
| `PAWAPAY_SANDBOX_TEST_AMOUNT` | Optional integer XAF amount for the opt-in test; defaults to `1000` |

Never commit the token or private key, and do not log them. API logs avoid
including payer phone numbers.

## Dashboard configuration

In the PawaPay **sandbox** dashboard, enable Republic of the Congo deposits
for `MTN_MOMO_COG` and `AIRTEL_COG` in XAF. Register the value of
`PAWAPAY_CALLBACK_URL` exactly as configured in the application and enable
signed callbacks. If the account requires signed financial requests, configure
the application key ID and private key together. Confirm in Active Configuration
that deposits use XAF with no decimal places.

The customer first requests a provider prediction at
`POST /api/payments/pawapay/predict-provider`; this endpoint normalizes a
Congolese MSISDN to prefix `242`. The customer must choose or confirm the
provider; the prediction is not imposed as a default.

## Database and processing

Apply the additive migration `Version20261208090000` before deploying this
code. It adds a gateway marker to payment logs/intents and the durable callback
event table. The callback endpoint verifies the signature and stores the raw
event, then responds immediately. The worker confirms the deposit with the
Merchant API before settling it.

Symfony Messenger is not installed. The callback worker has two supported
operating modes:

1. Alwaysdata monitored service, relaunching after each bounded run:

   ```sh
   php $HOME/www/Transito-api/bin/console transito:pawapay:process-callbacks --time-limit=3600 --sleep=2 --env=prod --no-debug
   ```

2. If no monitored service is available, a scheduled task every minute:

   ```sh
   php $HOME/www/Transito-api/bin/console transito:pawapay:process-callbacks --time-limit=55 --sleep=2 --env=prod --no-debug
   ```

The worker checks `var/pawapay-worker.stop` before each event. Creating that
file requests a clean stop after the current event; the worker removes the file
before exiting with code 0. The command does not require `pcntl`.

The worker atomically claims an event before processing it. A second worker
cannot process the same event concurrently, and the payment settlement remains
idempotent. In the scheduled mode, configure the scheduler to skip a new run
when the previous execution is still active.

Schedule bounded reconciliation/expiry jobs with cron; examples are in
[`crontab.example`](./crontab.example). The Supervisor example is retained
for the monitored-service mode.

The real-provider PHPUnit test is skipped unless `PAWAPAY_SANDBOX_TEST=1`.
It uses the documented Congo sandbox test numbers (`242063456789` for MTN
and `242053456789` for Airtel) and can initiate actual sandbox deposits.

## Switching gateways

1. Keep `PAYMENT_GATEWAY=legacy` while validating sandbox token, key, dashboard
   callback, migration, and scheduled commands.
2. Set `PAYMENT_GATEWAY=pawapay` and restart the API process. New reservation
   deposits and report-adjustment deposits use PawaPay; already-created logs
   retain their own gateway marker for polling and reconciliation.
3. To roll back, set `PAYMENT_GATEWAY=legacy` and restart. Existing PawaPay
   deposits continue to be reconciled by `transito:pawapay:reconcile` until
   their 60-minute window ends. Do not remove the callback table or migration.

`UNKNOWN_ERROR`, network timeouts, and unavailable status checks remain pending;
only a confirmed `NOT_FOUND` response or a confirmed failed deposit is settled
as failed. Provider fees are not returned by the deposit callback/status
payloads, so this phase records no actual PawaPay collection fee; finance
reconciliation against PawaPay wallet statements is deferred to Phase 3c.

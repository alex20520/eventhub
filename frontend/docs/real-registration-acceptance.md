# Real registration acceptance

The dedicated acceptance uses a uniquely named Compose project and retained
isolated volumes. It runs the browser through Nginx, the Next.js same-origin BFF and
generated SDK, then through Symfony, PostgreSQL, the real email worker, and a
private Mailpit instance. It does not install the fixture catalog server and
does not use Playwright route fulfillment.

Use the project's Node 24 runtime for the host Playwright CLI and installed
Chromium. Next.js itself runs in the isolated Docker Node 24 service. From the
repository root, use the following command to validate Compose configuration offline:

```sh
bash scripts/run-registration-acceptance.sh --check
```

It does not prove a live registration. To run the full acceptance on a dedicated
Docker host or CI, explicitly select the lifecycle mode:

```sh
bash scripts/run-registration-acceptance.sh --isolated-docker
```

That mode creates and removes a Docker network and containers; do not use it on
the workstation affected by Cisco VPN reconnects. Project/network name overrides
are rejected so cleanup cannot target an existing stack. Normal Playwright uses
a loopback Node.js HTTP ingress fixture and needs no Docker lifecycle.

The runner binds ports `3300` (Nginx) and `38025` (Mailpit) only on `127.0.0.1`.
Override them with `REGISTRATION_FRONT_PORT` and `REGISTRATION_MAILPIT_PORT` when needed.
Next.js and Symfony have no host publications; `REGISTRATION_API_PORT` is no longer used.
A fresh server-only ingress secret is generated per run. Nginx uses the application's
header replacement rules and forwards the unchanged public Host; Origin remains an
independent check. Cleanup revokes the session through that same ingress.
The three sanitized Playwright phase reports, a sanitized aggregate, and the full
runner log are written below `var/acceptance/`; the reports contain only
synthetic IDs and test metadata. The authenticated Playwright storage state is
different: it is created with mode `0600` inside a temporary mode `0700`
directory, is never reported or logged, and is deleted by the runner on both
success and failure. Existing `registration-real-*storage.json` files are
ignored by Git but are not part of the transient run state.

The runner starts the real worker for the login-code phase, reads the code from
the isolated Mailpit REST message, then stops the worker before registration.
The browser must still show the server-confirmed free seat while the selected
confirmation jobs remain undelivered. After the exact captured request body and
`Idempotency-Key` are replayed through the same BFF/session, the runner checks
one group, one confirmed seat, two confirmation jobs, and one request key in
the isolated PostgreSQL database. It then resumes the worker and checks the
participant confirmation plus representative summary by recipient and created
group/seat IDs; replay does not add another Mailpit message. The final Mailpit
phase revokes the synthetic participant session through the real BFF before
the runner tears down the isolated services. EXIT cleanup repeats revocation
with the original cookie and checks HTTP 401 for that cookie before deleting
transient state, including when an earlier phase fails. Historical storage
snapshots are retained with mode `0600`; they are not sanitized evidence.

Evidence filenames share `registration-real-<run-id>` and end with `-auth.json`,
`-create.json`, `-mail.json`, and `.json` (aggregate). The custom phase reporter
keeps only test titles, statuses, and durations, excluding config, state, errors,
attachments and stdout. The separate `-state.json` contains synthetic participant
identifiers for mail assertions, never the captured request body, key, code or
cookie. The exact browser body and key remain only in memory for the replay.
The runner log is separate from this evidence. Do not publish old storage
snapshots or unrelated Mailpit messages.

Compose waits at most 120 seconds for service health; HTTP readiness probes are
also bounded to 120 seconds per service. PostgreSQL checks run both while
delivery is paused (`pending=2`) and after delivery (`sent=2`), asserting one
event group, one seat, two confirmation jobs, and one request key. The dedicated
config runs these specs separately from the fixture-backed projects. This runner
verifies the initial free registration and delivery.

## Checkout and keyboard acceptance

Run the following from `frontend/` against a test deployment with Mailpit, a
browser-accessible test payment gateway, and running email and payment workers.
Select an open free event with one available seat and an open paid event with
at least two. The run creates test identities and registrations, cancels one
group member and confirms one payment at the test gateway.

```sh
REAL_REGISTRATION_BASE_URL=http://eventhub.127.0.0.1.nip.io:8090 \
REAL_REGISTRATION_MAILPIT_URL=http://127.0.0.1:8025 \
REAL_FREE_EVENT_ID='your-free-event-id' REAL_PAID_EVENT_ID='your-paid-event-id' \
npx playwright test -c playwright.registration-real.config.ts registration-checkout-accessibility
```

## Participant cabinet after a group registration

Run from `frontend/` against the test ingress with a running email worker and
Mailpit. Choose a free event with two available seats and an open cancellation
window. The representative and colleague use separate browser sessions and
unique email addresses. The run leaves one confirmed seat for the representative.

```sh
REAL_REGISTRATION_BASE_URL=http://eventhub.127.0.0.1.nip.io:8090 \
REAL_REGISTRATION_MAILPIT_URL=http://127.0.0.1:8025 \
REAL_FREE_EVENT_ID='your-free-event-id' \
npx playwright test -c playwright.registration-real.config.ts cabinet-participant
```

## Cabinet payment and production ingress acceptance

Run the paid checkout test above and `cabinet-representative` with the same
real-registration config, Mailpit and a paid event with two available seats
and more than 24 hours before the start. In the first scenario the representative
returns to checkout with one seat removed before payment. In the second the
representative pays for both seats and cancels the colleague in the cabinet.
The final group read must show a single successful refund for that seat’s
share on the original payment and a confirmed seat for the payer.

From the repository root, `bash scripts/run-partial-group-payment-acceptance.sh --gateway-only`
runs the separate reconciliation cases against an isolated gateway. It exercises
delayed and repeated notifications and independent workers competing to apply
the same payments.

For `cabinet-production`, build with `NEXT_PUBLIC_FRONT_URL` set to the HTTPS
test ingress URL. Run the standalone server with its static assets behind the
project nginx ingress, connected to the Symfony API, database and email worker.
From `frontend/` run:

```sh
REAL_REGISTRATION_BASE_URL="$CABINET_HTTPS_URL" \
REAL_REGISTRATION_MAILPIT_URL=http://127.0.0.1:8025 \
REAL_CABINET_API_CONTAINER=eventhub-doubles-api-1 \
npx playwright test -c playwright.registration-real.config.ts cabinet-production
```

For a local test certificate, set `REAL_CABINET_TEST_CERT_SPKI` to its base64
SHA-256 public-key fingerprint. The scenario imports three versions of a unique
event through Symfony, using a fixture for the Bitrix export. It checks the
participant-facing result in both locales. Editing and publishing inside the
Bitrix admin UI are outside this run.

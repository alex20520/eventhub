# Registration Core Verification

Date: 2026-11-25. Scope: `add-registration-core`, tasks 3.1-3.3.

## Review Findings

1. **Blocking, fixed:** `backend/src/Registration/CreateRegistration.php` checked
   duplicate participant emails inside `apply()`, after event availability and
   replay lookup. A malformed participant list could therefore return 409
   (`no_seats`, closed/not-open registration, capacity conflict or replay
   conflict), or 404, instead of the specified 422 `duplicate_participant`.
   Normalized duplicate detection now runs in `create()` before starting the
   transaction or looking up the event/key (lines 40-45). HTTP authentication and
   throttling still precede it.
2. **Suggestion, fixed as a separate formatting step:**
   `backend/src/Notification/DeliverEmail.php` had an incorrectly indented
   `login_code` branch. Only indentation was corrected after the email tests
   passed. The final full suite also passed after this step.
3. **Non-blocking contract warnings:** Redocly reports five missing operation
   descriptions on existing event/identity operations, a duplicate null alternative
   in `EventView.venue`, and an unused `CreateRegistrationInputDTO` component.
   The unused input component is associated with this change, not a legacy
   warning. Export, schema assertions and generated-client checks pass; these
   warnings are not represented as errors or as fixed.

The review inspected the new registration entities, migrations, repositories,
use case, result snapshots, DTOs, operation documentation, exception/request
listeners and limiter; the changed event import/read paths; email queue/delivery;
Identity normalization/authentication boundary; Doctrine/Security/framework
configuration; Nginx forwarding headers and Compose proxy addressing.

Compared against `backend/AGENTS.md`, `backend/ARCHITECTURE.md`,
`backend/AUTHENTICATION.md` and adjacent modules. Checked shared connection and
event-row lock, transaction/flush ownership, preliminary expiry rollback,
cross-event key conflicts, immutable replay, second-precision acceptance time,
single-snapshot reads, author/email access, SMTP outside registration transactions,
proxy trust and authentication/throttling before payload resolution. No further
blocking defect was identified in this review.

## TDD Evidence

KIMI wrote only `DuplicateParticipantPriorityApiTest.php` in a fresh isolated
directory. Codex reviewed it before integration. An invalid fixture table name
was returned to KIMI for correction (`registration_request_key`); Codex did not
rewrite its assertions or weaken its expectations. The integrated test's SHA-256
matches KIMI's corrected file.

- Red: 10 cases, 7 failures. Closed/full/not-open/conflicted events returned 409,
  a missing event returned 404, and an already-used key returned 409.
- Minimal implementation: move the existing normalized duplicate check before
  event/replay checks, without changing other registration rules.
- Green: 10 cases, 98 assertions.
- Cases include zero capacity, unpublished event, future opening, started event,
  capacity conflict, missing event, and conflicting replay key. Controls preserve
  409 for unique emails without seats, 401 for a guest and 429 after throttling.
  Each rejection verifies unchanged group, seat, replay-key and email-job counts.

## Commands and Results

The isolated stand uses `docker-compose.test.yml` and a temporary override
`/tmp/eventhub-registration-user.yml` containing only `services.api.user:
"1000:1000"`. This avoids root-owned generated files and the full stand's local
network conflict. The test stand's database already had both new migrations.

```bash
make api-check APP_COMPOSE='docker compose -f docker-compose.test.yml -f /tmp/eventhub-registration-user.yml'
docker compose -f docker-compose.test.yml -f /tmp/eventhub-registration-user.yml run --rm --no-deps api php bin/phpunit tests/Registration/DuplicateParticipantPriorityApiTest.php
docker compose -f docker-compose.test.yml -f /tmp/eventhub-registration-user.yml run --rm --no-deps api php bin/phpunit tests/Registration/RegistrationEmailTest.php
docker compose -f docker-compose.test.yml -f /tmp/eventhub-registration-user.yml run --rm --no-deps api sh -c 'find src tests migrations config -name "*.php" -print0 | xargs -0 -n1 php -l && php bin/console lint:container && php bin/console lint:yaml config/ && php bin/console doctrine:schema:validate'
```

Results before the follow-up fixes below:

| Check | Result |
| --- | --- |
| Backend full PHPUnit, including concurrency and real HTTP schema checks | 171 tests, 1936 assertions passed |
| New duplicate-priority HTTP regression | 10 tests, 98 assertions passed |
| Registration email tests before formatting-only change | 2 tests, 29 assertions passed |
| Syntax checks across src/tests/migrations/config | Passed |
| Container lint | Passed |
| YAML lint | 15 files passed |
| Doctrine mapping and schema synchronization | Passed |
| OpenAPI export reproducibility | Passed |
| OpenAPI lint | Passed with the 7 warnings above |
| SDK regeneration reproducibility and TypeScript compilation | Passed |
| API package Vitest | 14 files, 63 tests passed |
| Scoped diff whitespace check | Passed |
| php-cs-fixer `@Symfony` dry run | Not run: executable is not installed |

The repository-wide `git diff --check` reports existing Markdown trailing spaces
in the user's `AGENTS.md`. That file was not changed. The scoped check of backend,
frontend, infrastructure, Compose files and this change passes.

## Rollout and Rollback Rehearsal

Operational procedure: Deploy and Roll Back Registration.

Rehearsed on the isolated PostgreSQL/Mailpit stand:

1. Confirmed the stand's email-worker was stopped and no old email consumer was
   running. Created a fresh acceptance event, two confirmed seats and three
   durable jobs. Replaying the creation did not create extra jobs.
2. `pending` verified all jobs were pending, attempt count was zero, original
   payloads were unchanged and both seats remained confirmed.
3. Ran the actual previous API code from Git HEAD
   `f9691de291b28259187d3e2c9e49d7c6f6ec654b` in temporary container
   `eventhub-registration-rollback` on the test network. No previous worker ran.
   `legacy-api` verified `/ready` and the event endpoint returned 200 using the
   expanded schema, with pending payloads and confirmed seats preserved.
4. Ran the compatible worker in three separate `app:email:work --once`
   processes using `MAILER_DSN=smtp://mailpit:1025`. `sent` verified all three
   jobs and Mailpit recipients, local date/time `2030-05-04 22:30`, explicit
   `Asia/Vladivostok` and `+10:00`. The seats stayed confirmed.
5. Stopped the temporary previous API and explicitly cleaned only the new
   acceptance fixture's rows/state. Database volumes and unrelated data remain.

The previous API used the current installed vendor directory as a read-only
dependency superset, not a separately built historical production image.
The rehearsal establishes code/schema and pending-queue compatibility on this
stand; production release images still require the release smoke checks.

The earlier SMTP-outage rehearsal also passed `failed-attempt`, `wait-retry`
without timestamp edits, and `sent`; the final rehearsal above independently
checked the paused-consumption rollback path.

The full load profile and end-to-end Next.js adapter are deliberately outside
this change and remain release/checkout verification work.

## Follow-Up Fixes

The subsequent review found three additional defects:

- An accepted idempotency key reused against an unknown event returned 404
  before comparing the request hash. Replay lookup now precedes the missing-event
  rejection, while keeping the existing event-lock order. The new HTTP regression
  passed: 1 test, 30 assertions.
- Multiplication of a valid integer unit price by the group size could overflow
  into a float. Creation now rejects an unrepresentable group total with 422
  before writing rows. Boundary and rollback regressions passed: 5 tests,
  179 assertions.
- Limiter factories had no lock factory, allowing concurrent consumers to accept
  the same last token. Symfony Lock was installed through Flex, both limiters
  explicitly use `lock.factory`, and flock files live in the shared checkout's
  `var/lock`, not container-local `/tmp`. This is a single-host shared-filesystem
  arrangement, not a multi-host lock solution. The two-process last-token
  regressions passed: 2 tests, 24 assertions.

KIMI wrote the new tests. Their harness/fixture corrections were reviewed before
acceptance; the accepted tests reproduced the defects before implementation.
At that stage these focused results did not replace a full backend/contract/SDK
run, and tasks 3.1 and 3.2 remained open. The final run below includes them.

## Five Review Corrections

The next independent review identified five defects. Each behavioral regression
was written by KIMI in a fresh context in an isolated directory. Codex reviewed
the actual test files and ran `git apply --check` before integration. The shared
manager test initially seeded its user before the outer transaction; KIMI moved
the transaction before fixture creation before acceptance. Accepted tests were
not changed during implementation.

| Finding | Correction | Red result | Focused green result |
| --- | --- | --- | --- |
| HTML5 email validation accepted addresses rejected by Identity and SMTP | DTO Validator callback uses `filter_var(trim(email), FILTER_VALIDATE_EMAIL)`, matching Identity without another class | Three malformed dot-atom emails incorrectly returned 201 | 4 tests, 34 assertions |
| A failed flush recovered only a private EntityManager | Doctrine `ManagerRegistry::resetManager()` resets the shared lazy manager in place, preserving references held by the ledger and other ORM clients | Previously captured shared manager remained closed after rollback | 1 test, 14 assertions |
| int64 money was rounded or rejected by the JavaScript client | OutputDTOs emit safe integers through 9007199254740991 and exact decimal strings above it; domain, database and replay snapshots retain int64 | Four HTTP boundary cases returned numbers instead of strings; three SDK cases rejected strings | 7 HTTP tests, 151 assertions; 13 SDK tests |
| Committed OpenAPI did not match operation metadata | Regenerated canonical export and SDK with `make api-gen` | `app:openapi:export --check` reported a stale contract | Export check and full regeneration check passed |
| Numeric-key JSON objects were accepted as participant arrays | `MapRequestPayload` configures `JsonDecode::ASSOCIATIVE = false`; Serializer preserves object/array distinctions and reports type errors | Three HTTP cases accepted objects as arrays | 5 tests, 58 assertions |

New regression files:

- `backend/tests/Registration/ParticipantEmailValidationApiTest.php`
- `backend/tests/Registration/SharedEntityManagerRecoveryTest.php`
- `backend/tests/Registration/RegistrationMoneyWireApiTest.php`
- `backend/tests/Registration/ParticipantsJsonShapeApiTest.php`
- `frontend/packages/api/registration-money.unit.test.ts`

Email rejections verify no group, seat, key, history or email writes; a valid
mixed-case, whitespace-padded address still confirms and queues mail. The ORM
test captures both manager references before failure, checks rollback, persists
and flushes a new Venue through the original shared reference, reads through
the registry reference, and creates another registration without a kernel reboot.
Money tests cover safe-integer boundaries, PHP_INT_MAX, mixed seat/group
representations, exact database prices and byte-identical idempotent replay.
JSON-shape tests send raw objects with one and two numeric keys, retain real-array
acceptance, and verify the 401/429 priority and absence of writes.

The money wire representation is documented in design/spec; the accepted int64
domain was not narrowed. Ordinary existing numeric responses are unchanged.

A fresh same-model reviewer independently rechecked exactly these five fixes
against the installed framework/Doctrine sources, tests, exported contract and
the change's design/spec. No remaining blocking findings were reported. The
reviewer did not execute tests; the execution results below were verified by
the integrating Codex agent.

## Final Regression

After all five corrections, on 2026-11-25:

| Check | Result |
| --- | --- |
| `make api-gen` with the test Compose override | Passed; no manual generated-file edits |
| `make api-check` with the same override | Passed end to end |
| Full backend PHPUnit | 196 tests, 2426 assertions passed |
| API package Vitest | 15 files, 76 tests passed |
| OpenAPI export check, Redocly lint, SDK regeneration check and TypeScript | Passed; the same 7 non-blocking warnings remain |
| PHP syntax across src/tests/migrations/config | Passed |
| `lint:container` and `lint:yaml config/` | Passed; 16 YAML files |
| `doctrine:mapping:info` and `doctrine:schema:validate` | 11 mapped entities; mapping valid and schema in sync |
| Delivery lifecycle unit tests with fake Docker | 7 tests passed |
| Shell syntax and scoped diff whitespace check | Passed |
| php-cs-fixer dry run | Not run: executable is not installed |

The final commands use the existing `eventhub-ecr-test` network and database;
the regression run did not stop any service, create new Compose networks or
start the previously stopped import worker. Temporary command containers were
removed. The real outage rehearsal was not repeated, and no claim is made that
the reported Cisco restart has been diagnosed or fixed.

## Outage Test Lifecycle

The delivery acceptance script previously reused an existing project and its
exit handler restarted workers. An already-existing import worker in project
`eventhub-delivery-tdd` was found restarting while its PostgreSQL service was
stopped. Only that worker was stopped; the project's volumes were not removed.
No causal link to the reported Cisco restart has been established.

`scripts/check-event-delivery.sh` now owns a fresh project/network on every run,
bootstraps it through `scripts/run-change-tests.sh`, and registers teardown
before the first startup command. Its EXIT handler runs Compose down with the
reconcile profile, volumes and orphans included. SIGINT/SIGTERM exit through
that handler; a failed teardown preserves an existing failure code and makes an
otherwise successful run fail. The test Compose workers use `on-failure:3`.
Production restart policies are unchanged.

KIMI wrote `scripts/tests/test_delivery_lifecycle.py`. Codex independently
reviewed it and ran it before implementation: 7 tests, 8 failures and 1 error
(restart-policy subtests included). After the implementation, all 7 tests
passed without changing the accepted tests. The subprocess tests use temporary
repository copies and fake Docker commands, covering initial startup failure,
bootstrap failure, isolated identities, SIGTERM, cleanup failures and retained
outage/recovery commands. PyYAML was available for the restart-policy check.

Additional checks passed:

```bash
python3 -m unittest discover -s scripts/tests -p 'test_*.py'
bash -n scripts/check-event-delivery.sh scripts/run-change-tests.sh
docker compose -f docker-compose.test.yml --profile delivery --profile reconcile --profile registration config --format json
git diff --check -- scripts docker-compose.test.yml
```

The revised full delivery rehearsal has not been run against real containers.
No new Docker networks were created for these lifecycle tests while the Cisco
restart report remains unexplained. EXIT traps cannot handle SIGKILL or force
a failed/unreachable Docker daemon to remove resources.

## Follow-up Review

Both findings were reproduced with regression tests written by KIMI before
the implementation changes:

- `DeliverEmailTest` checks that a registration confirmation has exactly one
  recipient and that its address matches the queue record, for both an ordinary
  address and a quoted local part. Before the fix, Symfony parsed the latter
  as a formatted mailbox and selected a different recipient. The worker now
  passes an explicit MIME address for all templates.
- `RegistrationMigrationTest` runs the Doctrine command from the previous
  release schema. It checks that dry-run prints both registration migrations
  without creating their tables or recording their versions, and then applies
  the same migrations normally. Before the fix, dry-run queried the missing
  replay-key table. The data check is now queued with the migration SQL.

The full backend PHPUnit suite passed: 199 tests, 2444 assertions. A separate
PostgreSQL check confirmed that a real upgrade with a draft replay key fails
with the intended diagnostic and leaves the key and schema unchanged. Both
migration checks used isolated schemas rolled back at the end. PHP syntax,
`lint:container`, `doctrine:schema:validate` and scoped whitespace checks passed.
No service was stopped or restarted; the real SMTP outage rehearsal was not rerun.

## Registration Core Review Fixes

Codex wrote and ran the regressions without KIMI. Before the fixes, a NUL in
an event ID returned 201 instead of 422, email jobs could pair the old title
with the new start time after an import, and a rejected application tried to
write expired holds. The SDK regressions reproduced loss of error details,
rejection of additive availability fields, stripping of unknown input fields,
and rejection of a whitespace-padded email. A separate fixture reproduced
loss of an error when the server reported an email with a quoted local part.

The cross-event idempotency test now blocks both inserts after their reads and
checks that the losing application leaves no seats, group or email jobs.
The concurrent limiter tests still admit only one request for the final token
with PostgreSQL advisory locks instead of per-bucket lock files.

After the fixes: 202 backend tests (2469 assertions), 84 SDK tests, and 7
lifecycle tests using fake Docker commands passed. PHP syntax, Symfony
container and YAML, Doctrine mapping and schema, OpenAPI export parity,
TypeScript, SDK regeneration, and strict OpenSpec validation passed. Redocly
reports the existing seven warnings.

The rollout guide now covers event projection writers during deployment and
rollback. Real mixed-version rollout, Nginx ingress, and SMTP outage/recovery
were not rehearsed in this pass. No running services or Docker networks
were stopped or restarted.

## Independent Review Corrections

The new backend regression reproduced a title-only import clearing the capacity
conflict after two paid holds expired. The conflict now survives an unchanged
capacity and clears when a later source version changes capacity sufficiently.
The new SDK cases reproduced acceptance of a NUL in either field and rejection
of a quoted local part accepted by the API. The canonical OpenAPI export now
preserves the anchored patterns; the generated request validator accepts the
quoted address with outer spaces while still rejecting the tested malformed
addresses. Server-side email validation remains authoritative.

After these corrections, 203 backend tests (2490 assertions) and 89 SDK tests
passed. PHP syntax, Doctrine mapping and schema validation, OpenAPI export
parity, TypeScript and SDK regeneration passed. No services were restarted.

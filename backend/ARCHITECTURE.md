# EventHub architecture

EventHub is a demo modular monolith: one Symfony JSON API and one PostgreSQL
database. Use Doctrine ORM for entity persistence and Doctrine Migrations for
schema changes. Keep DBAL for queries that need explicit SQL and infrastructure probes. Organize
features as namespaces under `App\`, with thin controllers and commands calling
use-case services. Keep SQL in repositories. Add folders as features need them.

| Namespace | Responsibility |
| --- | --- |
| `App\Event` | Bitrix projections: `Event`, `EventTranslation`, `Speaker`, `Venue`, `EventSpeaker`. Keep `ContentChange` with the Bitrix integration. |
| `App\Identity` | `User`, roles, email verification, session, and `OrganizerAssignment` imported from Bitrix. |
| `App\Registration` | `RegistrationGroup` and individual `Registration` records. An active paid reservation is a registration with an expiry time. |
| `App\Payment` | `Payment`, its per-registration amount breakdown, `Refund`, and `PaymentWebhook`. |
| `App\Notification` | Durable email delivery and retries via `EmailDelivery`. |
| `App\Management` | Staff lists, history and CSV. Delegate registration changes to the same use cases used by participants. |

The target Bitrix projection extends the existing event_content table (Event). EventTranslation, Speaker, Venue and EventSpeaker map to four additional tables. Event and shared-object versions are scoped to their respective source IDs. The physical schema and compatibility rollout are specified in [extend-bitrix-event-content](../openspec/changes/archive/2026-11-22-extend-bitrix-event-content/design.md).

The current event slice follows these boundaries:

- `EventController` calls `App\Event\GetEvent`; HTTP status selection and JSON
  serialization stay in the controller. `App\Event\DTO\Output` contains public response
  DTOs and their OpenAPI metadata, including mapping the event projection to JSON fields.
- `App\Event\Documentation` contains operation documentation as custom OpenAPI
  attributes. Controllers attach one attribute such as `#[GetEventDocumentation]`
  beside `#[Route]`; parameters, responses and security metadata live in that attribute.
  Model schemas remain on DTOs, and Nelmio exports the same combined contract.
- `App\Event\Entity\Event` is the ORM entity mapped to the existing `event_content`
  table. `App\Event\EventContent` is its immutable content snapshot, shared with
  the use cases and Bitrix adapter; it has no ORM, HTTP or OpenAPI dependencies.
- `SyncEventsCommand` calls `App\Event\SyncEvents` and reports the result or failure.
  The service fetches and validates the complete batch before opening its write transaction.
- `App\Event\Integration\Bitrix` owns the external HTTP request and source-format
  validation. `App\Event\Repository\EventRepository` uses ORM to load and persist
  entities, taking a pessimistic write lock before updating an existing event.
  `SyncEvents` owns the transaction and flush boundary; repositories never flush.
  A failed write rolls back the complete batch and resets the closed EntityManager.
  A concurrent first insert retries the complete batch once after a primary-key conflict.
- `/ready` delegates to `App\Health\CheckReadiness`; the database probe lives in
  `DatabaseHealthRepository`, outside the HTTP controller.

Group public HTTP DTOs inside their feature module under `DTO\Input` and
`DTO\Output`. Use the suffixes `InputDTO` and `OutputDTO` in class names, such as
`EventOutputDTO`, `EventResponseOutputDTO` and `EventNotFoundOutputDTO`.
Create input DTOs when request bodies or query data need them; do not add empty
folders ahead of implemented operations. Integration payloads stay with their
integration, and internal projections such as `EventContent` stay outside HTTP DTOs.
Explicit Nelmio model names keep public OpenAPI and SDK names stable across PHP renames.

Keep ORM mappings in each module's `Entity` namespace and register them in Doctrine
configuration. Public APIs serialize OutputDTOs, not ORM entities or their associations.
Schema changes require a reviewed migration generated with `make:migration`, followed
by `doctrine:migrations:migrate`. Never use `doctrine:schema:update` to change a database.
The ORM adoption maps the existing schema and requires no additional migration.

Tests use PHPUnit, `WebTestCase` for HTTP and `KernelTestCase` with PostgreSQL for
use cases, transactions and concurrency. `App\Tests\Contract\ApiAssertions` uses
the dev-only `opis/json-schema` package to check JSON Schema fragments from the
committed OpenAPI document. HTTP status and media type use ordinary PHPUnit
assertions. Keep existing input-validation tests. Add special response formats
and headers with the endpoints that use them; do not maintain a separate
compatibility schema, synthetic responses or unused assertion helpers. Do not
implement a custom JSON Schema engine or describe Opis as a full OpenAPI 3.2 validator.
Use readable `#[TestDox]` descriptions and named data sets for scenario reports.

Enforce capacity and active email uniqueness in a short PostgreSQL transaction.
Registration changes and imports affecting availability lock the same event row
with `SELECT ... FOR UPDATE`. Process a successful payment webhook atomically with
its payment and registration updates and follow-up tasks. Gateway and SMTP calls
run outside these transactions. Check access to records and events in Symfony.
Cover the last-seat race with a PostgreSQL integration test.

See the [domain model](../planning/EventHub%20—%20модель%20предметной%20области.md)
and the [current analysis](../planning/EventHub%20—%20разбор%20перед%20реализацией.md)
for business rules and decisions awaiting customer confirmation.

See [authentication and access rules](AUTHENTICATION.md) for the email code flow,
session handling and permissions.


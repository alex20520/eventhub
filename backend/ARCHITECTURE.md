# EventHub architecture

EventHub is a demo modular monolith: one Symfony JSON API and one PostgreSQL
database. Use the existing Doctrine DBAL and Doctrine Migrations. Organize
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


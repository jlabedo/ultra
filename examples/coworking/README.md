# Coworking example: DecisionHandler stress test

The same booking domain is implemented four times against one Postgres database, and a single scenario suite runs against every implementation:

| Flavor | Code | Persistence |
|---|---|---|
| Event sourced | `src/Booking/EventSourced` | `#[DecisionHandler]` + `DecisionAspect`, Postgres event store and a stored email claim |
| State store | `src/Booking/StateStore` | `#[DecisionHandler]` + `DecisionAspect`, normalized tables and compiled query guards |
| State store direct | `src/Booking/StateStoreDirect` | Plain service, `StateStore`, compiled query guards and SQL expectations |
| Classic | `src/Booking/Classic` | Doctrine ORM entities, repository queries, pessimistic locks |

`src/Booking/Domain` holds the pure rules (`BookingPolicy`, `Slot`) shared by all four, so the flavors only differ in how state is loaded, checked and saved.

## Storage and query guards

The [StateStore schema](src/Booking/StateStore/Persistence/BookingSchema.php) and
[direct StateStore schema](src/Booking/StateStoreDirect/Persistence/BookingSchema.php) drive both
MappedTable compilation and PostgreSQL DDL. The test reset recreates their tables in one
transaction, including the booking indexes and the foreign keys checked at commit by default.

The decision-based StateStore variant also queries bookings directly for usage and availability. It stores no
room-day schedules or company-month charges. `BookingState::charged` distinguishes refunded bookings from late
cancellations. `EmailClaimState` remains the uniqueness anchor for member registration.

`BookRoom` and `BookWeekly` use `BookingPlanner` to validate the complete request before returning any effects.
The planner observes booking identifiers, verifies all slots, and checks total requested minutes per month through
the guarded repository. `DecisionAspect` still loads and expects declared room, member and company
states, resolves dependent company identities, and saves the returned bookings. Weekly booking is now one
`SelfHandler` decision, with no intermediate dispatch or flush. Rescheduling returns one moved booking; cancelling
and bulk closure return only cancelled bookings. All affected writers automatically acquire their query guards.
Decisions perform reads through injected dependencies; they no longer operate solely on preloaded state values.

The direct variant uses four normalized tables (company, member, room, booking), like Doctrine. It has no schedule
or usage copies to maintain. `BookingService` calls `UnitOfWork::run()` explicitly, without the mediator,
`SelfHandler` or `DecisionHandler`. The unit of work prepares the decision outside a transaction and flushes once in one
transaction: acquire the query guards, replay the SQL expectations, then check and write the row plans.
`MappedTableUnitOfWork` owns guard requests. `PostgresMappedTableAdapter` acquires the locks and applies the row
plans on the connection used by the repository queries. `MappedRowSet` buffers row changes and optimistic expectations.
The repository's constructor declares company-usage and room-booking dependencies with MappedTable’s `#[DefineQueryGuard]`.
Queries register shared guards through `QueryGuard::observe()`; affected writes automatically register exclusive
guards, including cancellations and both rooms of a move. The service requests no manual locks. Company plan
changes rely on optimistic row expectations. No `SERIALIZABLE` isolation or pessimistic row locks are used during
the decision. See the [query guard contract](../../docs/stored-state/query-guards.md) for its supported scope and responsibilities.

The service reads through `StateStore::observe()`, which registers optimistic state or absence expectations
automatically. Like Doctrine, the service uses typed `company()` and `booking()` helpers for required loads and
checks duplicate identifiers directly in each creation operation. Bulk closure also observes the bookings hydrated
by the repository.

Manual queries observe committed rows before the write plan. `BookingRepository` registers their results with
`QueryGuard::observe()`, which rejects a read if local writes affect the same declared guard and scope. Weekly
series validate every occurrence, read existing usage once per month and check the total requested minutes before
saving any booking. The repository keeps no pending-write overlay; StateStore owns all writes and cleanup.
No intermediate flush is needed. Duplicate
emails also have a database unique constraint, as in the Doctrine variant. Foreign keys are deferred to commit so
new related states can be saved in one flush regardless of table order.

## Email claims

The event-sourced [registration](src/Booking/EventSourced/Write/RegisterMember.php) combines member and
company history with one stored claim per normalized address in `cw_es_member_emails`. This table is
independent of the StateStore variant. The same transaction appends the membership and inserts its claim.
A [competing claim](tests/ConcurrentDecisionsTest.php) rolls back the losing event. The email lives only
in the current claim for this variant, outside the event payload and domain identifiers.

[Releasing a claim](tests/EventSourcedBookingTest.php) allows another member to register with that address.
Membership history survives. The claims table is authoritative and must be restored separately.
Use [personal data references](../../docs/personal-data/README.md) when historical versions are needed.

## Domain

Companies buy a monthly pool of meeting-room minutes shared by their members.

A `Slot` holds two [`Instant` values](../../docs/time/README.md) and excludes its end. Its length is a
`Duration`. The booking calendar uses UTC for the room day (`PlainDate`), opening hours (`PlainTime`) and
monthly quotas. `Slot::of()` reads a date and time without an offset as UTC. An explicit offset identifies
the instant, so `2026-10-01T00:00:00+12:00` and `2026-09-30 12:00` both count towards September.

- A member's email is unique, ignoring case.
- A room cannot have two bookings overlapping in time; slots follow a 30-minute grid, opening hours and a maximum length.
- The company pool for the month of the booking cannot be exceeded.
- Cancelling at least 24 hours before the start refunds the minutes; later cancellations free the room but stay charged.
- A booking can be rescheduled to another room, day or month until 24 hours before it starts.
- A weekly series is booked all-or-nothing.
- Operators can close a room for a day: every booking that day is cancelled and refunded.

These rules were picked because their consistency boundaries are not a fixed set of entities known from the command:
the quota boundary depends on the member's company, a series touches a runtime number of room-days, and a reschedule touches two room-days and possibly two company-months.

## Running

From the repository root, use a disposable PostgreSQL database. Check `DATABASE_URL`
before running the suite. The [schema reset](src/Infrastructure/CoworkingSchema.php)
drops tables with `CASCADE`.

```bash
docker compose up -d   # from the repository root
cd examples/coworking
composer install
vendor/bin/phpunit
```

The tests recreate the example tables. For a retained Doctrine schema with UTC timestamps stored without
a timezone, apply [the booking migration](src/Infrastructure/migrate-utc-bookings.sql) once. The two
State Store variants already use `TIMESTAMPTZ`. The event payloads keep their `start` and `end` fields.

Check the shared booking scenarios across all four implementations. The default
[PHPUnit selection](phpunit.xml.dist) excludes exploratory cases in the `finding` group.

See [FINDINGS.md](FINDINGS.md) for the design review.

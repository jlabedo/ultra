# Personal data

Keep an erasable value outside the journal. An event contains a typed [reference](../../GLOSSARY.md)
to the version captured at that instant. An authorized reader can resolve it later.
State reconstruction and projection replay can use the event without any personal data reads.
See the [design decision](../adr/0007-personal-data-references.md).

## Choose what to record

| Need | Example | Model |
| --- | --- | --- |
| A durable fact | A student enrolled | Ordinary event with opaque identifiers |
| Historical values until erasure | The name at enrollment | One reference per version, subject and category |
| Only the current value | The current email claim must be unique | A deletable [stored state](../stored-state/README.md#deletion) |
| A business rule after erasure | The course has three seats left | Fold facts that survive erasure |

Use a stable opaque ID within an explicit scope. Include the tenant in that scope when IDs are local.
Every `record()` captures one document under the subject and a required category. An event can carry
several references, including references for different people. A correction produces a new reference.
Group fields with the same lifetime and choose stable category names across event types and streams.

## Erase an address and keep postal statistics

The [directory example](../../examples/personal-data/directory.php) records two references on one move.
Keep the postal code in only one document. Use a string to preserve leading zeroes.

```php
$customer = new Subject('customer', $customerId);
$address = $data->record($customer, 'address', ['street' => 'New Street']);
$geography = $data->record($customer, 'geography', ['postalCode' => '01234']);
```

In a later unit of work, call `$data->erase($customer, 'address')`. All previous and buffered
addresses resolve to `null`. The directory can still count current customers by postal code, even
after a full replay. The code remains linked to the customer. A later `$data->erase($customer)`
also removes that customer's contribution to counts computed from those references. An independent
aggregate that must survive this step needs its own retention and reconstruction strategy.

Erasing a category permanently closes it for this subject, even if it has no records yet. Other
categories remain writable. Erasing the subject closes every category, including future ones.
Both operations are idempotent. Use opaque subject IDs and a small set of non-personal category
names. Names are case-sensitive, start with an ASCII letter and may continue with letters, digits,
underscores, periods and hyphens. A renamed category is a different category. Migrate its existing
records and closure markers together. Use stored state for a current value that can be removed
and reintroduced. There is no field-level rewrite of a historical document.

## Write and read

The [Faculty decision](../../examples/faculty/src/Faculty/Write/EnrollStudentInFacultyCommand.php)
records the name after validation. The [event](../../examples/faculty/src/Faculty/Event/StudentEnrolledInFaculty.php)
declares `public Reference $identity`. Mapper uses its existing `#[AsValue]` support to carry only the
reference ID in both the event payload and a mapped async message.

```php
use Ultra\PersonalData\Subject;

// Inside an application unit of work
$student = new Subject('student', $studentId);
$identity = $data->record($student, 'identity', ['firstName' => 'Ada', 'lastName' => 'Lovelace']);
return [new StudentEnrolledInFaculty($facultyId, $studentId, $identity)];
```

[PersonalData](../../src/PersonalData/Runtime/PersonalData.php) captures a JSON document immediately.
Use arrays of UTF-8 strings, finite numbers, booleans, nulls and nested arrays. Normalize domain objects
before recording them. The application owns the document shape and its evolution. For low-level
`Event` payloads write `$identity->id` and construct `new Reference($id)` when reading.

```php
$name = $data->resolve($event->identity);
$names = $data->resolveMany(['author' => $author, 'reviewer' => $reviewer]);
$work->run(fn() => $data->erase($student));
```

- A present document returns an array, including an empty array or fields with null values.
- An erased reference returns `null`. An unknown ID throws `UnexpectedValueException`.
  Malformed documents and storage failures propagate. An old checkpoint cannot restore erased values.
- `resolveMany()` preserves input keys and order. Duplicate references share one lookup and decoding.
  A nonempty set of persisted references costs one PostgreSQL query. Pending values are visible immediately.
  The module keeps no cache of previously read values. Bound memory by resolving one display page at a time.
- `erase()` hides existing and buffered values locally. A record created and erased before flush leaves
  just its reference. Repeated erasure is safe, including for a subject that has never been recorded.
- A write to a closed category or subject raises `SubjectErased` immediately for a pending erasure
  or at flush for a persisted one. A pending value is provisional until commit. Never recycle an
  erased subject key.

## Assembly and transactions

Use `ultra/personal-data` with `ultra/in-memory-storage` or install `ultra/personal-data-postgres`.
The runtime requires UnitOfWork. It can also be used without events. A standalone PostgreSQL assembly
with a persistent event store on the same connection looks like this.

```php
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

$events = new EventStoreUnitOfWork($persistentStore);
$data = new PersonalData(new PostgresPersonalDataStorage($connection));
$work = new UnitOfWork([$events, $data], new DbalTransactionManager($connection));
```

Record and append inside one `$work->run(...)`. Use the buffered `$events` there.
A direct append to a standalone store could commit before the personal data flush.
A failed participant rolls back both writes under the [transaction contract](../transactions/README.md).
In memory, share one `InMemoryStorage` across `InMemoryPersonalDataStorage`, the event store and
`InMemoryTransactionManager`. A standalone memory adapter with its own storage cannot roll back with another one.

In Symfony with UnitOfWorkExtension, autowire and autoconfigure the participant.
Use the journal's transaction manager and connection. The [Faculty setup](../../examples/faculty/config/services.yaml)
selects an adapter per environment. A PostgreSQL-only setup can use these definitions.

```yaml
services:
    Ultra\PersonalData\PersonalData:
        autowire: true
        autoconfigure: true
    Ultra\PersonalData\PersonalDataStorage:
        class: Ultra\PersonalData_Postgres\PostgresPersonalDataStorage
        arguments: ['@doctrine.dbal.default_connection']
```

Validate the command before calling `record()` or `erase()`. Return the event to
[`DecisionAspect`](../message-handling/stateful.md). Keep personal values out of the propagated message context.

Contribute `PostgresPersonalDataStorage::schema()` through a [schema provider](../schema/README.md#symfony-discovery)
or execute its `createStatements()` for a fresh installation. Pass the same prefix to both schema and storage.
The default is `personal_data_`. Use an unqualified lowercase identifier up to 43 characters.
Use PostgreSQL at `READ COMMITTED`. The adapter requires an active DBAL transaction for writes.

Each flush serializes changes by subject in stable order. One statement claims the subjects and inserts
the entire batch. Even a first write conflicts with erasure. Erasure adds one update in a fresh statement
to include versions committed during a lock wait. The subject marker persists. Erased rows keep only
the reference ID. The payload, subject and category are cleared. Budget for these markers and for contention
on a frequently updated subject. In memory, one erasure batch scans the stored records once.

## Search a PostgreSQL projection

Keep the current reference ID in a text column of the read model. Index that column and declare
the personal field once with [TextIndex](../../src/PersonalData/Postgres/TextIndex.php). Supply
the same declaration to the schema and the search query.

```php
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\PersonalData_Postgres\TextIndex;

$byName = new TextIndex('identity', 'lastName', ignoreCase: true);
$schema = PostgresPersonalDataStorage::schema(indexes: [$byName]);
// For a fresh installation, execute createStatements(indexes: [$byName]).
$storage = new PostgresPersonalDataStorage($connection);
$matches = $storage->matchingReferences($byName);
$ids = $connection->fetchFirstColumn(
    "SELECT customer_id FROM directory WHERE tenant_id = ? AND identity_ref IN ({$matches})",
    [$tenantId, $lastName],
);
```

- `matchingReferences()` returns a SQL subquery with one positional parameter. Bind the input.
  The subquery can match every historical version across subjects. Restrict results to authorized
  rows and their current references in the outer query. Use the same database and table prefix.
  A stale projection can match an older version until it catches up. Erased references stop
  matching on subsequent reads after commit, even before a projection refresh.
- SQL reads see the database snapshot. Pending changes in `PersonalData` become visible to SQL
  on the same connection only after flush. Use `resolveMany()` for buffered values.
- Use a short top-level text field with the same naming rules as a category. Periods are literal.
  Equality compares PostgreSQL's JSON text extraction. Missing fields and JSON null do not match.
  Keep the field type consistent because a number and its text representation can match the same
  search. `ignoreCase` uses PostgreSQL `lower()`. Indexed documents must support PostgreSQL JSON
  extraction and B-tree key limits. Avoid NUL characters and unbounded values.
- Each optional index adds storage and write cost, including null entries for other categories.
  Run `ANALYZE` after bulk imports. The [example](../../examples/personal-data/README.md#search-a-customer-directory)
  compares plans with and without the indexes. Without a declaration in the installed schema the
  lookup still works and may scan all records. This is equality search only. In-memory storage
  supports the same erasure rules without SQL search.

## Copies, projections and migration

- A reference confers no authorization. Resolve only after checking the caller's access to the owning resource.
  Use opaque subject keys. Keep identifying values out of event names, [domain identifiers](../event-sourcing/event-store.md#domain-identifier-values),
  metadata and tags. Identifiers are indexed separately from payloads. Low-level writes receive no automatic inspection.
- [Faculty](../../examples/faculty/src/Faculty/Read/FacultyReadModelProjection.php) stores references and resolves
  them at query time. Erasure leaves the journal and projection checkpoints unchanged.
  A read model that copies a name needs explicit cleanup. In the erasing transaction, remove the copy
  or emit a [typed invalidation](../cache-refresh/README.md#typed-invalidations) for a family that recomputes
  it. Coordinate every writer, including rebuild workers, to prevent a stale read restoring the copy.
  An asynchronous cleanup leaves a window where the old value can still be displayed.
- [Coworking](../../examples/coworking/README.md#email-claims) checks uniqueness in a separate mutable table.
  The application owns release of the claim. It cannot be rebuilt from the journal.
- Values are stored in clear in the dedicated store. Application code controls access, logging, traces,
  [queued commands and dead letters](../message-handling/async.md), exports, backups and restoration.
  Erasure affects subsequent storage reads. It cannot revoke values already read into an object or an older
  database snapshot. This is logical erasure with retained identifiers, without a guarantee of anonymity.
- Existing events are unchanged. Before deploying a different payload shape, migrate historical values
  and identifiers, account for copies and in-flight messages, and rebuild affected projections.
  Adding the tables alone cannot remove old cleartext. Use fresh databases for these examples.
- For an existing pre-category prototype, migrate before starting new writers. Assign each live
  record a category and leave erased rows empty. Convert the old boolean subject marker to a
  nullable JSONB object of closed categories. Map false to `{}` and true to SQL `NULL` (fully closed).
  Apply the new checks and indexes. `createStatements()` does not upgrade existing tables.

## Verification

[PersonalDataTest](../../src/PersonalData/Tests/PersonalDataTest.php) exercises the two storage adapters,
three event stores, queue representation, rollback, batching, indexed lookup and concurrent erasure.
Run `bin/phpunit --all src/PersonalData/Tests` with the [test DSN](../development.md#tests).
The [review workload](../../examples/personal-data/README.md) checks two subjects per event at scale.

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

## Reference IDs

Ultra allocates a UUIDv7 in PHP when a decision constructs a record or a direct caller invokes
`record()`. The reference is available before flush. Its `id` is the canonical lowercase UUID
with hyphens, for example `019b4c85-8231-7a82-b8d2-083ac12cf361`. Mapper uses that same
string in events, queue messages and mapped states. Use `ColumnType::Uuid` for reference
columns in a [stored state](../stored-state/mapping.md). No custom codec is needed.

The UUID encodes an approximate creation time that remains visible after erasure. Use the
event's occurrence time for business facts and the journal's checkpoint for replay order.
The [representation decision](../adr/0007-personal-data-references.md#reference-format)
explains the tradeoff with shorter JSON strings.

## Map value objects

Pass [UltraNormalizer](../mapping/README.md) and a map of stable type aliases to
[PersonalData](../../src/PersonalData/Runtime/PersonalData.php). Register each exact root class
once. Nested objects follow the normal Mapper rules. The [directory](../../examples/personal-data/directory.php)
uses a nested `#[AsValue]` postal code so the JSON field stays a string, including leading zeroes.

```php
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;

$data = new PersonalData($storage, $mapper, [
    'address.v1' => Address::class,
    'area.v1' => Geography::class,
]);

final readonly class AddressChanged
{
    /**
     * @param Reference<Address> $address
     * @param Reference<Geography> $geography
     */
    public function __construct(
        public string $customer,
        public Reference $address,
        public Reference $geography,
    ) {}
}
```

`record()` captures the normalized value immediately. The alias travels with the private record.
The [reference](../../src/PersonalData/Runtime/Reference.php) maps to just the ID in events and
async envelopes. Reading a live reference uses the alias to select a class from the configured
map. Unknown aliases, missing mappings and invalid representations fail explicitly. Erasure and
replay of references require no value mapping.

Use the same alias map on all readers and writers. Aliases follow the category naming rules below.
A type describes how to reconstruct a value. A category determines which versions disappear together.
Several types can share a category. Keep an alias stable across PHP renames and ensure the
mapped class can read every live value stored under that alias.

In Symfony, mark the root value class [`#[Normalizable]`](../mapping/README.md) for precompilation.
See [StudentIdentity](../../examples/faculty/src/Faculty/StudentIdentity.php) and the
[Faculty alias mapping](../../examples/faculty/config/services.yaml). Precompilation supports
`allow_runtime_generation: false`.

## Erase an address and keep postal statistics

Capture the street and postal code in separate values during the same move.

```php
$customer = new Subject('customer', $customerId);
$move = new AddressChanged(
    $customerId,
    $data->record($customer, 'address', new Address('New Street')),
    $data->record($customer, 'geography', new Geography(new PostalCode('01234'))),
);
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
underscores, periods and hyphens. Changing a category name creates a separate category with its
own erasure history. Use stored state for a current value that can be removed
and reintroduced. There is no field-level rewrite of a historical document.

## Return personal data effects

The [Faculty decision](../../examples/faculty/src/Faculty/Write/EnrollStudentInFacultyCommand.php)
returns a [Record](../../src/PersonalData/Runtime/Record.php) and an
[event](../../examples/faculty/src/Faculty/Event/StudentEnrolledInFaculty.php) together.
It needs no storage or Mapper argument.

```php
use Ultra\PersonalData\Record;
use Ultra\PersonalData\Subject;

$student = new Subject('student', $studentId);
$identity = new Record($student, 'identity', new StudentIdentity('Ada', 'Lovelace'));
return [$identity, new StudentEnrolledInFaculty($facultyId, $studentId, $identity->reference)];
```

Construction allocates a typed reference without buffering a write. Returning `[]` discards
the proposed effects. Share the same `reference` across events and mapped states.

**Return each new record exactly once** in the decision's flat result. Returning only the
event or state would persist an unknown ID. Ultra does not scan objects or query storage to
discover missing records.

The [decision aspect](../message-handling/stateful.md#personal-data-effects) takes the snapshot
when it applies the effect. Use immutable values because changes before the handler returns
are included. Applying a record releases its value from the effect, so the mediator result
keeps the reference, subject and category. Create a fresh record on each retry. Keep pending
effects and input commands containing personal values out of logs, message contexts and queues.

Return [Erase](../../src/PersonalData/Runtime/Erase.php) on its own or alongside other effects.
The [Faculty erasure](../../examples/faculty/src/Faculty/Write/EraseStudentIdentityCommand.php)
returns `new Erase($student, 'identity')`. Omitting the category closes the whole subject.

## Write and read

For direct use inside a unit of work, `$reference = $data->record($subject, $category, $value)`
captures and buffers the value immediately. Calling this inside a handler and returning `[]`
still commits that write on success. The same applies to direct calls to `$data->erase()`.
For a low-level `Event`, write `$reference->id` and construct `new Reference($id)` when reading.
PHPDoc generics guide static analysis. A bare ID cannot prove that the reference belongs to a
specific field or person. Validate ownership and expectations at untrusted input boundaries.

```php
$name = $data->resolve($event->identity); // StudentIdentity|null
$names = $data->resolveMany(['author' => $author, 'reviewer' => $reviewer]);
$work->run(fn() => $data->erase($student));
```

- A live reference resolves to its mapped object or a decoded PHP array. For arrays,
  `new PersonalData($storage)` works without Mapper. Supply only UTF-8 strings, finite numbers,
  booleans, nulls and nested arrays. Pass a root object to map nested value objects.
- Keys and strings must be free of NUL characters. Both stores reject them with
  `InvalidArgumentException` when capturing a value, including when applying a decision effect.
  Lists preserve order. Treat JSON object keys as unordered. PostgreSQL can reorder keys
  and change numeric notation. Use strings for codes with leading zeroes or exact decimal text.
- An erased reference returns `null`. An unknown ID throws `UnexpectedValueException`.
  Malformed documents and storage failures propagate. An old checkpoint cannot restore erased values.
- `resolveMany()` preserves input keys and order. Duplicate references share one lookup and decoding.
  A mixed batch returns the union of the value types and `null`. Repeated IDs share an object
  instance within a batch. Prefer immutable values. A nonempty set of persisted references
  costs one PostgreSQL query. Pending values are visible immediately.
  The module keeps no cache of previously read values. Bound memory by resolving one display page at a time.
- `erase()` hides existing and buffered values locally. A record created and erased before flush leaves
  just its reference. Repeated erasure is safe, including for a subject that has never been recorded.
- If an erasure is pending, buffering another write to that category or subject raises
  `SubjectErased`. A persisted closure raises it at flush. A pending value is provisional
  until commit. Never recycle an erased subject key.

## Assembly and transactions

Use `ultra/personal-data` with `ultra/in-memory-storage` or install `ultra/personal-data-postgres`
with a [PostgreSQL session](../postgres/session.md#choose-a-connection). The runtime requires UnitOfWork.
It can also be used without events. For a standalone PostgreSQL assembly, pass the journal's
`Ultra\Postgres\Session` to the personal data store and share its transaction manager.

```php
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\UnitOfWork\UnitOfWork;

$events = new EventStoreUnitOfWork($persistentStore);
$data = new PersonalData(new PostgresPersonalDataStorage($connection), $mapper, $types);
$work = new UnitOfWork([$events, $data], $connection->transactions());
```

Record and append inside one `$work->run(...)`. Use the buffered `$events` there.
A direct append to a standalone store could commit before the personal data flush.
A failed participant rolls back both writes under the [transaction contract](../transactions/README.md).
In memory, share one `InMemoryStorage` across `InMemoryPersonalDataStorage`, the event store and
`InMemoryTransactionManager`. A standalone memory adapter with its own storage cannot roll back with another one.

In Symfony with UnitOfWorkExtension, autowire and autoconfigure the participant.
Use the journal's transaction manager and connection. The [Faculty setup](../../examples/faculty/config/services.yaml)
selects an adapter per environment. A PostgreSQL setup with Mapper can use these definitions.

```yaml
services:
    Ultra\PersonalData\PersonalData:
        autowire: true
        autoconfigure: true
        arguments:
            $types:
                student.identity: App\Faculty\StudentIdentity
    Ultra\PersonalData\PersonalDataStorage:
        class: Ultra\PersonalData_Postgres\PostgresPersonalDataStorage
        arguments: ['@Ultra\Postgres\Session']
```

With `StatefulMessageHandlingExtension`, register `PersonalData` under its class name.
The decision aspect and the unit of work must share that instance.

Contribute `PostgresPersonalDataStorage::schema()` through a [schema provider](../schema/README.md#symfony-discovery)
or execute its `createStatements()` to create the tables. Pass the same prefix to both schema and storage.
The default is `personal_data_`. Use an unqualified lowercase identifier up to 43 characters.
Use PostgreSQL at `READ COMMITTED`. The adapter requires an active DBAL transaction for writes.

Each flush serializes changes by subject in stable order. One statement claims the subjects and inserts
the entire batch. Even a first write conflicts with erasure. Erasure adds one update in a fresh statement
to include versions committed during a lock wait. The subject marker persists. Erased rows keep only
the reference ID. The payload, type alias, subject and category are cleared. Budget for these markers and for contention
on a frequently updated subject. In memory, one erasure batch scans the stored records once.

## Search a PostgreSQL projection

Keep the current reference ID in a PostgreSQL `uuid` column of the read model. Index that column and declare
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
$rows = $connection->query(
    "SELECT customer_id FROM directory WHERE tenant_id = ? AND identity_ref IN ({$matches})",
    [$tenantId, $lastName],
)->await()->fetchAllNumeric();
$ids = array_column($rows, 0);
```

- `matchingReferences()` returns UUIDs through a SQL subquery with one positional parameter.
  Bind the input. When inserting references extracted from JSON, cast the input to `uuid` as
  in the [directory projection](../../examples/personal-data/directory.php).
  The subquery can match every historical version across subjects. Restrict results to authorized
  rows and their current references in the outer query. Use the same database and table prefix.
  A stale projection can match an older version until it catches up. Erased references stop
  matching on subsequent reads after commit, even before a projection refresh.
- SQL reads see the database snapshot. Pending changes in `PersonalData` become visible to SQL
  on the same connection only after flush. Use `resolveMany()` for buffered values.
- Use a short top-level text field with the same naming rules as a category. Periods are literal.
  Equality compares PostgreSQL's JSON text extraction. Missing fields and JSON null do not match.
  Use the field name in the normalized document. A scalar root has no top-level fields.
  Keep the field type consistent because a number and its text representation can match the same
  search. `ignoreCase` uses PostgreSQL `lower()`. Bound the indexed field to fit B-tree key limits.
- Each optional index adds storage and write cost, including null entries for other categories.
  Run `ANALYZE` after bulk imports. The [example](../../examples/personal-data/README.md#search-a-customer-directory)
  compares plans with and without the indexes. Without a declaration in the installed schema the
  lookup still works and may scan all records. This is equality search only. In-memory storage
  supports the same erasure rules without SQL search.

## Join personal fields in PostgreSQL

The adapter exposes `personal_data_records` for SQL reads. Replace `personal_data_` with
the configured table prefix. Each row represents one version. Join its `id` (`uuid`) to
the current reference in an authorized projection. Read `payload` (`jsonb`) using the
normalized field names. Constrain the category and, for mapped objects, the `value_type`
alias when the field depends on a particular representation. Array records have a SQL
`NULL` alias. SQL readers must handle each shape they consume, including older aliases.

```sql
SELECT d.customer_id, i.payload ->> 'lastName' AS last_name
FROM directory d
LEFT JOIN personal_data_records i ON i.id = d.identity_ref
    AND i.category = 'identity' AND i.value_type = 'identity.v1'
WHERE d.tenant_id = ? AND d.customer_id = ?
```

Keep the personal predicates in `ON` to retain the customer after erasure. An erased row
has a SQL `NULL` payload. A missing field or an unmatched join can also yield a null field.
Use `resolveMany()` when the distinction between an unknown reference and erasure matters.
SQL observes the database snapshot and cannot see buffered changes before flush.

The [directory](../../examples/personal-data/README.md#search-a-customer-directory) joins
current postal codes to delivery zones in a regular view. The
[survey](../../examples/personal-data/README.md#count-topics-across-survey-submissions)
counts every live submission, including earlier ones by the same person. Query the records
directly only when the reader is authorized for that history. A field index is optional.

## Copies and projections

Keep references in the read model when a [join](#join-personal-fields-in-postgresql)
can serve the query. A full-text document combining multiple private values may need a
local copy. Store each contributing reference beside the copy. Declare the cleanup
rules on the storage adapter used by **every** writer and eraser, including commands,
workers and rebuilds. Use one shared configuration. These rules run in the adapter.
An eraser started without a rule cannot discover or remove those copies later by
repeating the erasure. Install each rule on all erasers before populating its table.
During a projection replacement, cover both tables until the old one is dropped.

```php
use Ultra\PersonalData\CopyTable;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;

$copies = [
    new CopyTable('parcel_search', ['recipient_ref', 'street_ref']),
    new CopyTable('parcels', ['recipient_ref'], clear: ['recipient']),
];
$storage = new PostgresPersonalDataStorage($connection, copies: $copies);
```

- A match on **any** listed reference deletes the row. Supply `clear` to set just
  those columns to SQL `NULL` and keep the row. Declare independent rules for fields
  with different lifetimes. Keep the references needed by other rules intact.
- [CopyTable](../../src/PersonalData/Runtime/CopyTable.php) names existing tables and
  columns. Use unqualified lowercase identifiers, indexed `uuid` reference columns and
  nullable columns for `clear`. Projection tables use their own names regardless of the
  personal data prefix. The eraser must be able to modify every affected row, including
  rows subject to access policies.
- For in-memory tests, pass the same declarations to `new InMemoryPersonalDataStorage($memory, $copies)`.
  Store rows as associative arrays in `$memory->array($tableName, [])->values`, with UUID
  strings or null in the declared reference fields. Use the same
  [shared storage](../transactions/README.md#shared-in-memory-storage) for rollback.

### Write a copy

Resolve and write inside one active transaction on the same connection. For example,
given an existing parcel row, a standalone update can use the application unit of work.

```php
$work->run(function () use ($work, $data, $connection, $reference, $parcel): void {
    $work->ensureTransaction();
    $recipient = $data->resolveForCopy($reference);
    $connection->execute(
        'UPDATE parcels SET recipient_ref = ?, recipient = ? WHERE parcel = ?',
        [$reference->id, $recipient?->text, $parcel],
    );
});
```

In a [projection worker](../projections/README.md#projection-persistence) the transaction
is already open. Buffer references and call `resolveManyForCopy($references)` once per
page at flush. It preserves keys, order, duplicate handling, types and erasure semantics
like `resolveMany()`. A nonempty copy read requires declared copies, an active transaction
and already flushed references. Flush new records first in the same transaction.

PostgreSQL takes shared locks in UUID order in the single batch read. Ordinary reads
remain unlocked. Erasure waits for outstanding copies, clears the private versions,
then executes a separate statement per rule for the entire set of newly erased IDs.
The native driver can pipeline those statements in declaration order once the erasure
returns the IDs. This boundary lets cleanup see copies committed during a lock wait.
An erasure that wins the race makes the waiting copy reader see `null` after commit.
Cleanup requires `READ COMMITTED`. The adapter checks the transaction isolation on
erasure and passes the affected IDs as one UUID array. Budget for the number of
versions erased in one flush. A failure rolls back the erasure and earlier cleanup with
the transaction. Concurrent writers can still deadlock on other resources. Keep batches
bounded and retry the entire transaction on a deadlock.

Every write path, including a rebuild, must use the copy reads for every contributing
value. Write immediately, before any subsequent erasure in the same transaction.
Discard derived values after the transaction. On a null result clear or omit the copy,
including any previous version left by an upsert. A later refresh must not restore a
cached value. Avoid single-writer optimizations on tables also modified by cleanup.
The [parcel example](../../examples/personal-data/README.md#erase-copies-in-a-search-projection)
checks both cleanup modes and replay.

### Limits

- A reference confers no authorization. Resolve only after checking the caller's access to the owning resource.
  Use opaque subject keys. Keep identifying values out of event names, [domain identifiers](../event-sourcing/event-store.md#domain-identifier-values),
  metadata and tags. Identifiers are indexed separately from payloads. Low-level writes receive no automatic inspection.
- [Faculty](../../examples/faculty/src/Faculty/Read/FacultyReadModelProjection.php) stores references and resolves
  them at query time. Erasure leaves the journal and projection checkpoints unchanged.
- The rules cover only declared rows in the same transactional store. External indexes,
  cached responses and exports need their own cleanup. An asynchronous invalidation
  leaves a window where the old value can still be displayed.
- [Coworking](../../examples/coworking/README.md#email-claims) checks uniqueness in a separate mutable table.
  The application owns release of the claim. It cannot be rebuilt from the journal.
- Values are stored in clear in the dedicated store. Application code controls access, logging, traces,
  [queued commands and dead letters](../message-handling/async.md), exports, backups and restoration.
  Database errors can include SQL parameters containing private values. Keep those parameters and
  driver diagnostics out of application logs.
  Erasure affects subsequent storage reads. It cannot revoke values already read into an object or an older
  database snapshot. This is logical erasure with retained identifiers, without a guarantee of anonymity.

## Verification

[PersonalDataTest](../../src/PersonalData/Tests/PersonalDataTest.php) exercises the two storage adapters,
three event stores, queue representation, rollback, batching, indexed lookup, SQL joins and concurrent erasure.
Run `bin/phpunit --all src/PersonalData/Tests` with the [test DSN](../development.md#tests).
The [review workload](../../examples/personal-data/README.md#replay-peer-reviews-after-erasure)
checks two subjects per event at scale.

# Event Store

An event may match several [streams](../../GLOSSARY.md#stream). To protect a decision,
read each relevant query through its final page and pass the resulting conditions to
[append](#eventstore-interface). For replay, retain the [gap-aware checkpoint](#checkpoint-semantics).
For uncommitted changes, check the [buffered view](#eventstoreunitofwork).

## Core Model

- **Event** – Neutral event value used for both `append()` input and `load()` output on the write side. It contains `eventType`, `payload`, `domainIds`, `metadata`, and `occurredAt`.
- **StreamQuery** – Immutable branch list for stream queries. Each branch matches domain identifiers with AND semantics and event types with OR semantics. An empty event type list means all event types. Use `all()` for unfiltered reads, `forStream(...)->ofTypes(...)` for one branch, and `anyOf(...)` for OR-composition. `none()` has no branches and matches no events.
- **Sequence** – Persistence ordering value. Sequence `0` is the beginning position; persisted events use positive sequence numbers.
- **Checkpoint** – The set of persisted events already observed for a query, including transaction visibility for PostgreSQL.
- **LoadResult** – Result of `load()`: visible `Event` objects, the base `StreamQuery`, the next `Checkpoint`, `hasMore` for pagination, and `appendCondition()` for optimistic writes.
- **AppendCondition** – Optimistic-concurrency expectation tied to one exact `StreamQuery` and the checkpoint that was loaded for it.

`occurredAt` is the [`Instant`](../time/README.md) when the event occurred.
A producer can pass `$clock->instant()` to the constructor.
Direct construction defaults to the current time. Buffered reads, append and replay preserve
that instant with microsecond precision. Stream ordering uses `sequence`.

Install `ultra/in-memory-storage` to use the standalone in-memory adapter.
All `InMemoryEventStore` instances in a PHP process share one increasing sequence counter.
The first append seeds it with the current Unix time in microseconds. Each subsequent
event increments the counter by one. Separate processes do not coordinate their counters,
so overlapping runs or a clock adjustment can produce overlapping sequences.
Starting a new test session clears the event history but keeps the counter advancing.
Rolling back an append leaves its sequence numbers unused.

To keep erasable values out of immutable payloads, identifiers and metadata, see
[personal data references](../personal-data/README.md).

## Event metadata

The `metadata` array defaults to `[]`. For a direct append, supply metadata values
in the representation that consumers should read after persistence. For example,
pass a UUID as a canonical string. The [Postgres metadata contract](postgres.md#implementations)
defines the three UUID fields shared by both adapters. Events appended by event-sourced decisions
receive metadata from the propagated message context. See
[event publication](../message-handling/stateful.md#event-publication-and-commit).

## Domain identifier values

Identifier filters require exact values, including the empty string. To read across partitions,
use `StreamQuery::all()->ofTypes('placed')` and handle missing identifiers in the consumer.
The store paginates by event type before that application-level check. Append conditions require
exact domain identifiers so the lock namespace is known.

`DomainIdentifier` accepts a `string|\Stringable` value, including UUID objects. It immediately
captures `(string) $value`; its `value` property and `toMap()` result always contain strings.
Changing the input object later cannot change an existing identifier or query.

Properties marked with `#[DomainIdentifier]` on event DTOs follow the same rule when the event registry
extracts them, regardless of property visibility. Other value types are rejected with `LogicException`
identifying the event class, property and actual type. Low-level `Event::domainIds` and
`StreamQueryBranch::domainIdentifiers` remain maps of strings.

Callers must provide a stable, canonical `__toString()` representation: equivalent identifiers must
produce exactly the same string for event routing, query matching and concurrency protection.
Identifier conversion uses `__toString()` independently of Mapper payload normalization. A custom
payload normalizer does not change the identifier used for routing; replaying an event must preserve
that identifier's canonical representation.

## EventStore Interface

See [EventStore](../../src/EventSourcing/EventStore/EventStore.php) for signatures,
batch defaults and exceptions.

`from` is the last checkpoint already seen. `to` is an optional replay or upper bound checkpoint.
The checkpoint returned by `load()` is the next cursor for catch-up and paginated reads.
`hasMore` is true when another matching persisted event is visible beyond the returned page, within `to` when supplied.
Stores inspect one extra event to determine this flag; that event is excluded from the returned list and checkpoint.
Use `hasMore` to continue pagination, including when the last page is exactly full.

Ultra's stores expose `LoadResult::$sequences` alongside events in replay order.
The buffered store reports null for pending events that have yet to receive a sequence.
An adapter that does not report sequences leaves the entire property null.

Set a positive `defaultBatchSize` on `InMemoryEventStore`, `PostgresEventStoreArray` or
`PostgresEventStoreQueryStreams` to change the page size for that instance. The default is
`EventStore::DEFAULT_BATCH_SIZE` (1,000 persisted events). For example,
`new InMemoryEventStore(defaultBatchSize: 2)` requires two calls to `load()` for three matching events.
A positive `batchSize` overrides the limit for one call. Omitting it or passing `null` uses
the store setting. Custom stores must accept `?int $batchSize = null` in `load()`.
Decorators forward the nullable argument to the underlying store.
With `EventStoreUnitOfWork`, the final catch-up page also includes all matching pending
events and can exceed that size.

`append()` can validate zero, one, or many append conditions in the same write. That lets a store acquire locks once, validate every relevant stream snapshot, and insert once.
Passing `append([], ...$conditions)` checks the conditions without inserting an event.
With no events and no conditions, the call does nothing.
Append conditions cannot use global queries such as `StreamQuery::all()`, because that would require serializing writes behind one global stream lock.

## Reading multiple streams

Use `Ultra\EventStore\StreamRead` for each independent catch-up read.

```php
$pages = $events->loadMany([
    'a' => new StreamRead($queryA, $cursorA),
    'b' => new StreamRead($queryB, $cursorB),
]);
```

Each key receives its own `LoadResult`, including for empty streams. Queries can
overlap or repeat with different checkpoints. For every page with `hasMore`,
continue with `new StreamRead($page->baseQuery, $page->checkpoint)`. The unit of
work adds matching pending events only on the final page of each read.

An explicit positive `batchSize` applies to each read. By default the store divides
its configured page budget equally among input reads, rounding down with a minimum
of one per read. Calling again with fewer active reads increases their share.
Use `load()` for replay with an upper bound.

Custom stores can use the `LoadsStreamsIndividually` trait to delegate to `load()`.
Override the trait’s `defaultBatchSize()` when the store uses a custom page budget.
Callers cannot assume a shared snapshot across reads.

## Checkpoint Semantics

`Checkpoint` is a persistence cursor, not an in-memory overlay token.

- `Checkpoint::beginning()` starts with an empty list of snapshots, `{"snapshots":[]}`.
- `Checkpoint::at($sequence)` includes all transactions through that sequence. For example, `{"snapshots":[{"through":7}]}` covers sequences 1 to 7. The in-memory store uses this form.
- Catch-up reads use `from` to skip everything already seen.
- Replay reads use `to` to reproduce the visible set captured by a previous checkpoint.
- Optimistic writes pass `load()->appendCondition()` to `append()`.
- It should not be patched to account for in-process pending writes.

Persist the complete `serialize()` result and restore it with `Checkpoint::deserialize()`.
Each snapshot covers a journal prefix. The checkpoint represents their union. PostgreSQL snapshots also record which transactions were visible within that prefix. When testing membership,
pass both the sequence and the corresponding `LoadResult::$transactionIds` entry to
`contains()`. In-memory results only require the sequence. Use `merge()` to combine
observations for the same scope and `covers()` to check whether a cursor subsumes
another. A broader query's checkpoint can be applied to a narrower scope that it
fully includes. See [PostgreSQL visibility and upgrades](postgres.md#transactional-checkpoints).

This matters when using the unit of work wrapper.

## EventStoreUnitOfWork

`ultra/event-store` supplies `Ultra\EventStore\EventStoreUnitOfWork`. Install `ultra/unit-of-work`
to use this decorator. It implements `EventStore` and `Ultra\UnitOfWork\UnitOfWorkParticipant`.

It gives read-your-own-writes semantics while still keeping optimistic concurrency aligned with the wrapped store:

- Pages with `hasMore = true` contain persisted events only.
- The final catch-up page (`hasMore = false`) appends all matching buffered pending events in append order,
  even when the visible event count then exceeds `batchSize`. This also applies when the persisted stream is empty.
- Pending events have null entries in `sequences` and, on PostgreSQL, `transactionIds`.
- Bounded replay (`to`) excludes pending events on every page.
- `load()->checkpoint` stays the checkpoint from the wrapped store.
- `flush()` forwards all buffered events in a single inner `append(...)` call.
- Buffered conditions count as pending changes even on their own. Flush forwards them unchanged.
- After a successful flush, events and append conditions leave the pending overlay. Reads then obtain those
  events from the wrapped store, without adding them a second time. Subsequent appends use new conditions.
  See the [flush lifecycle contract](../transactions/README.md#core-contract).

So the visible event list can include pending writes, while `Checkpoint` continues to mean “persisted store position”.

## Projection Boundary

`sequence` is intentionally not part of the write-side `Event` model.

The projection runtime consumes `Ultra\EventStore\Event` through the same EventStore API. CacheRefresh stores one serialized EventStore checkpoint per projection work. A matching append records invalidations in the write transaction. See [projection append integration](../projections/README.md#transactional-append-integration).

## Example

```php
$courseQuery = StreamQuery::forStream(
    new DomainIdentifier('courseId', 'course-123'),
)->ofTypes('student.subscribed');

$pairQuery = StreamQuery::forStream(
    new DomainIdentifier('courseId', 'course-123'),
    new DomainIdentifier('studentId', 'student-1'),
)->ofTypes('student.subscribed');

$courseResult = $store->load($courseQuery);
$pairResult = $store->load($pairQuery);

$courseAppendCondition = $courseResult->appendCondition();
$pairAppendCondition = $pairResult->appendCondition();

$store->append([
    new Event(
        eventType: 'student.subscribed',
        payload: ['slot' => 1],
        domainIds: [
            'facultyId' => 'faculty-1',
            'courseId' => 'course-123',
            'studentId' => 'student-1',
        ],
    ),
], $courseAppendCondition, $pairAppendCondition);
```

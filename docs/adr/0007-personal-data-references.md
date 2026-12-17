# Keep personal values outside the event journal

An event can belong to multiple streams and involve several people. Each person can have many historical values.
Ultra uses explicit references to immutable versions and erases them by subject in the same transaction system
as the journal. [Personal data](../personal-data/README.md) composes with the existing ordered flush.

A transparent EventStore decorator could replace fields on append. The decision would still publish its
original DTO on the bus, potentially persisting another clear copy in an asynchronous envelope. Restoring
those fields on load would also make state reconstruction depend on the availability of personal data.
Explicit references give every consumer the same event, even after erasure. Mapper already compiles
the scalar representation, and consumers choose which references to resolve together.

This costs a separate storage operation and an explicit lookup where the value matters. Applications
must model the erased case. A current uniqueness claim belongs in stored state, since an identifier
used to select the stream must remain stable throughout replay.

## Categories and search

A category is explicit at the time of recording. Encoding the category in the subject ID would
require an inventory of past categories to erase a person. One subject marker instead serializes
all changes for the person, including the first write in a previously unseen category. This also
makes a full erasure permanent across future categories. Independent categories of a hot subject
can contend on the same row.

For equality search, the PostgreSQL adapter derives both the index and the lookup from the same
expression. The projection selects the current reference and applies access restrictions. This
keeps document extraction in one module and avoids copying a field during replay. A full expression
index with a category condition costs space for null entries. In the [directory example](../../examples/personal-data/directory.php)
it let PostgreSQL estimate a selective lookup after `ANALYZE` and use both indexes. A partial index
on the category used the personal data index but scanned the directory to complete the join.

PostgreSQL stores the captured document as `jsonb` so joins and aggregates can extract
fields without parsing the document on each read. Conversion happens in the existing batch
insert. The runtime keeps its serialized snapshot and rejects NUL in keys and values before
buffering, giving both stores the same input rule. SQL readers depend on the normalized
shape and must choose between current references and historical versions. The
[write and read measurements](../../examples/personal-data/README.md#compare-document-storage)
show the extra write and storage cost for nested values. Indexes remain explicit.

## Transactional copies

Some search documents combine fields from several private versions. A
[copy table](../personal-data/README.md#copies-and-projections) declares which reference
columns identify a dependency and which fields can be cleared independently. This gives
direct erasure and decision effects the same cleanup path without discovering handlers
or loading projection classes. It makes the application responsible for registering the
same rules everywhere and storing the contributing UUIDs.

An exclusive lock taken only by the eraser still permits an ordinary reader to see
the old version and publish it later. Copy readers take shared locks before writing.
An eraser can wait for a reader that inserts a copy after the erasure statement starts.
Under PostgreSQL `READ COMMITTED`, a delete in the same statement would miss that copy.
The adapter passes the affected UUIDs to subsequent statements in the same transaction
so cleanup sees the committed writes. No lock or invalidation is added to display reads.

## Typed values

`Reference<T>` tells static analyzers which value a caller expects. After replay PHP has only
the reference ID. The personal record therefore carries an optional stable type alias beside
the normalized value. The application maps aliases to classes explicitly. This keeps class
names out of persisted representations and keeps the indexed JSON shape unchanged. One category
can include several types, and one type can serve different retention policies.

Only object users configure Mapper. Resolution selects a registered class after checking erasure,
so replay and erasure can run without loading the value class. The Mapper compiler handles generic
objects using their declared class without depending on PersonalData. The cost is one nullable
column and a type mapping that readers and writers must agree on.

## Decisions

The handler can allocate a reference locally and return the corresponding record as a
[decision effect](../message-handling/stateful.md#personal-data-effects). This keeps rejected
branches free of buffered writes and allows one record to serve both a state and an event.
An explicit erasure effect follows the same ordering rules. A command sent through the bus
could carry private data into the queue or execute after a consumer needs the reference.

StatefulMessageHandling recognizes both effects through an optional PersonalData dependency.
PersonalData owns capture and erasure for direct calls and decisions alike. The stores and
Mapper need no knowledge of decision effects. The cost of keeping references opaque is that
the handler must return each new record alongside its consumers.

## Reference format

PersonalData generates UUIDv7 identifiers through Symfony Uid. Application-side generation
lets a decision share the reference before any database access. Nearby creation times tend
to place inserts close together in the primary index. Writers can still commit out of order.
The retained ID reveals an approximate creation time, even after the private record is cleared.

The canonical UUID spelling works with Mapper's scalar representation, the built-in UUID
column codec and direct PostgreSQL joins. The [compact payload experiment](../../examples/personal-data/README.md#compare-reference-formats)
saves 14 bytes per occurrence in JSON. Both representations use the same 16-byte relational
key. Applying Base64url to every mapped reference would also change stored-state values and
require explicit conversion for UUID columns. Keeping that choice local to a low-level event
preserves one representation for all typed consumers.

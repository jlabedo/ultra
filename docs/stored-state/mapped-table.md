# Mapped Table

Choose one write model per table. Both buffer changes until the same `MappedTableUnitOfWork`
flushes them through one adapter on one storage resource.

| Schema attribute | Shared service | Handle returned by `withKey()` | Use for |
| --- | --- | --- | --- |
| `BatchedRowMapping` | `BatchedRowSet` | `BatchedRowHandle` | Projections that compose writes without first reading a row. See [concurrent projection writes](#concurrent-projection-writes). |
| `OptimisticRowMapping` | `OptimisticRowSet` | `OptimisticRowHandle` | Decisions based on observed data, StateStore and query guards. Only this model accepts `protectAbsentKeys`. |

Both models support `get()`, `getMany()`, owner reads, reconciliation, inserts, upserts, updates
and deletes. Both can batch SQL. [Batched writes](#batched-writes) submit independent instructions
with optional expressions. Optimistic rows merge edits and support observations, explicit expectations
and membership checks.

| Task | Start with | Check before flush |
| --- | --- | --- |
| Map a table | [Schema compilation](#compile-row-sets-from-schema) or [manual assembly](#manual-assembly-and-whole-table-membership) | Declare the full immutable key and [column codecs](#column-codecs). |
| Reconcile a collection | [Owner keys](#defined-row-sets-and-owner-collections) | Observe membership if concurrent inserts or deletions must invalidate the decision. |
| Protect a read | [Row observations](#reading-and-observing-rows) or [query guards](query-guards.md) | Enable [absence checks](#protecting-absent-keys) for missing keys that may remain check-only. |
| Compose writes | [Batched instructions](#batched-writes), [field maps and ordered changes](#field-maps-and-ordered-changes) or [custom operations](#custom-column-operations) | Check missing-row behavior and operation order. |
| Implement storage | [Adapter contract](#adapter-contract) and [coordinated flush](#coordinated-flush) | Keep checks and writes in the same transaction. |
| Investigate PostgreSQL | [Key requirements](#postgresql-adapter), [batches](#statement-batching) and [SQL inspection](#sql-inspection) | Verify the actual statements and rollback path. |

## Defined row sets and owner collections

A row set uses the declared columns and defaults to the table's complete primary key. SQL types select the default
[codecs](#column-codecs). Unrecognized SQL types use scalar values in the driver's representation.
Each nullable column accepts null. Keys normalize to a non-null integer or string. Use a key codec
when the same database identity has several application representations. Row writes assign only
non-key columns. The buffered view can resolve [simple defaults](#included-in-memory-adapter)
on batched creations. Database-generated values become available after persistence.

The owner columns, when present, identify one collection for each complete owner key in the child table's
column names. They leave at least one further key column for the item. Reads by owner and direct writes by
complete row key use the same buffer.

With a batched row set, a projection can supply the full new collection directly.

```php
use Ultra\MappedTable\MappedRow;

$owner = ['order_id' => 'o-42'];
$lines->reconcileForOwner($owner, [
    new MappedRow($owner + ['line_id' => 'l-7'], ['sku' => 'P-2', 'quantity' => 4]),
]);
$visible = $lines->rowsForOwner($owner, ['sku', 'quantity']);
```

Preparation validates the rows without reading storage. At this point in the sequence, reconciliation
deletes unlisted keys of that owner, then applies the supplied upserts. Repeated keys
receive successive upserts. Retained rows keep unspecified columns. An empty list clears the
collection. Reintroducing an excluded key with `insertIfAbsent()` creates a fresh row, including when
the excluded row was committed just before flush. Other owners are unaffected.

With an optimistic row set, observe membership to protect a decision about the collection.

```php
$owner = ['order_id' => 'o-42'];
$keys = $lines->observeKeysForOwner($owner);
$lines->reconcileForOwner($owner, []);
```

`observeKeysForOwner()` reads only the complete item keys from the unit-of-work view, returns them as
`MappedKey` objects and records the membership observation. Use `expectSameRowKeysForOwner()` to register
keys already known to the caller. Both owner and item keys accept associative column maps. Use line-level
observations to protect decisions about item values. An empty expectation
checks that a collection is empty. An empty reconciliation requests a cleanup even when no rows were buffered.
Repeated observations and later reconciliations preserve the first committed membership expectation. A later
reconciliation replaces the previous desired membership of that owner and discards superseded writes to
excluded items. Preconditions imposed solely by discarded writes disappear with them. Explicit expectations,
observations and checks delegated by a membership expectation survive.
Later writes by complete key can retain or remove an item
from the desired membership, including an unchanged item whose row update becomes a check only.
Both models validate the supplied rows before publishing a reconciliation.

## Compile row sets from Schema

Add a `BatchedRowMapping` or `OptimisticRowMapping` to the table's [attributes](../schema/README.md#table-attributes).
With Symfony, expose the schema through [`#[DefineSchema]`](../schema/README.md#symfony-discovery)
on a public static method of an autoconfigured service.

```php
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

final class DocumentSchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'documents',
                columns: [new ColumnDefinition('id', type: 'text')],
                primaryKey: ['id'],
                attributes: [new OptimisticRowMapping()],
            ),
        ]);
    }
}
```

The stable Schema table ID is the Symfony service ID of the shared row set and
the ID used by [state mappings](mapping.md#mapping). Use a Symfony alias when callers
need another name, for example `$container->setAlias('app.documents', 'documents')`.
Bind `MappedTableAdapter` to a shared service with a concrete class, including for
synthetic services. UltraBundle registers `SchemaExtension` and `MappedTableExtension`
when installed. Register both explicitly in a standalone Symfony container.

Symfony creates each shared row set on first access. The adapter creates the buffer
and Symfony registers it with the flush coordinator. For optimistic rows, direct access, `StateStore` and query
guards use the same buffer. Resolving the coordinator or `StateStore` alone creates no
buffers. A guard resolves its dependencies when it needs their codecs. Configuration
checks that require a codec service instance run when the row set is created.

A second static schema fragment can opt an existing table into mapping by ID.
For example, if another package declares the physical `invoices` table, return this fragment
from a `#[DefineSchema]` method.

```php
return new SchemaDefinition([
    new TableDefinition('invoices', attributes: [new OptimisticRowMapping()]),
]);
```

Declare exactly one mapping on each table that needs a row set. Compilation rejects
duplicates across schema fragments, including a mix of the two models. Symfony skips
unmapped tables. Every referenced collection owner must declare its own mapping.

The adapter receives the declared types and nullability. The row set uses physical column names
and exposes every declared column. Use a
[read projection](#reading-and-observing-rows) to request a subset. Schema selects default codecs
for recognized SQL types and uses raw scalar values for other types. Override the default with
`codec:` in a `ColumnDefinition`.

To address rows by a business key, pass its stable column IDs to `key`. An explicit key also
works when the table declaration omits the physical primary key. For example,
`user_membership_workspace` can have a generated primary key `user_membership_workspace_id`
and a unique pair of user and workspace IDs. Its table attributes can include this mapping.

```php
attributes: [
    new OptimisticRowMapping(
        key: ['user_id', 'workspace_id'],
        owner: self::MEMBERSHIP_FOREIGN_KEY,
    ),
],
```

The application guarantees that the mapped key is stable and unique across the table,
independently of scope. Ultra does not inspect indexes or query the database to prove uniqueness.
Duplicate keys can make reads ambiguous and cause writes to affect multiple rows. PostgreSQL
inserts and upserts using `ON CONFLICT` require a compatible unique index or constraint on the
mapped key. Deploy it before using the mapping.

Compilation resolves column IDs to physical names. The key must be nonempty and contain
distinct, non-nullable columns with key-compatible codecs. Runtime buffers use the compiled
key for reads, writes, membership and locking. A physical primary key column outside the mapped
key and scope is an ordinary writable column. Omit a database-generated ID from upserts to
preserve the existing ID on conflict. Supply required IDs explicitly when using in-memory
storage, which supports only [simple batched defaults](#included-in-memory-adapter).

Use `new OptimisticRowMapping(owner: 'order_fk')` to select a named foreign key referencing the
complete parent primary key, which must also be its mapped key. Parent and child can use different
write models in the same coordinator.
The foreign key must use immutable child key columns and leave at least one item key column.
For a collection without a declared owner, use `ownerColumns:` with the stable
IDs of its child key columns.

For manual assembly, call `$adapter->compileRowSet($table)` with the merged `TableDefinition`.
Compilation fails if the table has no mapping. For a
foreign-key owner, also pass `schema: $schema` and include the compiled parent and child in the
same coordinator, using their stable table IDs. The returned factory creates a fresh buffer on each
invocation. Compilation prepares the mapping and, for PostgreSQL, the SQL fragments once. Reuse
the bound row set inside its unit of work.

To select the same tables as Symfony, use
`RowMappings::tablesIn()` as in the [IAM example](../../examples/iam/src/Infrastructure/Runtime.php).

```php
use Ultra\MappedTable\RowMappings;

$rowSets = [];
foreach (RowMappings::tablesIn($schema) as $id => $table) {
    $rowSets[$id] = $adapter->compileRowSet($table, schema: $schema)();
}
$unit = new MappedTableUnitOfWork($rowSets, $adapter);
```

The [Symfony workshop example](../../examples/mapped-table-symfony/README.md) generates the
PostgreSQL DDL and compiles the reservation and workshop row sets from one schema.

### Upgrading existing mappings

Choose a mapping for each previously mapped table and each implicit owner. Update the injected
row set and handle types together and rebuild the container. Keep `key`, `scope`, `owner` and
`ownerColumns` on the chosen mapping. Keep foreign keys on the table.

If a decision depended on an increment or a JSONB edit, observe the source column on an
optimistic row and assign the computed value with `setColumn()`. A concurrent change to that
column will reject the flush. For a projection that should apply the operation to the current
stored value at flush, use a batched row. The schema declarations require no SQL migration.

For existing batched callers, submit each complete instruction to the handle.

| Previous Batched call | Current call |
| --- | --- |
| `$row->insert()->setColumns($values)` | `$row->insert($values)` |
| `$row->updateIfPresent()->setColumn('status', $status)` | `$row->update(['status' => $status])` |
| `$row->deleteIfPresent()` | `$row->delete()` |
| `$row->upsert()->setColumns($values)->insertIfAbsent()->setColumns($defaults)` | `$row->upsert($values, onInsert: $defaults)` for disjoint field maps |

Review any reliance on strict updates, strict deletions or cancellation of a pending insert.
Batched updates and deletes succeed on missing rows. A [batched deletion](#deleting-a-batched-row)
can cancel a pending insert. Use optimistic rows for decisions that require presence.

## Row scope

When an ID is globally unique but access also requires an organization, keep the primary key
and declare the additional **physical** columns once on the mapped table.

```php
new TableDefinition(
    'products',
    columns: [
        new ColumnDefinition('id', type: 'text'),
        new ColumnDefinition('organization_id', type: 'text'),
        new ColumnDefinition('name', type: 'text'),
    ],
    primaryKey: ['id'],
    attributes: [new OptimisticRowMapping(scope: ['organization_id'])],
);
```

Every scope column must be distinct, non-null, outside the mapped key and support the
same codecs as keys. No additional unique index is required.

```php
$scope = ['organization_id' => $organizationId];
$product = $products->withKey($productId, scope: $scope);
$row = $product->observe(['name']);
if (null !== $row) {
    $product->setColumn('name', $newName);
}
$names = $products->getMany($ids, ['name'], scope: $scope);
```

The complete address contains the mapped key and scope. You can also supply both
in one named key. Every addressed row requires all of them. A row outside the supplied
scope reads as missing, including in the buffer. A check-only absence protects that
combination when [absent key protection](#protecting-absent-keys) is enabled. The ID can still be taken in another
organization. Attempting to create that ID in another scope with `insert()`, `insertIfAbsent()`
or `upsert()` raises `ConcurrencyException` at flush.

Use one write scope per physical key per batch. While a write is pending, writing the same
mapped key in another scope raises `ConcurrencyException` immediately. A batched deletion
reserves its scope until flush or clear, even when it cancels an insertion. On optimistic rows,
cancelling an insertion frees the ID. Separate observations of absence can coexist.

Inserts take the scope from the key. Column writes cannot change it. PostgreSQL uses
the mapped key as its conflict target and checks the scope on the conflicting row.
Scoped `insertIfAbsent()` and key-only upserts can fire update triggers on a matching row.
Updates and deletes include the scope in their predicates. Batched `update()` and `delete()`
and optimistic `updateIfPresent()` and `deleteIfPresent()` skip rows outside the scope.

Whole-table reconciliation and membership checks are unavailable on scoped tables.
For a collection, explicitly activate both tables with the same scope column names.
Include those columns in direct owner and item keys. The owner foreign key still
references the physical primary key. Applications writing child tables directly must
ensure the referenced parent belongs to the same scope.

The application authorizes the scope values and applies its own filters to manual SQL.
See [StateStore scope](README.md#scoped-states) for object access.

## Coordinated flush

The coordinator orders row sets by foreign keys declared in Ultra Schema between distinct tables
in the same coordinator. For example, if `deliveries.notification_id` references `notifications.id`,
notifications are inserted first even when the delivery key is just `id`. Both tables must be enrolled.
An ordinary foreign key neither activates another row set nor defines a collection. Initially deferred
constraints add no ordering requirement. Assembly rejects cycles in the resulting dependency graph.

An explicit owner dependency always applies, even for an initially deferred constraint. It maps the complete parent key to immutable child key columns of the same PHP
representation. Symfony validates that the parent row sets exist, then emits the dependency order and the
set of referenced definitions in the container. Manual assembly validates the same dependencies and computes
the order when creating the unit of work.

With Symfony, `MappedTableExtension` enrolls one application `MappedTableUnitOfWork` in the composite
registered by `UnitOfWorkExtension`. That coordinator also flushes row sets used in
[projection batches](../projections/README.md#mapped-row-sets-in-symfony). Inject row sets by their Symfony service IDs to prepare operations. In manual assembly, create
the row sets through one adapter and pass them with that adapter to `MappedTableUnitOfWork`. For declared
dependencies and guards, key the map by row set ID. Each buffer belongs to one coordinator.
Call the coordinator through the unit of work or explicitly inside a transaction active on the adapter's resource.

The coordinator tracks initialized row sets for the lifetime of the Symfony container.
Checking for changes, flushing and clearing leave unused services uninitialized.
The compiled dependency order still applies when a child is requested before its parent.
A referenced table remains protected from replacement even if no consumer requests its children.

For each flush, the coordinator takes a snapshot of every pending plan, validates the combined plan and
acquires the query guards before replaying observed queries. It calls its adapter with the complete ordered
plan. The adapter checks membership and check-only row expectations, takes intrinsic locks and enforces
update and delete predicates in the writes. The adapter then uses two phases.

1. Visit children before parents. For optimistic rows, run explicit deletes followed by reconciliation
   cleanup. For batched rows, run the leading sequence of deletes and cleanups, stopping at the first
   insert, upsert or update.
2. Visit parents before children. Apply remaining optimistic writes and replay each remaining batched
   sequence, including later deletes and cleanups. Within a phase, independent batched entries
   can [share a statement](#statement-batching) across intervening writes to other rows.

With only one pending batched table, the adapter can process the entire journal in one phase.
An empty reconciliation requests cleanup even when no child row is buffered. When a parent must be
deleted after its children, submit the child deletions first in the child row set or use separate
flushes in the same transaction. The coordinator preserves per-key order within each batched table. Cross-table order follows
the dependency graph.

Applications request child cleanup explicitly. For existing children
outside the plan, an immediate foreign key can reject the parent deletion. For declared owners, the coordinator rejects a
write or retention of a child whose parent the plan leaves absent. For ordinary foreign keys, the database
checks the values. Moving a reference away from a parent being deleted can require a separate flush
because the parent deletion can precede the update. The coordinator rejects physical replacement of a row in any table
referenced by an ordering dependency, since replacement deletes the row before recreating it.

A successful flush consumes all applied plans together and clears any cancelled insertions from the local view,
including when no storage work was needed. A later rollback undoes durable changes. If the flush fails partway,
the caller rolls back and clears the pending buffers. The transactional unit of work handles both.

## Reading and observing rows

`withKey()` returns the handle for the declared model. It prepares no work until a caller registers an
expectation or a mutation. It immediately validates each key value through its column codec and
stores the resulting `int` or `string` in the handle's `MappedKey`.

### Key normalization

For a single-column key, pass the input value directly. For example, a `date` key accepts a
`DateTimeImmutable` and uses the calendar date in the object's time zone. Arrays passed to `withKey()`
are interpreted as complete keys by column name. If a column's codec accepts an array value, place it
under that column name. You can also supply the complete key as a `MappedKey`. A `MappedRow` accepts
an associative key when constructed and exposes its normalized key as a `MappedKey`.

The built-in integer codec accepts integers and signed decimal strings as keys. For example, `01`
and `1` address the same buffered row. Batched instructions for that row retain their order.
The same key normalization applies
to owners and to expectations on a key column.

### Read one row

The observation examples in this section use optimistic rows. The same reads with `get()`,
`getMany()` and `rowsForOwner()` work on either model.

```php
$line = $lines->withKey(['order_id' => 'o-42', 'line_id' => 'l-7']);
$sku = $line->get(['sku']);
$observed = $line->observe(['sku']);
```

Both methods return `null` when the row is absent. An omitted projection selects all columns, and an
empty list selects only the complete key. A non-empty list selects the named columns. Both methods
see buffered writes and deletions. They omit values that are unknown in this view, such as an unset
column of a pending insert. A known `null` is returned as a column value. A present row with no known
values in the projection returns an empty array.

`get()` only reads. `observe()` performs the same read once and observes presence or absence.
It adds value expectations only for returned non-key columns read from storage, including a stored
`null`. Buffered column values leave existing storage expectations in place. Use `observe([])` to
depend on existence alone.

### Grouped reads

`getMany($keys, $columns)` reads known keys of one table with the same projection and buffered view as
`get()`. It shares a single storage read for keys that need it and registers no expectations. The result
is a list in input order, including repeated keys and `null` for each missing row. An empty input
returns an empty list without reading storage.

Both methods skip storage for keys whose presence and projected values the buffer determines.
An optimistic required assignment supplies both presence and the assigned value. On batched rows,
reads assume strict inserts succeed. An upsert can supply a value without reading storage when
the same value is known on creation and conflict. An update alone still needs to establish
presence. When only batched writes need a lookup, the row set requests the stored inputs that
can still affect the projection. For instance, after copying `note` into `payload`, reading
`payload` needs the old `note` alone. After assigning a literal it needs only a key to check
presence. A grouped read takes the union of the inputs needed by all unresolved keys.
If a hypothetical creation or conflict would fail, a read resolves row presence before surfacing
an error from the applicable path. Only the requested projection is returned.
A preview registers no expectation and may change if
a concurrent writer changes the stored row before flush.

For grouped reads, the row set normalizes an explicit [scope](#row-scope) once per batch.
When all keys sent to PostgreSQL share the same scope, each scope value is bound once
in the query. PostgreSQL uses equality for one distinct key. For multiple keys
with one remaining key column, it binds a typed array with `ANY`. A `VALUES`
join preserves each tuple for composite keys and batches spanning several scopes.

`observeMany($keys, $columns)` performs the same grouped read and applies the observation rules of
`observe()` to the supplied keys. A conflict while preparing the group leaves its new expectations
unapplied.
Use a membership observation or query guard when the decision depends on how the keys were selected.

Use a fresh handle after the buffer is flushed or cleared.

### Read an owner collection

`rowsForOwner($owner, $columns)` returns the owner's rows as `MappedRow` objects with a separate complete key.
Omit `$columns` or pass `null` to return all mapped non-key columns. Pass `[]` for the complete keys alone
with empty `columns` maps. A non-empty projection can explicitly include key columns. The rows reflect
buffered changes, omit unknown values, and preserve known nulls.

After `reconcileForOwner()`, `rowsForOwner()` skips storage when buffered writes determine both
the visible keys and the requested values. This includes an empty collection. `observeKeysForOwner()`
uses the same optimization for keys alone. If a requested value still depends on storage, the
row set reads the owner's rows as usual.

## Batched writes

Each write on a `BatchedRowHandle` submits one complete instruction and returns `void`.
The handle identifies a row. It carries no write mode. Reusing the handle, acquiring a second one
or interleaving keys gives the same row values as submitting the instructions in sequence.
No write needs a preliminary read.

| Instruction | Row absent at this step | Row present at this step |
| --- | --- | --- |
| `insert($values = [])` | Insert | Fail with `ConcurrencyException` if executed |
| `insertIfAbsent($values = [])` | Insert | Keep its values |
| `upsert($values = [], $onInsert = [])` | Insert using initial values and common changes | Apply only the common changes |
| `update($changes)` | Leave absent | Apply changes |
| `delete()` | Leave absent | Delete |

These rules assume a matching [scope](#row-scope) and valid inputs. Empty inserts support key-only
rows. An empty update submits no work. Omitted columns keep their values on update and take their
defaults on insertion. Supplying `null` explicitly writes SQL `NULL` to a nullable column.

By default, `BatchedRowMapping` assumes **independent keys**. The application guarantees
that writes on distinct mapped keys can run in either order with the same final rows.
Submit instructions that would succeed individually in sequence on PostgreSQL. With merging
enabled, the application must also ensure that [merged insert candidates](#inserting-only-absent-rows)
satisfy database constraints, even on conflict. Only the final persisted values should matter
to the application. Intermediate writes, their side effects and the order in which the database
visits different keys can change.

The buffer preserves the logical order of calls. A read between two increments sees the
first increment. If the application copies that result to another key, the second increment
does not change the captured value. At flush the two increments can still combine.

Merging preserves the final rows under this contract. An update before an insert affects only a
row already present at the update. A delete followed by an insert creates a fresh row.
Errors from discarded instructions can disappear. Examples include a duplicate key on a
cancelled insert, an intermediate overflow and an invalid JSONB counter that a later assignment
overwrites. The row set still validates supplied inputs at submission.
Flush uses the [same transaction](#coordinated-flush) for the entire sequence. Compatible instructions
on distinct keys can [share a statement](#statement-batching).

### Merging repeated writes

A batched row set merges compatible writes in memory as they arrive. Buffered reads and flush
use the same compacted instructions. For example, on a simple counter table this loop produces
one relative update by ten. PostgreSQL still reads the current counter at write time.

```php
use Ultra\MappedTable\Increment;

for ($i = 0; $i < 10; ++$i) {
    $stock->withKey($itemId)->update(['units' => new Increment(1)]);
}
```

If the same loop follows `$stock->withKey($itemId)->update(['units' => 10])`, the row set
already knows the base. It can send one `UPDATE` with `20` as the bound value for `units`.
This needs no preliminary read and still leaves a missing row absent.

An `insertIfAbsent()` can also absorb an update. For a table with just a key and a counter,
the following instructions can share one `INSERT … ON CONFLICT DO UPDATE`.

```php
$item = $stock->withKey($itemId);
$item->insertIfAbsent(['units' => 10]);
$item->update(['units' => new Increment(2)]);
$item->update(['units' => new Increment(3)]);
```

Creation writes 15. A conflict adds 5 to the stored counter. A further `insertIfAbsent()`
can be skipped once presence is certain.

A subsequent operation can use an omitted column's [constant default](#included-in-memory-adapter)
on creation. For example, on a nullable JSONB column without an explicit default,
`insertIfAbsent()` followed by an append can create a one-element list or append to the
stored list in one upsert. If the default is a constant list, creation appends to that list.
Explicit SQL `NULL` always starts an append from an empty list.

The merger keeps a calculation in PostgreSQL when its input is a JSONB default containing
a number decoded as a PHP float. This protects the original precision in storage. The
[PHP numeric limits](#included-in-memory-adapter) still apply to buffered reads and in-memory writes.

- A literal assignment can replace an earlier value or calculation on its column.
  For example, updates that each increment a counter and assign a `timestamptz` value to
  `updated_at` can combine the increments and keep the last timestamp. Expressions on other
  columns keep their original inputs. A condition or copy that depends on an intermediate
  result keeps the writes separate unless that result is known.
- With known inputs the row set can evaluate JSONB edits, conditions and
  [custom operations](#custom-column-operations) in memory. An input that PostgreSQL can
  transform, such as a timestamp subject to rounding, keeps the calculation in SQL.
  Indexed text and JSONB can merge. Index checks apply to retained writes.
- Without a known base, compatible increments combine into a single signed delta, including
  increments of the same JSONB property. Consecutive JSONB appends bind one ordered list
  with duplicates intact. Consecutive object merges keep the last value of each property.
  Custom operations can supply a [merge rule](#custom-column-operations).
- Simple upserts can combine when both insert candidates fit the columns. Omitted
  [constant defaults](#included-in-memory-adapter) are supported. An unknown default keeps
  the instructions separate. For consecutive increments with `onInsert`, only the first base
  contributes to creation. A conflict applies the combined increments to the stored value.
  If creation would overflow, the row set keeps separate upserts so a valid conflict path can succeed.
- Each key can combine compatible instructions across any mix of writes to other keys.
  For example, inserting ten items and incrementing a shared total after each insert can
  produce ten inserts and one counter update. A calculation on a stored column can stay
  in an update after an upsert so each row can bind its own operands in a shared statement.
- A [deletion](#deleting-a-batched-row) can discard earlier writes to its key.
  `reconcileForOwner()` ends merging only for that owner's keys. Two increments on an item
  of order A can still combine across a reconciliation of order B. `reconcileRows()` ends
  merging for the entire table.

For example, adding one and then subtracting one from the maximum `integer` can succeed
as a single addition of zero. Two separate writes would fail on the first addition. Every
value actually written must still fit its column. If the combined delta cannot fit a PHP
integer, the row set keeps separate additions to preserve precision.

**Migrating existing projections.** The default mapping now trusts the caller even on tables
with unique indexes, checks, foreign keys, policies or generated defaults. An index on
`email` allows independent updates of a counter. Transferring an email address between
two keys can require releasing it first. Other dependencies include inserting a parent
before its child in the same table, different mapped keys competing for one physical row,
and row policies that change visibility between writes.

Set `attributes: [new BatchedRowMapping(mergeWrites: false)]` on projections that need
these dependencies or intermediate database checks. This retains each call in order.
Edits inside one `RowChanges` still describe a single write. Adjacent writes can still
share SQL when the schema allows it. For dependencies outside the declared schema,
including triggers that modify other rows, use separate flushes in the same transaction.
The buffer cannot predict those changes to other rows.

### Deleting a batched row

With merging enabled, `delete()` discards earlier writes to the same key, even when writes
to other keys intervene. The following examples assume a simple table with known defaults.

| Instructions on one key | Work at flush |
| --- | --- |
| `insert()`, zero or more updates, `delete()` | None |
| `update()`, `delete()` | One delete |
| `insertIfAbsent()` or `upsert()`, then `delete()` | One delete |
| `delete()`, `insert()`, `delete()` | The first delete |
| `delete()`, then more updates or deletes | The first delete |

A successful strict insert implies that the row was absent. Cancelling it leaves no SQL
to run for that key. If the key was actually occupied, the stored row survives and the
duplicate goes undetected. The buffer shows the key as absent until another creation,
flush or clear. Use `mergeWrites: false` to detect the conflict.

A cleanup stops cancellation for every key in its collection, including retained keys.
For example, inserting an item, retaining it in a reconciliation and then deleting it
requires a physical delete. Cleanups and SQL defaults on unrelated keys leave cancellation
available. A cancelled insert consumes no sequence number. If sequence
allocation order matters, or a default reads earlier writes, use `mergeWrites: false`
or supply the generated values explicitly.

### Inserting only absent rows

```php
use Ultra\MappedTable\AppendJsonValue;

$document = $documents->withKey($id);
$document->insertIfAbsent(['status' => 'draft', 'tags' => new AppendJsonValue('imported')]);
$document->update(['last_seen' => $now]);
```

The first instruction supplies initial values only for missing documents. A document created by
another writer before flush keeps its status and tags. The second instruction updates either row.
On an unscoped table PostgreSQL uses `ON CONFLICT DO NOTHING` for `insertIfAbsent()`.

Use `upsert()` to combine creation-only values with changes that apply in either case.

```php
$document->upsert(['status' => 'ready'], onInsert: ['created_at' => $now]);
```

The key, scope and literal `onInsert` values initialize the insert candidate **before** the common
changes. Both can target the same column. A conflict starts the common changes from the current
stored row instead. PostgreSQL can reject the insert candidate before testing for a conflict.
Supply all required values for each candidate, even if an earlier instruction created the row.

An `update()` can change the insert candidate of an earlier `upsert()` or `insertIfAbsent()`
when the buffer combines them. For example, with 100 units in storage, an upsert adding 1
followed by an update subtracting 2 would leave 99 units in sequence. The merged upsert
proposes inserting −1. PostgreSQL rejects that candidate under `CHECK (units >= 0)` before
applying the conflict update. The buffer does not evaluate SQL checks. If the projection
cannot guarantee valid merged candidates, set `mergeWrites: false` on its `BatchedRowMapping`.

### Field maps and ordered changes

Pass a column map or an immutable `RowChanges` to any of the four instructions accepting values.
A map accepts literals, `Column::ref()`, built-in operations and [custom operations](#custom-column-operations).
As in a SQL `SET` list, all map expressions see the same input row.

```php
use Ultra\MappedTable\Column;
use Ultra\MappedTable\RowChanges;

$document->update(['status' => 'ready', 'previous' => Column::ref('status')]);

$document->update(
    new RowChanges()
        ->set('status', 'sent')
        ->set('published_as', Column::ref('status')),
);
```

Here `previous` receives the status from before the first update. In the second,
`published_as` receives `sent`. A `RowChanges` method returns a new description. It can repeat
a column and refer to intermediate values of other columns. Submission validates writable columns,
binds references and captures normalized, detached operands. Constructing the description alone
does no work. Direct copies and comparisons require compatible column types and codecs.

The expressions in one instruction produce one resulting row. A superseded expression may
never be evaluated. Use separate calls and [disable merging](#merging-repeated-writes) when the database
must see each intermediate row.
On creation, a copy or custom operation that needs an unset input must receive it through
`onInsert` or an earlier edit in the same `RowChanges`.

### Incrementing integer columns

```php
use Ultra\MappedTable\Increment;

$stock->withKey($itemId)->upsert(['units' => new Increment($delta), 'event_count' => new Increment(1)]);
```

`Increment` and `RowChanges::increment()` accept signed integer deltas for non-null,
non-key columns mapped with the built-in `IntegerCodec`. On creation an unset count starts
at zero. An assignment or `onInsert` value can supply another starting value. When the base
comes from storage, PostgreSQL adds the delta atomically to the current value at flush.
Buffered reads show the result when the base is known.

### Updating JSONB objects

```php
use Ultra\MappedTable\RowChanges;

$documents->withKey($id)->upsert(
    new RowChanges()
        ->mergeJsonObject('payload', ['status' => 'processed'])
        ->incrementJsonKey('payload', 'attempts', 1),
    onInsert: ['payload' => ['attempts' => 0]],
);
```

Use a `jsonb` column mapped with the built-in `JsonbCodec`. Ensure stored values are JSON objects.
A first merge on an unset insert column initializes an object. Merging into an explicit SQL
`NULL` leaves it null, following PostgreSQL’s `||` operator. `mergeJsonObject()` takes an
associative array or a `stdClass`. It adds or replaces top-level properties and replaces any
supplied nested object in full. A property supplied as PHP `null` becomes JSON null. Use
`(object) []` for an empty object and `(object) ['0' => 3]` for an object with a lone numeric key.

`incrementJsonKey()` treats its key as a literal property name and adds a signed integer delta.
The existing property and result must both be signed 64-bit integers. A missing property, JSON
null, a numeric string, a decimal or an overflow raises an error. Initialize the counter on creation
with an assignment, merge or `onInsert` value. The field-map equivalents are `MergeJsonObject`
and `IncrementJsonKey`. When the base comes from storage, PostgreSQL applies the expressions
to the current document at flush, preserving independent edits to other properties.

### Editing JSONB lists

```php
use Ultra\MappedTable\RowChanges;

$documents->withKey($id)->upsert(
    new RowChanges()
        ->appendJsonValue('tags', 'imported')
        ->addJsonValueIfAbsent('tags', 'review')
        ->removeJsonValue('tags', 'obsolete'),
);
```

Use a `jsonb` column with the built-in `JsonbCodec`. An unset list on insertion or SQL `NULL`
starts as an empty list. Other values must be JSON arrays. Each argument represents one
element, including a nested array, object or PHP `null` (JSON null).

`appendJsonValue()` always appends. `addJsonValueIfAbsent()` appends only if no element is
equal and preserves existing duplicates. `removeJsonValue()` removes every equal element
and keeps the remaining order. Equality compares complete JSONB values, including numeric
equivalence and object properties independent of key order. Maps accept `AppendJsonValue`,
`AddJsonValueIfAbsent` and `RemoveJsonValue`.

### Conditional column writes

```php
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;

$orders->withKey($orderId)->update(
    new RowChanges()
        ->increment('attempts', 1, when: RowCondition::equals('status', 'Draft'))
        ->set('review_required', true, when: RowCondition::atLeast('attempts', 3)),
);
```

All edits in `RowChanges` accept a `when:` predicate, including JSONB edits. Each sees preceding edits
at its position, so an increase from two attempts to three enables review. A false predicate keeps
the target's previous value. The instruction can still fire SQL update triggers.

Combine predicates with `all()` (AND), `any()` (OR) and `not()` (negation). A group requires at
least one condition. For example, flag an order for review when it is still open and either
its priority is high or the retry limit has been reached.

```php
use Ultra\MappedTable\Column;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;

$needsReview = RowCondition::all(
    RowCondition::notEquals('status', 'Closed'),
    RowCondition::any(
        RowCondition::equals('priority', 'High'),
        RowCondition::atLeast('attempts', Column::ref('retry_limit')),
    ),
);
$orders->withKey($orderId)->update(
    new RowChanges()->set('review_required', true, when: $needsReview),
);
```

Each comparison accepts a literal or `Column::ref()` on the right. All parts of a group see
the same row at that edit. Reusing the condition in a later edit sees the intervening changes.

For a batch of similar writes, build the condition once and pass the same object to each
write. The row set can share the expression when it reads unmodified columns and uses
column references or built-in integer, boolean and text literals. Each row still evaluates
the condition against its own values. Mutable literals are captured at each submission.

| Comparison | Accepted inputs | Result with SQL `NULL` |
| --- | --- | --- |
| `equals()`, `notEquals()` | Values supported by the column, including `null` for a nullable column | Two nulls are equal. A null and a non-null value are different. |
| `lessThan()`, `atMost()`, `greaterThan()`, `atLeast()` | Integers on columns mapped with `IntegerCodec` | Always false if either operand is null. Negating the comparison with `not()` then gives true. |

On creation, a comparison with an **unset** operand has an unknown result. Negation keeps
it unknown. A true member settles `any()` and a false member settles `all()`, even if another
member is unknown. Only a true result applies the edit. An explicit `null` uses the rules above.

A skipped assignment leaves an unset target
available for its database default. A skipped first increment supplies zero unless the schema
declares a default. If a conditional assignment leaves a required target without a value or default,
submission throws `LogicException`. Provide a value for that target in the same instruction.
A subsequent instruction sees the inserted row, including nulls and [supported defaults](#included-in-memory-adapter).

### Custom column operations

Implement `ColumnOperation` for a deterministic scalar calculation. For example, on a non-null
integer column this operation keeps the larger of the current value and an incoming minimum.

```php
use Ultra\MappedTable\Column;
use Ultra\MappedTable\MergeableColumnOperation;
use Ultra\MappedTable\PostgresExpression;

final readonly class AtLeast implements MergeableColumnOperation
{
    public function __construct(private int $minimum) {}

    public function operands(string $target): array
    {
        return [Column::ref($target), $this->minimum];
    }

    public static function evaluate(array $values): mixed
    {
        return max($values);
    }

    public static function postgres(array $operands): PostgresExpression
    {
        return PostgresExpression::call('greatest', ...$operands);
    }

    public static function merge(array $previous, array $next): ?array
    {
        return [max($previous[0], $next[0])];
    }
}

$row = $stock->withKey($itemId);
$row->update(['units' => new AtLeast(8)]);
$row->update(['units' => new AtLeast(5)]); // One greatest(units, 8) on a mergeable table.
```

Use the operation in a map or with `RowChanges::apply($column, $operation, when: $condition)`.
Declare every input in `operands()` as a literal, a `Column::ref()`, a built-in operation such as
`new Increment(1)` or another `ColumnOperation`.
Include the target explicitly when its previous value matters. Literals and the result use the
target codec. References use their own codecs. Submission captures the operands so later changes to
the operation instance cannot change the pending write.

`evaluate()` receives evaluated values in declaration order. It runs for insert candidates,
buffered reads and in-memory writes. When all inputs are known, the row set can also call it
at submission and bind its result directly, even without a merge rule. If that calculation
fails, an update can still skip a missing row. `postgres()` receives the corresponding SQL expressions.
Build the result with `PostgresExpression::call()` or `binary()`. Use every operand at least
once. Repeating or reordering operands preserves parameter binding. Keep function names and
operators fixed in trusted application code and pass external data through operands.

The application must keep both implementations deterministic and free of side effects, with
equivalent types, null handling, rounding, overflow and error behavior. Test the operation on
both adapters, including insert candidates and conflicts. The framework cannot prove equivalence.

Implement the optional `MergeableColumnOperation` interface when two applications can be
replaced by one instance of the same calculation. The first declared operand must be
`Column::ref($target)` and the others must be literals. For two operations of the same class
on the same column, `merge()` receives the two normalized, detached lists of literals, excluding
the target. Return a new list of literal operands, or `null` to decline. Keep this method pure.
The replacement must preserve the result for **every** starting value where both calls
succeed. Its output can be merged again. The row set can use this rule within ordered edits
and across compatible writes. For an upsert, it must also be able to compute the creation
result separately. Implement only `ColumnOperation` when there is no safe combination.

## Manual assembly and whole-table membership

Pass a complete mapping to the shared adapter when assembling row sets manually. Use one adapter and
one unit of work, including when the unit of work contains a single row set.

```php
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;

$database = new InMemoryRowDatabase();
$adapter = new InMemoryMappedTableAdapter($database);
$users = new TableDefinition('users', columns: [
    new ColumnDefinition('id', type: 'text'),
    new ColumnDefinition('status', type: 'text'),
], primaryKey: ['id'], attributes: [new OptimisticRowMapping()]);
$table = $adapter->compileRowSet($users)();
$unitOfWork = new MappedTableUnitOfWork(['users' => $table], $adapter);
$database->seedRow('users', 'id', ['id' => 'user-1', 'status' => 'pending']);

$table->withKey('user-1')
    ->expectColumnValue('status', 'pending')
    ->setColumn('status', 'active');

$database->transactional($unitOfWork->flush(...));
```

### Deletion and cancelled inserts

The following cancellation rules apply to optimistic rows. `withKey($key)->delete()` buffers a
conditional deletion, retaining existing column and presence expectations. For batched rows, see
[sequential deletion](#batched-writes).

A deletion cancels a buffered strict insertion and keeps the row absent in the local view until flush or clear.
When only the insertion required absence, the cancellation emits no SQL for that key. Any row already in
storage is left in place.

On optimistic rows, deleting a row without a buffered insertion or absence expectation requires it to exist
at flush. An explicit or observed absence survives cancellation. An observation of the buffered insertion or a
membership expectation that delegates checking its key to the insertion's row plan also retains the
absence check. Deleting an expected-absent row without a pending insertion checks that absence and
rejects a competing creation.

### Whole-table membership

An unscoped row set without owner columns supports `reconcileRows(iterable $rows)` for a whole table.
Supply `MappedRow` values. Preparation reads no storage. The new membership is visible in
`withKey()->get()` immediately. An empty set requests deletion of every row. Explicit writes can
subsequently add or remove keys. `clear()` discards pending reconciliations.

Batched cleanup and upserts follow the same [ordered rules as owner collections](#defined-row-sets-and-owner-collections).
Each reconciliation executes in place and may remove rows added to storage before its cleanup.

On optimistic rows, successive reconciliations supersede earlier membership and discard writes to
removed rows. Unspecified columns on retained rows and existing expectations are preserved.
Repeated keys merge their supplied columns in input order, with the last supplied value winning.
Reconciliation registers no new expectations. An earlier `expectSameRowKeys()` rejects concurrent
membership changes. A key expectation registered after reconciliation checks the local membership
without replacing any earlier committed expectation.

### Updates and deletes when present

These examples use optimistic rows. For batched rows, use [`update()` and `delete()`](#batched-writes).

```php
$rows->withKey($key)->updateIfPresent()->setColumn('status', 'archived');
$rows->withKey($key)->deleteIfPresent();
```

`updateIfPresent()` returns a handle whose column writes update an existing row only. `deleteIfPresent()` requests deletion by key. Both operations buffer
their work without reading storage. The write at flush determines whether the row exists. A row deleted
before the write is skipped, and a row created before the write can be affected.

Column writes to the same key merge into one update. If any edit requires presence, an update without
a subsequent creation instruction fails on a missing row, regardless of call order.

On optimistic rows, explicit expectations still apply. In the unit-of-work view, an optional
update changes the values of a present row and leaves an absent row absent. A pending insertion accepts
the new values, and an optional deletion can cancel that insertion. An insertion after an optional
deletion replaces any stored row at that key. A subsequent `upsert()` preserves the replacement,
so omitted columns do not retain their previous values. An optional deletion also preserves the presence requirement
of a pending strict update or deletion.

### Expectations and the unit-of-work view

These operations require an `OptimisticRowMapping`.

Row reads expose the unit of work's view with buffered changes applied. Expectations address that same view.

- a value, presence or row key decided by a buffered change is checked immediately, and a mismatch throws `ConcurrencyException` right away;
- the rest comes from storage and becomes a condition checked by the adapter at flush.

So a caller can read a row, expect what it read and write it, even when an earlier operation in the same unit of work already changed that row. A stale copy read before that change is rejected. Order matters: `expectColumnValue('status', 'pending')->setColumn('status', 'active')` guards the committed value, while expecting `status` after setting it checks the buffered value.

If a strict update supplies the observed values, the observation still relies on the row existing.
A later reconciliation can discard that update, but the presence check survives. Observing a value
supplied by an upsert does not require the row to exist beforehand.

Row expectations count as pending changes and are checked at flush. For a row without writes, the row set
produces a check-only plan (`RowUpdatePlan::MODE_EXPECT`, `writes()` is false). An update that sets each column
to its expected value also produces a check-only plan.

`withKey($key)->expectPresent()` checks presence without comparing columns. Buffered writes satisfy it locally;
otherwise the committed row must exist at flush. A buffered deletion or a conflicting absence expectation is
rejected immediately. This also guards states whose mapping contains only their identifier.

`expectSameRowKeys(...)` keeps its first committed expectation. Keys whose presence was decided by buffered
changes at observation time appear in that membership entry's `ignoredRowKeys`. Their row plans guard them.

## Adapter contract

One `Ultra\MappedTable\MappedTableAdapter` binds table configurations to its storage resource. Row sets
use it for committed reads and the unit of work uses it to acquire cooperative guards. The unit of work
verifies the active transaction for every non-empty flush and passes the adapter all
pending plans by physical table in dependency order. The adapter owns the execution phases and table-level
storage operations.

Committed reads return mutable values detached from storage and other rows. Each observation also records
an independent snapshot for its optimistic expectation.

The immutable types under `Ultra\MappedTable\Plan` describe the row operations and membership entries.
Optimistic row sets sort their plans by key. Each membership entry carries its owner key (or
`null` for the whole table), expected and ignored keys, and final retained keys when reconciled.
A batched `RowSetUpdatePlan` carries a [compacted journal](#merging-repeated-writes) in `ordered`.
The journal preserves the order of changes on each key. A membership entry removes unlisted keys at that point. Each supplied row
follows as an upsert. The `rowUpdates` and `memberships` lists alone lose this interleaving.

Row plans carry relative deltas in `increments` and absolute assignments in `setColumns`.
`MODE_INSERT_IF_ABSENT` applies these only on creation. Upserts with computed assignments
carry their insert-side results in `initialValues` and their conflict-side calculations in
`expressions`. The PostgreSQL adapter can [share a conflict calculation](#statement-batching)
across distinct keys.
`allowMissing` permits zero matches when updating or deleting the stored row.

`flush()` consumes applied row plans, checked expectations and membership reconciliation after success, following
the [unit-of-work contract](../transactions/README.md#core-contract). Later reads use storage without the consumed
overlay; register fresh expectations for a new decision. An empty flush does not call the adapter.

The caller opens and completes the transaction on the adapter's resource.

For locally constructed projection row sets, see the
[projection persistence](../projections/README.md#projection-persistence).

### Protecting absent keys

Set `protectAbsentKeys: true` when a decision depends on a row staying absent and may finish
without creating it. For example, an order can proceed only if the customer has no entry in
`blocked_customers`. Declare the option on that table's `OptimisticRowMapping`.

```php
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;

new TableDefinition(
    'blocked_customers',
    columns: [new ColumnDefinition('customer_id', type: 'text')],
    primaryKey: ['customer_id'],
    attributes: [new OptimisticRowMapping(protectAbsentKeys: true)],
);
```

The final plan for each key determines whether the option is required.

| Operation on a missing key | Requires `protectAbsentKeys: true`? |
| --- | --- |
| `get()` | No. A plain read registers no expectation. |
| `expectAbsent()->insert()` | No. The unique mapped key enforces the insertion's absence requirement. |
| `expectAbsent()` or `observe()` without a subsequent write | Yes. The adapter must check absence at flush. |
| `expectAbsent()->insert()->delete()` | Yes. Cancelling the insertion leaves the explicit expectation in place. |

With the default `false`, both included adapters throw `LogicException` at flush if the final plan
contains a check-only absence. With `true`, they check the key and throw `ConcurrencyException` if
the row has appeared. You can inspect `updatePlan()` before validation in either case.

Manual assembly and Symfony compile the same setting. Use it consistently across processes for
each physical table. When PostgreSQL writers can overlap, every writer that can create a row must
participate in the [locking protocol](#check-only-expectations), even if it never checks absence itself.

## Included In-Memory Adapter

`Ultra\MappedTable\InMemoryMappedTableAdapter` provides a lightweight adapter for tests and local execution.

It delegates storage to `Ultra\MappedTable\InMemoryRowDatabase`, which exposes a DBAL-like transaction API:

- `beginTransaction()`
- `commit()`
- `rollBack()`
- `isTransactionActive()`

Writes are applied directly to the in-memory tables, `commit()` simply closes the transaction, and `rollBack()` restores the snapshot captured at `beginTransaction()`.

For batched creations the adapter and the read view decode simple schema defaults, including
signed integer literals, booleans, single-quoted strings and quoted JSON on JSONB columns.
A `::jsonb` cast on a text column requires PostgreSQL to format the result.
JSONB numbers are subject to PHP integer and floating-point precision.
An omitted nullable column without another default is absent from the creation preview.
A later instruction reads it as SQL `NULL`. An explicit null is visible immediately.
For batched inserts and upserts the in-memory adapter checks required columns without a default
before resolving a conflict, including for `insertIfAbsent()`. It raises `LogicException` for
a missing required value. PostgreSQL reports the underlying constraint violation through DBAL.
The in-memory adapter does not evaluate arbitrary SQL defaults, triggers or other database constraints.
Supply values explicitly when a projection needs a generated value to behave identically in memory.

## PostgreSQL Adapter

When `doctrine/dbal` is installed, you can use `Ultra\MappedTable\PostgresMappedTableAdapter`:

```php
use Ultra\MappedTable\PostgresMappedTableAdapter;

$adapter = new PostgresMappedTableAdapter($connection);
$table = $adapter->compileRowSet($definition)();
```

The adapter validates the key declaration before creating the buffer. Declare the actual SQL type and
collation of each mapped key column in Schema. PostgreSQL keys use the compatible built-in codecs
for `integer`, `bigint`, `uuid`, `date`, `text`, or `varchar`. Remove a custom key codec to use the default.
For text and varchar keys, use the database default collation, a UTF-8 database and a connection
configured for UTF-8. These settings are the application's responsibility. A table that needs a
different key collation can use a UUID key for Mapped Table.
For `date` keys, keep the connection's `DateStyle` set to `ISO`, the PostgreSQL default.

### Concurrent membership checks

The Postgres adapter checks expected column values with `IS NOT DISTINCT FROM`, so `null` expectations are handled correctly.
Optimistic row-set key expectations acquire transaction-scoped advisory locks.
For owner-scoped expectations, PostgreSQL handles up to 256 owners per batch, subject to the bind parameter
limit. It first acquires the owner locks in plan order, then reads the complete row keys for those owners
in a separate statement. Under `READ COMMITTED` the read takes its snapshot after any wait for those locks.

### Statement batching

`PostgresMappedTableAdapter` uses the same PostgreSQL storage for both mappings. The default
Batched mapping relies on [caller-guaranteed independence](#batched-writes). Optimistic
uses its sorted plan within each [flush phase](#coordinated-flush). For Optimistic and
Batched with `mergeWrites: false`, the compiler checks the declared constraints, indexes,
keys and policies before allowing adjacent writes to share SQL.

| Decision | Guarantee |
| --- | --- |
| Share a SQL statement | Each physical key occurs at most once. Writes need compatible SQL and must preserve each row's operands and expectations. |
| Evaluate an unknown default | Ordered plans isolate insert candidates that need an unknown default, even on conflict. Independent writes can share SQL without preserving allocation order. |
| Move a write past another key | Only Batched can do this, within one phase, with merging enabled and no scope. Every write stays after earlier writes to its own key. |

For example, an update of the status on A, an increment on B and an update of the status
on C can run as two statements on an independent batched table. Supplying the same columns
in a different order does not by itself split a batched statement. To release a unique
seat on A before assigning it to B, declare the unique index and disable merging.
PostgreSQL chooses the order in which a single statement visits its rows.

When reordering is disabled, eligible writes can only group with their immediate neighbors.
The adapter bounds the number of encoded expression parameter sets held for reordering
to 256 at a time. A shared conflict calculation counts once. The size in bytes depends on
the values supplied.

Compatible literal or simple increment upserts
can share a statement. Computed upserts on distinct keys can share one `ON CONFLICT` when
the SQL and all bound operands of the conflict calculation are identical. Each row still has
its own insert candidate. Scoped computed upserts execute individually so a scope conflict
is detected before another calculation runs.

For batches of at least 64 upserts with keys and built-in integer or text values, the adapter
can bind one typed array per column and read the candidates with `unnest`. Other shapes use
`VALUES`. A single `unnest` pairs array elements by position, keeping composite keys and
their scope columns together.

When multiple instructions remain for the same key, the adapter can reuse the prepared statement
when the SQL stays the same.

Shared calculations can be reused within one assignment. Expressions that may fail stay in the
`CASE` branches that need them. Deeply interdependent branches can duplicate SQL. The renderer
raises `LengthException` after 65,535 expanded nodes per assignment to bound that cost.
PostgreSQL also imposes its own limits on statement depth and bound parameters.

Updates must agree on written columns, expectations and SQL expression shapes.
Inserts can share a statement across different column lists. PostgreSQL uses `DEFAULT` for
columns omitted by a row, and binds an explicit `null` as SQL `NULL`. Batches with different column lists
contain up to 256 inserts, subject to the bind parameter limit.
Explicit deletes share a statement even when their expectations compare different columns. Each row
keeps its own predicates. Batches with absolute updates, conditional expressions or conditional deletes
are capped at 256 rows and at the PostgreSQL bind parameter limit. The limit for batches of unconditional
[relative increments](#incrementing-integer-columns) is the bind parameter limit. The adapter
uses the per-row parameter budget when splitting batches, even when it later shares parameters.
Each batched update receives one source row per PostgreSQL key. Identical increments share one
`bigint` delta per column. When only the keys vary, updates and unconditional deletes bind one
array per key column. Other updates use `UPDATE … FROM (VALUES …)` with typed parameters. For
custom SQL types and explicit collations, a column expression supplies the type and collation.
Column precision and length still apply when PostgreSQL assigns the result to the target column.

Reconciliation can clean up several independent owners in one `DELETE`. Each owner contributes its own scope and
complete retained set to the statement. A batch groups up to 256 owners subject to the bind parameter budget.
When the mapping permits reordering, cleanups for distinct owners can precede their combined upserts.
If a cleanup depends on an earlier write to that owner, the adapter keeps the cleanup in place.
A whole-table cleanup always separates the surrounding writes.

A mismatch on a write that requires a particular row count raises `ConcurrencyException`.
Zero affected rows are valid for batched updates and deletes. Roll back the transaction on
conflict, since other rows in the batch may already have been written. PostgreSQL fires statement-level
triggers once per statement and chooses the order in which a statement visits its rows. See the
[flush benchmark](mapped-table-postgres-benchmark.md).

### Check-only expectations

Present rows with check-only expectations are checked in one `SELECT ... FOR SHARE` per table and stay locked
against concurrent writers until the transaction ends.

With [`protectAbsentKeys: true`](#protecting-absent-keys), check-only absence expectations take a shared
transaction-scoped advisory lock on the key. Writes that can create a previously absent row take an
exclusive advisory lock on the same key. Multiple transactions can check the same absence concurrently,
and a creation waits for the checks to finish. The adapter acquires these locks in one statement per table,
ordered by hash, before checking absence.
Use `READ COMMITTED` so the check sees inserts committed while it waited for the lock. A later flush that creates
a previously checked key in the same transaction upgrades its lock, which can deadlock with another upgrade.

With `protectAbsentKeys: false`, writes skip these advisory locks.

`updatePlan()` exposes a detached snapshot
for inspection. Optimistic row sets in a coordinated unit of work can participate in
[compiled query guards](query-guards.md#mappedtable-query-guards). The coordinator acquires these guards and
replays the recorded queries before checking and applying the writes. The persistence locks described above
are managed by the adapter.

### Concurrent projection writes

`BatchedRowMapping` has no `singleWriter` option. Remove that argument when migrating.
Batched writes preserve dependencies within the journal and use [statement batching](#statement-batching)
without sorting the table's writes to coordinate lock acquisition with other transactions.
The same transaction requirement and strict insert checks apply to retained instructions.

The application owns coordination between writers, including replay, cleanup and direct SQL.
Parallel workers can write independent keys. Serialize conflicting collection replacements
by owner. Under `READ COMMITTED`, two workers replacing an empty collection with different
items can both commit and leave the union of their lists without a deadlock. Disabling merging
does not impose a common lock order. If a deadlock occurs, retry the entire transaction
from fresh state.

Optimistic tables keep their sorted plans, expectations and locks in the same unit of work.
[Ordered flush](../adr/0003-defer-transactions-to-ordered-flush.md) reduces deadlock risk,
but concurrent transactions can still deadlock.

### Column types

When deriving a row set from Schema, the following SQL declarations select built-in codecs. The table shows their non-null PHP values.

| Schema declaration or PostgreSQL spelling | PHP representation |
| --- | --- |
| `ColumnType::Text`, `text` | `string` |
| `varchar`, `varchar(n)`, `character varying` | `string` with the declared character limit |
| `ColumnType::Int32`, `integer`, `int`, `int4` | `int` in the 32-bit signed range |
| `ColumnType::Int64`, `bigint`, `int8` | `int` |
| `ColumnType::Boolean`, `boolean`, `bool` | `bool` |
| `uuid` | `string` |
| `date` | Date string |
| `timestamp`, `timestamp without time zone` | Local date and time string |
| `timestamptz`, `timestamp with time zone` | Date and time string with a UTC offset |
| `text[]`, `uuid[]`, `integer[]`, `int[]`, `int4[]` | PHP list of elements of the corresponding scalar type or `null` |
| `jsonb` | Decoded JSON value |

A nullable column accepts PHP `null` for SQL `NULL`. Codecs prepare buffered values, encode SQL parameters,
and decode database results. The built-in integer, text, varchar, UUID and date codecs support keys.
UUID keys use a canonical lowercase spelling, including in collection keys and buffered updates.
Date keys accept calendar dates from year `0001` through `9999` in year-month-day order. The buffer
normalizes `2026-3-7` and `2026-03-07` to the same key, `2026-03-07`.

UUID columns accept strings and `Stringable` values, including Symfony UUIDs. For column values, date
and timestamp codecs accept strings and `DateTimeInterface`. Mapped Table converts date objects to `YYYY-MM-DD`
and timestamp objects to SQL date and time strings with microseconds. A `timestamp` keeps the object's local time.
A `timestamptz` includes the object's offset. Non-key date and timestamp strings are kept as written.
PostgreSQL interprets those strings and applies column precision. Committed reads return the spelling
provided by PostgreSQL, which depends on the session settings.

Both timestamp types accept an [`Instant`](../time/README.md#storing-an-instant) directly.
The default codec truncates its fractional seconds to the declared precision (0–6, default 6)
before buffering writes and expectations. It writes UTC with a `Z` suffix for `timestamptz`
and without an offset for `timestamp`.

```php
use Ultra\Time\Instant;

$instant = Instant::parse('2026-05-25T12:34:56.987654+02:00');
$row->setColumn('accepted_at', $instant);
// timestamp(0) stores 2026-05-25 10:34:56
// timestamp(3) stores 2026-05-25 10:34:56.987
// timestamptz(3) receives 2026-05-25T10:34:56.987Z
```

For `timestamp` without time zone, readers must interpret values written from an `Instant` as UTC.
To preserve local date and time fields, pass a [`PlainDateTime`](../time/README.md#local-dates-and-times).
The codec truncates the fraction to the column precision without applying a timezone.
For example, `2026-03-29T02:59:59.987654` becomes `2026-03-29 02:59:59.987` in a `timestamp(3)`.
Reads still return strings. A `timestamptz` column rejects `PlainDateTime` because it has no offset.

Buffered expectations recognize equivalent UUID spellings. ISO timestamps with seconds compare by
local date and time. ISO `timestamptz` strings with explicit offsets compare by instant.
Other date and time strings compare as written in the buffer and in the in-memory adapter.
PostgreSQL evaluates committed expectations using SQL equality. Use the observed value for an
expectation that depends on SQL rounding or the database session's timezone.

A `jsonb` column accepts lists, associative arrays, `stdClass` objects, strings, booleans, and finite
PHP integers or floats. Objects decode as associative arrays when those arrays encode back to objects.
Use `stdClass` for objects such as `{}` or `{"0":"a"}`, whose PHP arrays would encode as lists.
Use `Ultra\Schema\JsonNull::Value` for JSON `null` at the root. Inside a JSON document, use PHP
`null` for JSON `null`. JSON object property order is ignored in comparisons. List order matters.
JSON numbers follow PHP's native JSON decoding and encoding, so large integers and precise decimals
can be rounded. Numbers used in optimistic observations must round-trip at PHP's configured
serialization precision. Otherwise, flushing the observation can report a conflict.

```php
$schema = new SchemaDefinition([
    new TableDefinition('acceptances', columns: [
        new ColumnDefinition('id', type: ColumnType::Uuid),
        new ColumnDefinition('accepted_at', type: SqlType::timestampWithTimeZone(precision: 3)),
        new ColumnDefinition('evidence', type: ColumnType::Jsonb, nullable: true),
    ], primaryKey: ['id'], attributes: [new OptimisticRowMapping()]),
]);
$acceptances = $adapter->compileRowSet($schema->table('acceptances'))();
```

### Column codecs

Declare a codec on its `ColumnDefinition`. Two columns of the same SQL type can use different
codecs. In standalone PHP, supply a configured instance. In Symfony, a column can refer to a codec
by service ID to preserve its injected dependencies in the compiled container.

```php
new ColumnDefinition('attributes', type: 'jsonb', codec: AttributesCodec::class);
```

A `ColumnCodec` normalizes non-null application input and can override `encode()`, `decode()`
and `equivalent()`. Normalization must accept the codec's own output and detach mutable values
from caller-owned objects. PostgreSQL uses normalization to detach non-scalar decoded values.
A codec can return `true` from `decodesDetachedValues()` when every result of `decode()` already owns
its mutable contents. The default comparison uses strict PHP equality. A key codec opts in
with `supportsKeys()` and must produce a stable integer or string for each database identity.
A codec may declare its normalized PHP representation with `representation()` for StateStore
validation.

## SQL inspection

The [standalone SQL inspection example](../../examples/mapped-table-sql/README.md) assembles an adapter and
a unit of work with one row set, captures its pending plan and traces PostgreSQL through an opt-in DBAL middleware. It
includes scenarios for grouped writes, check-only observations and optimistic conflicts, with isolated
temporary data and automatic cleanup. The example owns setup, authoring and report instructions; the storage
and transaction contracts remain unchanged.

`SqlInspectionTest` compares the PostgreSQL driver trace against
[versioned flush snapshots](../../src/StoredState/Tests/MappedTable/Snapshots/). They show completed SQL
and transaction calls in order, with each bound value and its driver type. The snapshot renderer adds
line breaks to the parameterized SQL for readability. Fixture setup, verification queries and elapsed times
are outside the snapshot. The tests also check the rows persisted or restored by the transaction.
The cases cover ordinary inserts, upserts, assignments, increments, deletes, JSONB edits and rollback
after an optimistic conflict. The [conditional updates](../../src/StoredState/Tests/MappedTable/Snapshots/conditional-updates.sql.txt)
show how compatible updates share a statement across increments on independent keys.

After an intentional change to the flush SQL, regenerate the snapshots against the development database
and review the diff.

```bash
UPDATE_MAPPED_TABLE_SQL_SNAPSHOTS=1 bin/phpunit src/StoredState/Tests/MappedTable/SqlInspectionTest.php
```

## Test ownership and maintenance

The [initialization benchmark](../../src/StoredState/Tests/MappedTable/Benchmark/initialization.php)
measures a fresh compiled container, coordinator resolution, key handles, a pending-change
check, an empty flush and a clear. It runs without opening a database connection. Run
`php -d memory_limit=1G src/StoredState/Tests/MappedTable/Benchmark/initialization.php . 100`
from the repository root. Replace `.` with another installed checkout to compare revisions.
Choose 10, 100 or 1000 tables. Each run requests 0%, 1%, 5% and 100% of the tables,
rounding up to whole tables, and reports the median time per cycle over nine batches.

Each suite owns one guarantee and its cases. Tests are not grouped by implementation class or physical table.
The shared fixture sets up storage, performs independent committed reads and cleans up transactions; it contains
no assertions or model of the expected behavior. Common persistence cases use a backend data provider so the
same scenario exercises the in-memory and Postgres adapters.

| Guarantee | Suite | Cases |
| --- | --- | --- |
| Scoped access preserves global primary-key uniqueness | [ScopeTest](../../src/StoredState/Tests/MappedTable/ScopeTest.php) | Buffered visibility, scoped absence, immutable columns, conflicting writes and rollback. |
| Definitions compile to shared, adapter-backed row sets with inferred representations | [DefinedRowSetsTest](../../src/StoredState/Tests/MappedTable/DefinedRowSetsTest.php) | Dumped container, shared adapter and schema-derived SQL. |
| Symfony and manual assembly select mapped Schema tables and their owners | [SchemaRowSetCompilationTest](../../src/StoredState/Tests/MappedTable/SchemaRowSetCompilationTest.php) | Static fragments, service aliases, explicit owner mappings, mixed write models, per-table absence checks, duplicate mappings and invalid key declarations. |
| Application codecs bind to individual columns | [ColumnCodecRegistrationTest](../../src/StoredState/Tests/MappedTable/ColumnCodecRegistrationTest.php) | Standalone and Symfony bindings, raw values beside a configured codec, and unknown column names. |
| Supported values round-trip with matching key and expectation semantics | [ColumnValueRoundTripTest](../../src/StoredState/Tests/MappedTable/ColumnValueRoundTripTest.php) | UUID keys and object inputs, timestamp comparisons and precision, arrays and JSONB values. |
| Reads expose the unit-of-work view without changing storage | [BufferedViewTest](../../src/StoredState/Tests/MappedTable/BufferedViewTest.php) | Committed projections and structured rows, minimal stored inputs, shared owner and direct overlays, check-only observations. |
| Batched statements preserve successful sequential results and roll back failed writes | [BatchedReplayTest](../../src/StoredState/Tests/MappedTable/Sequential/BatchedReplayTest.php) | Compare final rows and errors of executed instructions with the [independent SQL reference](../../src/StoredState/Tests/MappedTable/Sequential/README.md). |
| Ordered plans respect dependencies across keys | [PostgresWriteOrderingTest](../../src/StoredState/Tests/MappedTable/PostgresWriteOrderingTest.php) | Unique value transfers, generated sequence numbers and defaults that read prior writes. |
| Insert candidates satisfy required columns before conflict handling | [BatchedInsertCandidateTest](../../src/StoredState/Tests/MappedTable/BatchedInsertCandidateTest.php) | Inserts, upserts and insert-if-absent on present and missing keys, defaults and creation-only fields. |
| Column operations use declared inputs and bind expressions on both adapters | [ColumnOperationTest](../../src/StoredState/Tests/MappedTable/ColumnOperationTest.php) | References, detached operands, nested inputs, invalid operations and optional merging. |
| Long JSONB append sequences preserve order and can be released safely | [JsonAppendTest](../../src/StoredState/Tests/MappedTable/JsonAppendTest.php) | Ordered edits, separate updates and subprocess checks for flush and clear. |
| Batched updates affect only rows present at their step and preserve condition inputs | [BatchedCompositionTest](../../src/StoredState/Tests/MappedTable/BatchedCompositionTest.php) | Mixed updates, merged and separate range checks, snapshots, lists and nested conditions in the buffer and after flush. |
| Composed conditions see the row at their edit | [RowConditionTest](../../src/StoredState/Tests/MappedTable/RowConditionTest.php) | Reuse across keys, mutable operands, nested predicates, integer boundaries, column references, explicit nulls and unset insert operands in both adapters. |
| Writes have distinct insert, update, upsert, replacement and deletion semantics | [WriteSemanticsTest](../../src/StoredState/Tests/MappedTable/WriteSemanticsTest.php) | Preservation of unspecified values, conflicts, multiple deletions, replacement expectations, cancellation and merging. |
| Optimistic expectations protect the values, presence and membership a decision observes | [OptimisticConcurrencyTest](../../src/StoredState/Tests/MappedTable/OptimisticConcurrencyTest.php) | Local versus committed expectations, immediate conflicts, check-only flushes, absence checks in the final plan, concurrent insertions/deletions and first-expectation retention. |
| Reconciliation sets membership for its owner or the whole table | [MembershipReconciliationTest](../../src/StoredState/Tests/MappedTable/MembershipReconciliationTest.php) | Late rows, empty and successive sets, duplicate keys, retained columns, earlier expectations and later explicit operations. |
| Declared query guards protect decisions against affected coordinated writes | [QueryGuardTest](../../src/StoredState/Tests/MappedTable/QueryGuardTest.php) | Direct writes, changing guard values, empty reconciliations, consolidation, strict replay and PostgreSQL participation. |
| Coordinated flush orders explicit child deletions and parent creation atomically | [FlushCoordinationTest](../../src/StoredState/Tests/MappedTable/FlushCoordinationTest.php) | Composite owner keys, immediate foreign keys, checks before writes, rollback and reuse, one active transaction. |
| Preparation, flush, clear and transactions retain their separate responsibilities | [FlushLifecycleTest](../../src/StoredState/Tests/MappedTable/FlushLifecycleTest.php) | Preparation without I/O, sorted immutable snapshots, check-only writes, successive flushes consuming completed work, complete cleanup, external rollback and in-memory transaction snapshots. |
| Complete keys and owner keys address independent rows and collections | [KeyIsolationTest](../../src/StoredState/Tests/MappedTable/KeyIsolationTest.php) | Composite keys, scalar and Stringable shortcuts, canonical integer and date addresses, distinct UTF-8 spellings and invalid addresses. |
| Persisted column values survive encoding and decoding | [ColumnValueRoundTripTest](../../src/StoredState/Tests/MappedTable/ColumnValueRoundTripTest.php) | Text/UUID/integer arrays, escaping and nulls, JSON, dates, booleans, single and multiple writes and optimistic typed comparisons. |
| Persistence observations hold competing writers until their transaction ends | [PersistenceLockingTest](../../src/StoredState/Tests/MappedTable/PersistenceLockingTest.php) | Two Postgres connections, shared absence locks, insert/upsert/update contention, release, transaction requirements and per-table activation. |
| SQL traces show the PostgreSQL execution guarantees and distinguish scenario work from setup | [SqlInspectionTest](../../src/StoredState/Tests/MappedTable/SqlInspectionTest.php) | Compacted increments, shared calculations, array parameters, grouping across independent keys, optimistic observation locks, executed prefixes, rollback, setup/work failures, cleanup, repeated runs and CLI status. |

Add or change a case in the suite owning its guarantee. A new file needs a distinct guarantee, rather than a
new implementation class. Use another dataset for a different input or failure mode of the same guarantee;
do not duplicate a scenario for each adapter. Buffer-only rules use the in-memory fixture. Backend behavior
such as SQL types, unchanged row versions and locking requires Postgres cases.

Use [development verification](../development.md#tests) for setup and execution, and the
[refactoring checks](../development.md#refactoring-tests) before removing or adding cases. Coverage metadata
changes are not evidence of newly exercised behavior; coverage and mutation scores complement the contract review.

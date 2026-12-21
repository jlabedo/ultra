# Mapped Table

Choose one write model per table. Both buffer changes until the same `MappedTableUnitOfWork`
flushes them through one adapter on one storage resource.

| Schema attribute | Shared service | Handle returned by `withKey()` | Use for |
| --- | --- | --- | --- |
| `BatchedRowMapping` | `BatchedRowSet` | `BatchedRowHandle` | Projections that compose writes without first reading a row. Only this model accepts `singleWriter`. |
| `OptimisticRowMapping` | `OptimisticRowSet` | `OptimisticRowHandle` | Decisions based on observed data, StateStore and query guards. Only this model accepts `protectAbsentKeys`. |

Both models support `get()`, `getMany()`, owner reads, reconciliation, `insert()`, `upsert()`,
`updateIfPresent()`, absolute assignments and strict or optional deletion. Both can batch SQL.
Only optimistic rows expose observations and explicit expectations, including membership checks.
Only batched rows expose `insertIfAbsent()`, increments, JSONB edits and `when:` conditions.

| Task | Start with | Check before flush |
| --- | --- | --- |
| Map a table | [Schema compilation](#compile-row-sets-from-schema) or [manual assembly](#manual-assembly-and-whole-table-membership) | Declare the full immutable key and [column codecs](#column-codecs). |
| Reconcile a collection | [Owner keys](#defined-row-sets-and-owner-collections) | Observe membership if concurrent inserts or deletions must invalidate the decision. |
| Protect a read | [Row observations](#reading-and-observing-rows) or [query guards](query-guards.md) | Enable [absence checks](#protecting-absent-keys) for missing keys that may remain check-only. |
| Compose writes | [Insert if absent](#inserting-only-absent-rows), [increments](#incrementing-integer-columns), JSONB [objects](#updating-jsonb-objects) and [lists](#editing-jsonb-lists), or [conditions](#conditional-column-writes) | Check missing-row behavior and operation order. |
| Implement storage | [Adapter contract](#adapter-contract) and [coordinated flush](#coordinated-flush) | Keep checks and writes in the same transaction. |
| Investigate PostgreSQL | [Key requirements](#postgresql-adapter), [batches](#statement-batching) and [SQL inspection](#sql-inspection) | Verify the actual statements and rollback path. |

## Defined row sets and owner collections

A row set uses the declared columns and defaults to the table's complete primary key. SQL types select the default
[codecs](#column-codecs). Unrecognized SQL types use scalar values in the driver's representation.
Each nullable column accepts null. Keys normalize to a non-null integer or string. Use a key codec
when the same database identity has several application representations. Row writes assign only
non-key columns. A value supplied by a database default becomes available after persistence.

The owner columns, when present, identify one collection for each complete owner key in the child table's
column names. They leave at least one further key column for the item. Reads by owner and direct writes by
complete row key use the same buffer.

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
In a batched row set, calling `insertIfAbsent()` on an excluded key retains it. A row already in storage
keeps its values and a missing row receives the supplied defaults. This also applies to whole-table reconciliation.
A reconciliation validates all supplied rows before modifying the buffer. Different owner keys are disjoint.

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
storage, which does not evaluate database defaults.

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
organization. Inserting that ID or upserting it under a different scope raises
`ConcurrencyException` at flush. While a write is pending, attempting another write to that mapped
key in a different scope raises `ConcurrencyException` immediately. Cancelling an
insertion frees the ID. Separate observations of absence can coexist.

Inserts take the scope from the key. Column writes cannot change it. PostgreSQL uses
the mapped key as its conflict target and checks the scope on the conflicting row.
Even an upsert with only key columns may fire update triggers on a matching row.
Updates and deletes include the scope in their predicates. The optional
`updateIfPresent()` and `deleteIfPresent()` skip rows outside the scope.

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
update and delete predicates in the writes. Explicit deletes and reconciliation cleanup run in
child-before-parent order, followed by other writes in parent-before-child order. Within each row set,
explicit deletes precede cleanup so they can validate their conditional predicates. An empty reconciliation
requests cleanup even when no child row is buffered.

Applications request child cleanup explicitly. For existing children
outside the plan, an immediate foreign key can reject the parent deletion. For declared owners, the coordinator rejects a
write or retention of a child whose parent the plan leaves absent. For ordinary foreign keys, the database
checks the values. Moving a reference away from a parent being deleted can require a separate flush
because deletes run before updates. The coordinator rejects physical replacement of a row in any table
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
and `1` address the same buffered row and produce one row plan. The same key normalization applies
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
For example, after a required assignment, reading just the assigned column needs no query.
An optional update still needs to check presence. Reading a relative update needs its stored
base unless a preceding assignment already supplied it.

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

## Inserting only absent rows

Available on `BatchedRowHandle`.

```php
$documents->withKey($id)
    ->insertIfAbsent()
    ->setColumn('status', 'draft')
    ->appendJsonValue('tags', 'imported');
```

`insertIfAbsent()` buffers initial values for the key. An existing row keeps all its values,
even if another writer creates it before flush. A read of those columns returns the stored
values when present and the candidate values otherwise. Use `insert()` to require absence.
After `insertIfAbsent()`, a direct `delete()` behaves like `deleteIfPresent()`. It removes
a row that exists at flush and tolerates a missing row. This also applies when an optional update
or an upsert precedes the insert defaults. A prior required update still requires a stored row.

After a strict `insert()`, a replacement or a required update, `insertIfAbsent()` skips the defaults.
The buffer validates their arguments without evaluating increments or JSON edits against the pending row.
For example, `insert()->setColumn('status', 'active')->insertIfAbsent()->setColumn('status', 'new')`
keeps `active`. To initialize a list only on creation, call `insertIfAbsent()->appendJsonValue(...)`.
Reversing the calls makes the append a required update.

Earlier `updateIfPresent()` edits apply only to an existing row. A subsequent strict `insert()` discards
those edits because it requires absence. With `insertIfAbsent()`, `upsert()` or reconciliation, the edits
apply to the stored row and supply no initial values for a new row. The insert candidate still needs
values for required columns without defaults. These rules also apply across handles for the same key.
If an optional edit fails validation, the buffer keeps its previous values and write mode.

After `upsert()`, use `insertIfAbsent()` to restrict subsequent assignments to the insert
candidate. Earlier assignments still apply on conflict. A subsequent `upsert()` or
column edit through `updateIfPresent()` applies to either branch, including a new row with
its defaults. For example, the following write preserves the original creation date on conflict.

```php
$documents->withKey($id)
    ->upsert()
    ->setColumn('status', 'ready')
    ->insertIfAbsent()
    ->setColumn('created_at', $now);
```

For a standalone unscoped `insertIfAbsent()`, PostgreSQL uses `ON CONFLICT DO NOTHING`.
As for a scoped key-only upsert, it checks the scope on conflict and can fire update triggers.
A conflicting scope raises `ConcurrencyException`.

## Incrementing integer columns

Available on `BatchedRowHandle`.

```php
$stock->withKey($itemId)
    ->upsert()
    ->incrementColumn('units', $delta)
    ->incrementColumn('event_count', 1);
```

`incrementColumn()` accepts signed integer deltas for non-null, non-key columns mapped with
`IntegerCodec`. Schema supplies this codec for integer and bigint columns. A direct definition
must supply the codec and declare nullability with `nullable`, listing any nullable columns.

The buffer accumulates deltas for each row and column without reading storage. A plain increment
requires an existing row at flush, like a plain column update. With `upsert()`, the accumulated delta
is the initial value for an absent row and is added atomically to the current value on conflict.
Explicit inserts and replacements also initialize incremented columns from zero. A later
`setColumn()` replaces earlier deltas for that column. An increment after an assignment adds to
the assigned value. Deletion discards pending deltas. Reconciliation keeps deltas for unspecified
columns of retained rows and discards them for excluded rows.

`get()`, `getMany()` and owner reads show the incremented value when the base is known. When no stored row
exists, an upsert shows the initial value and a plain increment leaves the value unknown.

The default PostgreSQL mode batches compatible consecutive writes in flush order. Its upsert checks
the insertion candidate against the applicable table constraints, even when a conflicting row
exists and the updated row would pass those constraints. For example, a negative delta for a
column with `CHECK (units >= 0)` can be applied with a plain increment when the resulting value
satisfies the check.

## Updating JSONB objects

Available on `BatchedRowHandle`.

```php
$documents->withKey($id)
    ->mergeJsonObject('payload', ['status' => 'processed'])
    ->incrementJsonKey('payload', 'attempts', 1);
```

Both methods require a `jsonb` column mapped with the built-in
`JsonbCodec`. The caller is responsible for ensuring the column contains a JSON object.
A plain update requires a stored row at flush. `updateIfPresent()` skips an absent row.

After `insert()`, both methods operate on the document buffered for insertion, including when
called through another handle for the same key. A first merge on an unset column supplies the
initial object explicitly, so the insert uses that value instead of a database default.
An increment requires a key initialized by an earlier assignment or merge. A replacement
uses the same rules for its new document. For an upsert that can also update a stored row, use
`setColumn()` to supply a complete document.

`mergeJsonObject()` takes an associative array or a `stdClass` representing an object. It adds
or replaces properties at the top level, preserves other properties and replaces a supplied nested
object in full. A property supplied as PHP `null` is stored as JSON null. Use `(object) []` for
an empty object and `(object) ['0' => 3]` for an object with a lone numeric key.

`incrementJsonKey()` treats its key as a literal property name and adds a signed integer delta.
The existing property and the result must both be signed 64-bit integers. A missing property,
JSON null, a numeric string, a decimal or an overflow raises an error. Initialize a counter
explicitly by assigning its starting value in a merge.

Writes compose in call order. Buffered reads show the result. PostgreSQL applies the operations
together in the row update against the current document at flush, so independent writers can
accumulate increments and preserve each other's edits to distinct keys. A later `setColumn()`
replaces the pending result.

## Editing JSONB lists

Available on `BatchedRowHandle`.

```php
$documents->withKey($id)
    ->upsert()
    ->appendJsonValue('tags', 'imported')
    ->addJsonValueIfAbsent('tags', 'review')
    ->removeJsonValue('tags', 'obsolete');
```

Use a `jsonb` column with the built-in `JsonbCodec`. An unset list on insertion or SQL `NULL`
starts as an empty list. Other values must be JSON arrays. Each argument represents one
element, including a nested array, object or PHP `null` (JSON null).

`appendJsonValue()` always appends. `addJsonValueIfAbsent()` appends only if no element is
equal and preserves existing duplicates. `removeJsonValue()` removes every equal element
and keeps the remaining order. Equality compares complete JSONB values, including numeric
equivalence and object properties independent of key order.

Edits run in call order against the current list at flush. A plain update requires a row and
`updateIfPresent()` skips missing rows. Assigning the column replaces earlier edits.

## Conditional column writes

Available on `BatchedRowHandle`.

`setColumn()` and `incrementColumn()` accept a `when:` predicate on any exposed column of the same row.
Each predicate sees the preceding buffered writes to that row. A false predicate preserves the target
column's value at that point. A later assignment can replace a conditional result while leaving
earlier predicates that used that result intact.

```php
use Ultra\MappedTable\RowCondition;

$orders->withKey($orderId)
    ->incrementColumn('attempts', 1, when: RowCondition::equals('status', 'Draft'))
    ->setColumn('review_required', true, when: RowCondition::atLeast('attempts', 3));
```

`RowCondition::equals()` accepts values supported by the tested column, including `null` on nullable
columns. `RowCondition::atLeast()` accepts integer thresholds on columns mapped with `IntegerCodec`.
An ordered comparison to a stored null is false. An increment still requires a non-null integer
target outside the key.

Conditional writes require no preliminary read. They work with updates, `updateIfPresent()`,
`insert()`, `insertIfAbsent()`, replacements and `upsert()`. On creation, predicates see the key
and earlier assignments or increments. A predicate on an unset input is false. A skipped
assignment leaves an unset target available for its database default. If a first conditional
increment is skipped, the insert candidate uses zero unless the schema declares a default.

If a conditional assignment or an earlier optional edit targets a non-null column without
a declared default, supply a value for that column on the insert branch. Both adapters
reject an incomplete candidate with `LogicException` during plan preparation, even when
the row already exists. A later assignment in the same batch can supply the missing value
before the plan is prepared.

For an upsert, PostgreSQL evaluates the conflict branch against the current stored row in the
same statement. For reconciliation, a supplied value supersedes a conditional assignment
to that column. Deletion or exclusion from reconciliation discards pending conditional assignments.

Reads reflect conditional results when their inputs are known. They read any required source columns
and return the requested projection.

At flush PostgreSQL applies the complete row update in one statement using the current stored values.
A conditional assignment can still cause an SQL update when its predicate is false. Updates with
the same expression shape can share a statement and use their own parameter values.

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

`withKey($key)->delete()` buffers a conditional deletion, retaining existing column and presence expectations.

### Deletion and cancelled inserts

On batched rows, a pending creation can satisfy the presence requirement of `delete()`.
The buffer tracks the outcome for an initially missing row and for an initially present row without
reading storage. The table shows what happens when the final operation is `delete()`.

| Earlier batched writes | Initially missing | Initially present |
| --- | --- | --- |
| None or only an optional update | Conflict | Delete |
| Required update, even with subsequent insert defaults | Conflict | Delete |
| Strict insert | Cancel | Cancel and leave the stored row untouched |
| Upsert, reconciliation retaining this key, or insert if absent | Stay absent | Delete |
| Optional deletion followed by creation | Stay absent | Delete |
| Strict deletion followed by creation | Conflict | Delete |

For example, `deleteIfPresent()->insertIfAbsent()->setColumn('status', 'new')->delete()` leaves the
key absent in either case. Changing the first call to `delete()` keeps the original presence requirement.
A final `deleteIfPresent()` also preserves any presence requirement of an earlier strict deletion or update.

A deletion cancels a buffered strict insertion and keeps the row absent in the local view until flush or clear.
When only the insertion required absence, the cancellation emits no SQL for that key. Any row already in
storage is left in place.

On optimistic rows, deleting a row without a buffered insertion or absence expectation requires it to exist
at flush. An explicit or observed absence survives cancellation. An observation of the buffered insertion or a
membership expectation that delegates checking its key to the insertion's row plan also retains the
absence check. Deleting an expected-absent row without a pending insertion checks that absence and
rejects a competing creation.

### Whole-table membership

A row set without owner columns supports whole-table membership operations.
`expectSameRowKeys(...)` buffers an optimistic expectation that the table's row-key set has not changed before
`flush()`. Row sets with owner columns use `expectSameRowKeysForOwner()` and `reconcileForOwner()`.

`reconcileRows(iterable $rows)` accepts desired `MappedRow` values, upserts their supplied columns and deletes
rows missing from that set across the table at flush. Preparing reconciliation does not read storage.
The desired membership is reflected immediately in `withKey()->get()` alongside buffered column changes.
An empty set clears the table at flush. Successive calls supersede earlier membership and discard writes to
removed rows.
Unspecified columns on retained rows and existing optimistic expectations are preserved. Repeated keys merge their supplied columns in input order, with the last supplied
value winning. Reconciliation does not register new optimistic expectations. Without prior expectations, it
imposes the saved membership, removing rows added to storage before the flush deletion. An earlier
`expectSameRowKeys()` still rejects concurrent membership changes. A key expectation registered after
reconciliation checks the local membership without replacing any earlier committed expectation. Later explicit
row writes can add or remove keys from the reconciled set. `clear()` discards the reconciliation.

### Updates and deletes when present

```php
$rows->withKey($key)->updateIfPresent()->setColumn('status', 'archived');
$rows->withKey($key)->deleteIfPresent();
```

`updateIfPresent()` returns a handle whose column writes update an existing row only. `deleteIfPresent()` requests deletion by key. Both operations buffer
their work without reading storage. The write at flush determines whether the row exists. A row deleted
before the write is skipped, and a row created before the write can be affected.

Column writes to the same key merge into one update. A column write directly through the handle
returned by `withKey()` requires the row to exist for the entire update, regardless of call order.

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
Multi-writer row sets sort these plans by key. Each membership entry carries
its owner key (or `null` for the whole table), the expected and ignored keys, and the final retained keys
when reconciliation was requested. An empty retained set removes all rows covered by the entry.
Row plans carry relative deltas in `increments` and absolute assignments in `setColumns`.
`MODE_INSERT_IF_ABSENT` applies these only on creation. Upserts with computed assignments
carry their insert-side results in `initialValues` and their conflict-side calculations in
`expressions`. Such upserts execute individually.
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
In the default multi-writer mode, row-set key expectations acquire transaction-scoped advisory locks.
For owner-scoped expectations, PostgreSQL handles up to 256 owners per batch, subject to the bind parameter
limit. It first acquires the owner locks in plan order, then reads the complete row keys for those owners
in a separate statement. Under `READ COMMITTED` the read takes its snapshot after any wait for those locks.

### Statement batching

Consecutive updates with the same ordered lists of written and expected columns and the same SQL
expression shapes can share a statement. A change of shape starts a separate batch.
Consecutive inserts can share a statement across different column lists. PostgreSQL uses `DEFAULT` for
columns omitted by a row, and binds an explicit `null` as SQL `NULL`. Batches with different column lists
contain up to 256 inserts, subject to the bind parameter limit.
Explicit deletes share a statement even when their expectations compare different columns. Each row
keeps its own predicates. Batches with absolute updates, conditional expressions or conditional deletes
are capped at 256 rows and at the PostgreSQL bind parameter limit. The limit for batches of unconditional
[relative increments](#incrementing-integer-columns) is the bind parameter limit. Each batched
`UPDATE … FROM (VALUES …)` receives one source row per PostgreSQL key from the buffer. The adapter
casts parameters using the declared built-in types and binds increment deltas as `bigint`. For
custom SQL types and explicit collations, a column expression supplies the type and collation.
Column precision and length still apply when PostgreSQL assigns the result to the target column.

Reconciliation can clean up several owners in one `DELETE`. Each owner contributes its own scope and
complete retained set to the statement. A batch groups up to 256 owners subject to the bind parameter budget.

A mismatch between planned and affected rows raises `ConcurrencyException`. Roll back the transaction on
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

### Single-writer mode

When the application serializes all writes to the PostgreSQL table, declare
`attributes: [new BatchedRowMapping(singleWriter: true)]` on its `TableDefinition`.
Manual assembly and Symfony use the same setting.

Within each flush phase and table, PostgreSQL groups compatible operations across the entire buffer, regardless
of the order in which the caller supplied their columns. Inserts can share a batch across column lists, and
explicit deletes share batches with their individual predicates. A replacement batch deletes its rows, then
inserts the replacements. The PostgreSQL batching limits above also apply in this mode.
Any dependency on the execution order of targets in a phase, such as a trigger or unique constraint, requires
separate flushes in the same transaction. The coordinator applies the usual parent-child order between tables.

A single-writer table still requires a transaction and enforces strict insert, update and deletion
preconditions. Optimistic tables in the same unit of work keep their usual checks and locks.
In-memory row sets accept the same definition and use their usual execution path.

The caller owns writer exclusivity for the full read and write operation, including direct SQL, other
coordinators and maintenance operations. Use the default mode when writes to the table can overlap.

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
    ], primaryKey: ['id']),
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
The cases cover ordinary inserts, upserts, assignments, increments and deletes, conditional batching in
both writer modes, and rollback after an optimistic conflict.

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
| Reads expose the unit-of-work view without changing storage | [BufferedViewTest](../../src/StoredState/Tests/MappedTable/BufferedViewTest.php) | Committed projections and structured rows, shared owner and direct overlays, check-only observations. |
| Writes have distinct insert, update, upsert, replacement and deletion semantics | [WriteSemanticsTest](../../src/StoredState/Tests/MappedTable/WriteSemanticsTest.php) | Preservation of unspecified values, conflicts, multiple deletions, replacement expectations, cancellation and merging. |
| Optimistic expectations protect the values, presence and membership a decision observes | [OptimisticConcurrencyTest](../../src/StoredState/Tests/MappedTable/OptimisticConcurrencyTest.php) | Local versus committed expectations, immediate conflicts, check-only flushes, absence checks in the final plan, concurrent insertions/deletions and first-expectation retention. |
| Saved membership supersedes earlier membership for its owner or the whole table | [MembershipReconciliationTest](../../src/StoredState/Tests/MappedTable/MembershipReconciliationTest.php) | Late rows, empty and successive sets, duplicate keys, retained columns, earlier expectations and later explicit operations. |
| Declared query guards protect decisions against affected coordinated writes | [QueryGuardTest](../../src/StoredState/Tests/MappedTable/QueryGuardTest.php) | Direct writes, changing guard values, empty reconciliations, consolidation, strict replay and PostgreSQL participation. |
| Coordinated flush orders explicit child deletions and parent creation atomically | [FlushCoordinationTest](../../src/StoredState/Tests/MappedTable/FlushCoordinationTest.php) | Composite owner keys, immediate foreign keys, checks before writes, rollback and reuse, one active transaction. |
| Preparation, flush, clear and transactions retain their separate responsibilities | [FlushLifecycleTest](../../src/StoredState/Tests/MappedTable/FlushLifecycleTest.php) | Preparation without I/O, sorted immutable snapshots, check-only writes, successive flushes consuming completed work, complete cleanup, external rollback and in-memory transaction snapshots. |
| Complete keys and owner keys address independent rows and collections | [KeyIsolationTest](../../src/StoredState/Tests/MappedTable/KeyIsolationTest.php) | Composite keys, scalar and Stringable shortcuts, canonical integer and date addresses, distinct UTF-8 spellings and invalid addresses. |
| Persisted column values survive encoding and decoding | [ColumnValueRoundTripTest](../../src/StoredState/Tests/MappedTable/ColumnValueRoundTripTest.php) | Text/UUID/integer arrays, escaping and nulls, JSON, dates, booleans, single and multiple writes and optimistic typed comparisons. |
| Persistence observations hold competing writers until their transaction ends | [PersistenceLockingTest](../../src/StoredState/Tests/MappedTable/PersistenceLockingTest.php) | Two Postgres connections, shared absence locks, insert/upsert/update contention, release, transaction requirements and per-table activation. |
| SQL traces show the PostgreSQL execution guarantees and distinguish scenario work from setup | [SqlInspectionTest](../../src/StoredState/Tests/MappedTable/SqlInspectionTest.php) | Single-writer batching, optimistic observation locks, executed prefixes, rollback, setup/work failures, cleanup, repeated runs and CLI status. |

Add or change a case in the suite owning its guarantee. A new file needs a distinct guarantee, rather than a
new implementation class. Use another dataset for a different input or failure mode of the same guarantee;
do not duplicate a scenario for each adapter. Buffer-only rules use the in-memory fixture. Backend behavior
such as SQL types, unchanged row versions and locking requires Postgres cases.

Use [development verification](../development.md#tests) for setup and execution, and the
[refactoring checks](../development.md#refactoring-tests) before removing or adding cases. Coverage metadata
changes are not evidence of newly exercised behavior; coverage and mutation scores complement the contract review.

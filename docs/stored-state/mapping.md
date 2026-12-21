# Stored-state mapping

Read when changing state attributes, identifiers, embedded values or collections. For load, observation and save semantics, use the [state-store contract](README.md).

## Mapping

Mark state classes with `#[Ultra\StateStore\Attribute\State(...)]` and one identifier property with `#[Ultra\StateStore\Attribute\StateId]`.

Use the stable Schema table ID in `#[State(tableId: ...)]` for both roots and collection items.
Every state and collection item requires an explicit `OptimisticRowMapping`.
For a table with ID `orders` and SQL name `sales_orders`, declare
[`attributes: [new OptimisticRowMapping()]`](mapped-table.md#compile-row-sets-from-schema) on the table
and `#[State(tableId: 'orders')]` on the state. Renaming the SQL table leaves the state
declaration unchanged. Column mappings still refer to physical column names.

When upgrading, rename the named argument `table:` to `tableId:` on `#[State]`.
Positional calls such as `#[State('orders')]` keep the same syntax.
Replace physical table names that differ from their IDs and rebuild the container.
Regenerate serialized state and collection metadata, which now use `tableId` in place of `tableName`.

`StateRowSets` takes a PSR-11 container keyed by Schema table ID. Symfony supplies a service locator restricted to the mapped states and their collections.
For manual assembly, pass the same row sets used by the coordinator through
`new StateRowSets(new InMemoryRowSetContainer($rowSets), $unitOfWork)`.
See the [IAM assembly](../../examples/iam/src/Infrastructure/Runtime.php).

Column names default to snake_case: `acceptedAt` becomes `accepted_at`, and `HTTPStatus` becomes `http_status`.
This applies to scalar identifiers, composite identifier components, ordinary properties and embedded fields,
including collection items. Existing snake_case names are retained. Explicit `StateColumn`, `StateId::column`
and `StateId::columns` overrides retain their spelling; embedded prefixes are prepended literally.
Use `#[Ultra\StateStore\Attribute\StateColumn('column_name')]` when a property should target a different column name.

```php
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateColumn;
use Ultra\StateStore\Attribute\StateId;

#[State(tableId: 'orders')]
final readonly class OrderState
{
    public function __construct(
        #[StateId]
        public string $orderId,
        #[StateColumn('status')]
        public string $orderStatus,
        public ?string $note,
    ) {}
}
```

## Owner collections

Map a collection to a separate row set with `#[Ultra\StateStore\Attribute\StateCollection(...)]`.
StateStore maps collection items to keyed rows and delegates their reconciliation to `OptimisticRowSet`.
The parent state key is combined with each item's own key. Owner columns inherit the parent's physical key mapping by default and can be overridden with `ownerColumns`. Item identities are relative to their owner. Load items through the parent state.

Saving a collection buffers its desired membership and mapped values without reading storage.
At flush, reconciliation writes those values and removes other rows for that owner.
Use `observe()`, `observeMany()` or `load()` followed by `expect()` before changes to protect the
original membership and optimistic item values. With `load()` alone, a save can overwrite
concurrent edits and remove newly added items.
For owner deletion and collection cleanup, use the [deletion contract](README.md#deletion).

```php
use Ultra\StateStore\Attribute\StateCollection;
use Ultra\StateStore\Attribute\StateColumn;

#[State(tableId: 'order_lines')]
final readonly class OrderLineState
{
    public function __construct(
        #[StateId]
        public string $lineId,
        #[StateColumn(optimistic: false)]
        public string $sku,
        public int $quantity,
    ) {}
}

#[State(tableId: 'orders')]
final readonly class OrderWithLinesState
{
    /**
     * @param list<OrderLineState> $lines
     */
    public function __construct(
        #[StateId]
        public string $orderId,
        public string $status,
        #[StateCollection(
            itemClass: OrderLineState::class,
        )]
        public array $lines,
    ) {}
}
```

In this example, a concurrent change to `quantity` invalidates the observation even when the caller
only changes the order's status. A change to `sku` alone passes the check. The column remains
readable and writable, so saving the order can overwrite a concurrent SKU change. If every item
column is excluded or the item has only an identifier, the collection check covers membership alone.

When upgrading, rebuild the Symfony container or regenerate manually cached collection metadata
to include the item's `optimisticColumnSet`.

An identifier remains one logical value even when it spans several columns:

```php
final readonly class AcceptanceId
{
    public function __construct(
        public string $identityId,
        public string $termsId,
    ) {}
}

#[State(tableId: 'terms_acceptances')]
final readonly class AcceptanceState
{
    public function __construct(
        #[StateId]
        public AcceptanceId $id,
        public \DateTimeImmutable $acceptedAt,
    ) {}
}
```

Mapper Compiler resolves whether the identifier normalizes to one scalar or a flat object shape.
Symfony compilation respects the Mapper [`as_value` resource option](../mapping/README.md#symfony-resource-options)
for identifiers and column values. `column` and `columns` only override conventional column names. Composite components must normalize to `int|string`.

Date properties use [Mapper's date representation](../mapping/README.md#dates). For native PostgreSQL timestamps,
use a temporal codec on the mapped column, or derive the [default codec from Schema](mapped-table.md#column-types).

Each physical table has one coordinated row set with a complete canonical key. Every StateStore view of
that table uses the same key columns and shares the row set's buffer. The [Symfony integration](symfony.md#services-and-state-discovery)
checks that the state identifier matches the [mapped key](mapped-table.md#compile-row-sets-from-schema)
during compilation. When you override the primary key with `OptimisticRowMapping(key: ...)`, you guarantee
the uniqueness of the chosen columns.

## Embedded value objects

`#[StateEmbedded]` keeps a value object in the state model while flattening its
properties into columns. The embedded object must be non-null and must not have
an identity, collection, or nested embedded mapping.

```php
use Ultra\StateStore\Attribute\StateEmbedded;

final readonly class Address
{
    public function __construct(
        public string $street,
        public string $postalCode,
    ) {}
}

#[State(tableId: 'orders')]
final readonly class OrderState
{
    public function __construct(
        #[StateId]
        public string $orderId,
        #[StateEmbedded(prefix: 'shipping_')]
        public Address $shippingAddress,
    ) {}
}
```

This maps `shippingAddress` to `shipping_street` and
`shipping_postal_code`. Embedded columns participate in the usual optimistic
expectations.

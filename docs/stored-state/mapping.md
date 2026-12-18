# Stored-state mapping

Read when changing state attributes, identifiers, embedded values or collections. For load, observation and save semantics, use the [state-store contract](README.md).

## Mapping

Mark state classes with `#[Ultra\StateStore\Attribute\State(...)]` and one identifier property with `#[Ultra\StateStore\Attribute\StateId]`.

Use the stable Schema table ID in `#[State(tableId: ...)]` for both roots and collection items.
For example, a table declared with ID `orders` and SQL name `sales_orders` uses
`#[MapTable(tableId: 'orders')]` and `#[State(tableId: 'orders')]`. Renaming the SQL table or changing
the row set's Symfony service ID leaves these declarations unchanged. Column mappings still
refer to physical column names.

When upgrading, rename the named argument `table:` to `tableId:` on both attributes.
Positional calls such as `#[State('orders')]` and `#[MapTable('orders')]` keep the same syntax.
Replace physical table names that differ from their IDs and rebuild the container.
For manual assembly, key `StateRowSets` by table ID and regenerate serialized state and collection
metadata, which now use `tableId` in place of `tableName`. See the [IAM assembly](../../examples/iam/src/Infrastructure/Runtime.php).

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
StateStore maps collection items to keyed rows and delegates their reconciliation to `MappedRowSet`.
The parent state key is combined with each item's own key. Owner columns inherit the parent's physical key mapping by default and can be overridden with `ownerColumns`. Item identities are relative to their owner. Load items through the parent state.

Saving a collection buffers its desired membership without reading storage. At flush, existing expectations
are checked before applying writes and removing other rows for that owner. Without expectations, the saved
collection takes precedence over rows added to storage before the flush deletion. Use `observe()`, or `load()`
followed by `expect()` before changes, to protect the original membership; `load()` alone registers no expectation.
For owner deletion and collection cleanup, use the [deletion contract](README.md#deletion).

```php
use Ultra\StateStore\Attribute\StateCollection;

#[State(tableId: 'order_lines')]
final readonly class OrderLineState
{
    public function __construct(
        #[StateId]
        public string $lineId,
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
that table uses the same key columns and shares the row set's buffer. The key must be backed by a unique
constraint in PostgreSQL. The [Symfony integration](symfony.md#services-and-state-discovery) verifies the
mapping during compilation.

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

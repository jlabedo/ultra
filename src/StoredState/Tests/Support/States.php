<?php

declare(strict_types=1);

namespace Ultra\StateStore\Tests;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateCollection;
use Ultra\StateStore\Attribute\StateColumn;
use Ultra\StateStore\Attribute\StateEmbedded;
use Ultra\StateStore\Attribute\StateId;

#[State(tableId: 'orders')]
final readonly class OrderState
{
    public function __construct(
        #[StateId(column: 'order_id')]
        public string $orderId,
        #[StateColumn('status')]
        public string $orderStatus,
        #[StateColumn]
        public ?string $note,
    ) {}

    public function withOrderStatus(string $orderStatus): self
    {
        return new self($this->orderId, $orderStatus, $this->note);
    }
}

#[State(tableId: 'orders')]
final readonly class OrderIdentityState
{
    public function __construct(
        #[StateId(column: 'order_id')]
        public string $orderId,
    ) {}
}

#[State(tableId: 'orders')]
final readonly class OrderUnwatchedState
{
    public function __construct(
        #[StateId(column: 'order_id')]
        public string $orderId,
        #[StateColumn('status', optimistic: false)]
        public string $status,
    ) {}
}

#[State(tableId: 'orders')]
final readonly class OrderStatusView
{
    public function __construct(
        #[StateId(column: 'order_id')]
        public string $orderId,
        #[StateColumn('status')]
        public string $status,
    ) {}

    public function withStatus(string $status): self
    {
        return new self($this->orderId, $status);
    }
}

#[State(tableId: 'order_lines')]
final readonly class OrderLineState
{
    public function __construct(
        #[StateId]
        public string $lineId,
        #[StateColumn]
        public string $sku,
        #[StateColumn]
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
        #[StateColumn('status')]
        public string $status,
        #[StateCollection(itemClass: OrderLineState::class)]
        public array $lines,
    ) {}
}

final readonly class ShippingAddress
{
    public function __construct(
        public string $street,
        #[StateColumn('zip')]
        public string $postalCode,
    ) {}
}

final readonly class AcceptanceId
{
    public function __construct(
        public string $identityId,
        public string $termsId,
    ) {}
}

#[State(tableId: 'terms_acceptances')]
final readonly class TermsAcceptanceState
{
    public function __construct(
        #[StateId]
        public AcceptanceId $acceptanceId,
        public string $acceptedAt,
    ) {}
}

#[State(tableId: 'default_terms_acceptances')]
final readonly class ConventionTermsAcceptanceState
{
    public function __construct(
        #[StateId(columns: ['termsId' => 'DocumentVersion'])]
        public AcceptanceId $acceptanceId,
    ) {}
}

final readonly class ConventionAddress
{
    public function __construct(
        public string $postalCode,
        public string $URLLabel,
    ) {}
}

#[State(tableId: 'conventional_names')]
final readonly class ConventionState
{
    public function __construct(
        #[StateId]
        public string $recordId,
        public string $HTTPStatus,
        #[StateColumn('DisplayName')]
        public string $displayName,
        #[StateEmbedded(prefix: 'shipping_')]
        public ConventionAddress $address,
    ) {}
}

final readonly class CompositeOrderId
{
    public function __construct(
        public string $tenantId,
        public string $orderNumber,
    ) {}
}

final readonly class CompositeLineId
{
    public function __construct(
        public string $sku,
        public string $variant,
    ) {}
}

#[State(tableId: 'composite_order_lines')]
final readonly class CompositeLineState
{
    public function __construct(
        #[StateId(columns: ['sku' => 'line_sku', 'variant' => 'line_variant'])]
        public CompositeLineId $lineId,
        public int $quantity,
    ) {}
}

#[State(tableId: 'composite_orders')]
final readonly class CompositeOrderState
{
    /** @param list<CompositeLineState> $lines */
    public function __construct(
        #[StateId(columns: ['tenantId' => 'tenant_id', 'orderNumber' => 'order_number'])]
        public CompositeOrderId $orderId,
        #[StateCollection(itemClass: CompositeLineState::class)]
        public array $lines,
    ) {}
}

#[State(tableId: 'orders')]
final readonly class OrderWithShippingAddressState
{
    public function __construct(
        #[StateId(column: 'order_id')]
        public string $orderId,
        #[StateEmbedded(prefix: 'shipping_')]
        public ShippingAddress $shippingAddress,
    ) {}
}

#[State(tableId: 'counters')]
final readonly class CounterState
{
    public function __construct(
        #[StateId]
        public int $id,
        public int $count,
    ) {}
}

#[State(tableId: 'archived_counters')]
final readonly class ArchivedCounterState
{
    public function __construct(
        #[StateId]
        public int $id,
        public int $count,
    ) {}
}

#[State(tableId: 'projects')]
final readonly class ProjectState
{
    /** @param list<TaskState> $tasks */
    public function __construct(
        #[StateId]
        public string $projectId,
        #[StateColumn('tenant')]
        public string $organizationId,
        public string $title,
        #[StateCollection(itemClass: TaskState::class)]
        public array $tasks,
    ) {}
}

#[State(tableId: 'tasks')]
final readonly class TaskState
{
    public function __construct(
        #[StateId]
        public string $taskId,
        public string $title,
    ) {}
}

#[State(tableId: 'projects')]
final readonly class IncompleteProject
{
    public function __construct(
        #[StateId]
        public string $projectId,
    ) {}
}

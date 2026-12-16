<?php

declare(strict_types=1);

namespace Delivery;

use Ultra\Events\Attribute\DomainIdentifier;
use Ultra\Events\Attribute\Event;
use Ultra\Events\EventsExtension;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\Attribute\MapTable;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Mapper_Bundle\MapperExtension;
use Ultra\MessageHandling\Attribute\SelfHandler;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageHandlingExtension;
use Ultra\PersonalData\Erase;
use Ultra\PersonalData\InMemoryPersonalDataStorage;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Record;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData\SubjectErased;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;
use Ultra\StatefulMessageHandling\StatefulMessageHandlingExtension;
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;
use Ultra\StateStore\StateStore;
use Ultra\StateStore_Bundle\StateStoreExtension;
use Ultra\Testing\UltraLight;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWorkExtension;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final readonly class Address
{
    public function __construct(
        public string $street,
    ) {}
}

#[Event('delivery.destination_changed')]
final readonly class DestinationChanged
{
    /** @param Reference<Address> $address */
    public function __construct(
        #[DomainIdentifier('customer')]
        public string $customerId,
        public Reference $address,
    ) {}
}

#[State(table: 'deliveries')]
final readonly class DeliveryState
{
    /**
     * @param Reference<Address> $address
     * @param Reference<array{code: string}>|null $access
     */
    public function __construct(
        #[StateId]
        public string $customerId,
        public Reference $address,
        public ?Reference $access = null,
    ) {}
}

final readonly class ChangeDestination
{
    public function __construct(
        public string $customerId,
        public Address $address,
    ) {}

    /** @return array{Record<Address>, DeliveryState, DestinationChanged} */
    #[SelfHandler]
    #[DecisionHandler]
    public function decide(?DeliveryState $current): array
    {
        // Loading the current delivery guards the replacement against concurrent changes.
        $address = new Record(new Subject('customer', $this->customerId), 'address', $this->address);

        // A new destination resets the door code. The event and state share one address version.
        return [
            $address,
            new DeliveryState($this->customerId, $address->reference),
            new DestinationChanged($this->customerId, $address->reference),
        ];
    }
}

final readonly class SetDoorCode
{
    public function __construct(
        public string $customerId,
        public string $code,
    ) {}

    /** @return array{Record<array{code: string}>, DeliveryState} */
    #[SelfHandler]
    #[DecisionHandler]
    public function decide(DeliveryState $current): array
    {
        $access = new Record(new Subject('customer', $this->customerId), 'access', ['code' => $this->code]);

        return [$access, new DeliveryState($this->customerId, $current->address, $access->reference)];
    }
}

final readonly class EraseDoorCodes
{
    public function __construct(
        public string $customerId,
    ) {}

    #[SelfHandler]
    #[DecisionHandler]
    public function decide(): Erase
    {
        return new Erase(new Subject('customer', $this->customerId), 'access');
    }
}

final class Deliveries
{
    #[DefineSchema]
    #[MapTable('deliveries')]
    public static function schema(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'deliveries',
                columns: [
                    new ColumnDefinition('customer_id', type: ColumnType::Text),
                    new ColumnDefinition('address', type: ColumnType::Text),
                    new ColumnDefinition('access', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['customer_id'],
            ),
        ]);
    }
}

// One transaction spans the mapped rows, personal records and event store.
$memory = new InMemoryStorage();
$rows = new InMemoryRowDatabase();
$data = new PersonalData(new InMemoryPersonalDataStorage($memory), new UltraNormalizer(), [
    'address.v1' => Address::class,
]);
$app = new UltraLight()
    ->withBuildDir(dirname(__DIR__, 2) . '/var/delivery-example')
    ->withBundle(
        new MessageHandlingExtension(),
        new StatefulMessageHandlingExtension(),
        new MapperExtension(),
        new EventsExtension(),
        new SchemaExtension(),
        new MappedTableExtension(),
        new StateStoreExtension(),
        new UnitOfWorkExtension(),
    )
    ->withService(new InMemoryTransactionManager($memory, $rows), TransactionManager::class)
    ->withService(new InMemoryMappedTableAdapter($rows), MappedTableAdapter::class)
    ->withService($memory)
    ->withClass(InMemoryEventStore::class)
    ->withAlias(EventStore::class, InMemoryEventStore::class)
    ->withService($data)
    ->withClass(Deliveries::class, DeliveryState::class, DestinationChanged::class)
    ->withClass(ChangeDestination::class, SetDoorCode::class, EraseDoorCodes::class)
    ->withAlias('mediator', MediatorInterface::class)
    ->withAlias('states', StateStore::class)
    ->boot();
/** @var MediatorInterface $mediator */
$mediator = $app->get('mediator');
/** @var StateStore $states */
$states = $app->get('states');
/** @var EventStore $journal */
$journal = $app->get(EventStore::class);

$address = new Address('New Street');
[, $delivery, $changed] = $mediator->send(new ChangeDestination('c1', $address));
$mediator->send(new SetDoorCode('c1', '01234'));
$first = $states->load(DeliveryState::class, 'c1')->access ?? throw new \RuntimeException('Missing door code.');
$mediator->send(new SetDoorCode('c1', '45678'));
$current = $states->load(DeliveryState::class, 'c1');
$events = $journal->load(StreamQuery::all())->events;
if (
    null === $current->access
    || $delivery->address !== $changed->address
    || 1 !== count($events)
    || ['customerId' => 'c1', 'address' => $current->address->id] !== $events[0]->payload
    || ($rows->row('deliveries', 'customer_id', 'c1')['access'] ?? null) !== $current->access->id
    || ['code' => '45678'] !== $data->resolve($current->access)
) {
    throw new \RuntimeException('Expected one address event and only reference IDs in storage.');
}

$mediator->send(new EraseDoorCodes('c1'));
if ([null, null] !== $data->resolveMany([$first, $current->access]) || $address != $data->resolve($current->address)) {
    throw new \RuntimeException('Erasing access must preserve the address and remove every code.');
}

try {
    $mediator->send(new SetDoorCode('c1', '00000'));
    throw new \RuntimeException('The closed category accepted another write.');
} catch (SubjectErased) {
    if ($current != $states->load(DeliveryState::class, 'c1')) {
        throw new \RuntimeException('The failed write changed the delivery.');
    }
}

echo "OK: one address shared by state and event, two state-only codes erased, late write rolled back.\n";

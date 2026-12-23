# In-memory test sessions

`InMemoryTestBundle` provides defaults for Ultra's Event Store, async sender and receiver,
and projection implementation. The bundle keeps one `InMemoryStorage` per active test session.
Successive kernels share events, queued messages, refresh requests and receipts, and projection
checkpoints. Each container builds the adapters, their dependencies, handlers and unit-of-work buffers.

For HTTP tests, [start one session per test](#symfony-and-phpunit). For a container
without HttpKernel, use [standalone DI](#standalone-dependencyinjection).
If a read model looks stale, check [worker execution](#running-projection-workers)
and [projection isolation](#projection-isolation). For mixed SQL and memory writes,
check [rollback ownership](#transaction-rollback).

## Symfony and PHPUnit

The bundle and fixture are included in `ultra/ultra`. When installing individual packages, add
`ultra/testing-in-memory` as a development dependency alongside the application's Ultra packages.
Install `ultra/mapped-table` to share an `InMemoryRowDatabase` across kernels.
The bundle uses the DependencyInjection kernel and bundle API introduced in Symfony 8.1.
Register it in `config/bundles.php` for the in-memory test environment.

```php
Ultra\Testing\InMemory\InMemoryTestBundle::class => ['test' => true],
```

Explicit application service definitions and aliases take precedence over bundle defaults. If
`services.yaml` already binds `EventStore`, select the memory adapter in `config/services_test.yaml`.
The bundle registers its memory adapters under their concrete class names.

```yaml
services:
    Ultra\EventStore\EventStore: '@Ultra\EventStore\InMemoryEventStore'
```

Keep `framework.test: true` in that environment. In PHPUnit, add the trait to an existing
`WebTestCase` or shared base class. It opens a fresh session before `setUp()` and releases it
after `tearDown()`.

```php
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Ultra\Testing\InMemory\WithInMemoryTestSession;

final class RegistrationTest extends WebTestCase
{
    use WithInMemoryTestSession;

    public function test_registration_is_visible_on_the_next_request(): void
    {
        $client = static::createClient();
        $client->jsonRequest('POST', '/registrations', ['id' => 'one']);
        static::assertResponseIsSuccessful();

        $client->request('GET', '/registrations/one');
        static::assertResponseIsSuccessful();
    }
}
```

### Manual lifecycle

For manual lifecycle management, call `InMemoryTestBundle::startStorage()` before booting the
first kernel in each test. Shut down the last kernel before calling
`InMemoryTestBundle::endStorage()` in cleanup. `startStorage()` returns the new backing store
and `InMemoryTestBundle::storage()` retrieves the current one. Each parallel test runner process
has its own storage.

For manual adapter assembly, create an [`InMemoryStorage`](../transactions/README.md#shared-in-memory-storage)
and inject it into the adapters that need to share data.

### Verify across requests

The [Faculty test configuration](../../examples/faculty/config/services_test_memory.yaml) selects
memory adapters for the interfaces bound by the application. The
[HTTP tests](../../examples/faculty/tests/FacultyHttpTest.php) use multiple requests, process
pending projection work explicitly, and share the read model through the session. Run them from
`examples/faculty` after `composer install`.

```bash
php bin/phpunit --filter FacultyHttpTest
```

## Clock

Declare `Ultra\Time\ClockInterface` in the test container to control timestamps and timing
for decision event creation, queues and projections. The adapters resolve the clock from
the current kernel, as in [Coworking's clock configuration](../../examples/coworking/config/services.yaml).
To advance a single frozen clock across multiple requests, use a service factory that
returns the clock owned by the current test on each boot.

## Standalone DependencyInjection

`InMemoryTestBundle` implements Ultra's `ContainerExtension` and can be passed to
`UltraLight::withExtension()`. The package requires `symfony/dependency-injection` 8.1 or later
for Symfony's `BundleInterface`. In a standalone `ContainerBuilder`, call `build()` directly.

```php
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Testing\InMemory\InMemoryTestBundle;

$container = new ContainerBuilder();
new InMemoryTestBundle()->build($container);
```

Add the application's definitions and compile the container as usual. Start the session before
using the memory services. The [standalone Composer test](../../src/Testing/Tests/ComposerConsumerTest.php)
exercises this setup with Config and HttpKernel absent.

## Running projection workers

For tests that assert on partitions touched by the current command, configure
[synchronous projections by default](../projections/README.md#default-projection-mode)
in the test environment. Those partitions are fresh after the application flush.

For asynchronous projections, call `processOne()` or `drain()` on
`ultra.projection.refresh.consumer` after the source work
commits. A matching append schedules work. To process preloaded history, first register
the projection by calling `ProjectionRefresh::activate($projectionId)`. Pending work and
checkpoints are shared across kernel reboots within the session.

The memory projection integration registers one shared `InMemoryCacheRefresh` per Symfony
container. Inject `Ultra\CacheRefresh\CacheRefresh` to schedule application refreshes and
`Ultra\CacheRefresh\RefreshTracking` to capture and await their
[receipts](../cache-refresh/README.md#waiting-for-your-own-writes). Producers and projections use
the same backend, which supplies the tracker. A test worker can inject `InMemoryCacheRefresh` and call
`processOne($families)` with its application refresh handlers. The projection consumer processes
its own configured families. Pass an enabled projection name or cache family to
`processOne($family)` or `drain($family)` to leave other work queued. An unknown
or disabled name raises `LogicException`.

## Projection isolation

Each test session starts with all projections enabled. Disable projections by their
`#[Projection(name: ...)]` names before the part of the scenario that produces or processes events.
For example, a test for faculty registration can skip KPI and notification projections.

```php
InMemoryTestBundle::disableProjections('faculty_kpi', 'faculty_notifications');

$client = static::createClient();
$client->jsonRequest('POST', '/registrations', ['id' => 'one']);
static::assertResponseIsSuccessful();
```

The selection is shared by kernel reboots and resets with the next test session. The
test profile skips scheduling and consuming work for disabled projections. Their events
are still persisted, and enabled projections continue to receive them.

## Application wiring

Declare a custom adapter as an ordinary Symfony service and alias the interface to it in your
test configuration.

```yaml
services:
    App\Tests\RecordingEventStore:
        autowire: true
    Ultra\EventStore\EventStore: '@App\Tests\RecordingEventStore'
```

Inject `InMemoryStorage` and any runtime dependencies in the adapter's constructor. A recording
adapter can delegate event persistence to an Event Store with its own name in the shared storage.

```php
$this->events = new InMemoryEventStore($storage, name: self::class);
```

Application-owned state can use `$storage->getOrCreate($id, $factory)`. Use a distinct ID
for each backing object and keep its type consistent for that ID. The factory runs when
the ID is first used in a session. The new adapter receives the existing backing object
after a reboot. Keep dependencies such as clocks and connections on the adapter.

For named queues, define each test transport under the service ID used by the application's
sender and worker. Give each queue a distinct `$name` in the shared storage and keep the
sender tag so the compiled router can select the channel. Like the default sender, a named
sender buffers work until flush. Complete the [unit of work](../message-handling/async.md#outbox-and-external-effects)
before rebooting the kernel to keep those messages in the session.

```yaml
services:
    app.notifications.queue:
        class: Ultra\MessageHandling\Async\InMemoryQueue
        autowire: true
        arguments:
            $name: notifications
        tags:
            - { name: ultra.message_async_sender, channel: notifications }
```

To store application rows in memory with MappedTable or StateStore, wire the adapter and
transaction manager to the `InMemoryRowDatabase` service provided by the bundle.

```yaml
services:
    Ultra\MappedTable\InMemoryMappedTableAdapter:
        arguments: ['@Ultra\MappedTable\InMemoryRowDatabase']
    Ultra\MappedTable\MappedTableAdapter: '@Ultra\MappedTable\InMemoryMappedTableAdapter'
    Ultra\Transaction\TransactionManager: '@Ultra\MappedTable\InMemoryRowDatabase'
```

## Transaction rollback

The bundle decorates the configured [`TransactionManager`](../transactions/README.md#transaction-manager)
with the [shared-memory transaction manager](../transactions/README.md#shared-in-memory-storage).
A failed flush, projection batch or database commit restores the data in the shared storage
to its previous state. Projection invalidations and the outbox participate in the enclosing flush
when they use that manager.

Keep the same DBAL transaction manager when application writes or projection handlers still
use SQL. Those writes must use its connection. To enclose one or more runs in a transaction,
open it through the decorated manager. The flush joins that transaction and the decorator
holds the snapshots until the enclosing commit or rollback. It rejects an already active
transaction started directly on the underlying connection.

The application owns the storage and cleanup of its models. Custom in-memory stores can
participate by registering a snapshot when their backing object is created. The snapshot
callback captures the current state and returns a closure that restores it.

```php
$model = $storage->getOrCreate(RegistrationModel::class, static function () use ($storage) {
    $model = new RegistrationModel();
    $storage->transactions()->enlist($model->snapshot(...));

    return $model;
});
```

Use the real storage adapters in scenarios that verify database isolation or coordination
between processes.

The [session guarantee suite](../../src/Testing/Tests/InMemoryTestSessionTest.php) exercises
successive instances of the same compiled Symfony container, persisted projection work and
checkpoints, and isolation when a new session begins. It also checks receipts that cover both projection and
application work across reboots. It exercises an application-defined
Event Store, rollback after a failed flush, and rollback when PostgreSQL fails at commit
with either the unit of work or the application owning the transaction.

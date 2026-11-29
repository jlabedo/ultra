# In-memory test sessions

`InMemoryTestBundle` provides defaults for Ultra's Event Store, async sender and receiver,
projection implementation and coordination interfaces. The adapters use the active
`InMemoryTestSession`. Successive kernels in a test share the events, queued messages, projection
checkpoints and coordination state while their containers build their own handlers and
unit-of-work buffers.

## Symfony and PHPUnit

The bundle and fixture are included in `ultra/ultra`. When installing individual packages, add
`ultra/testing-in-memory` as a development dependency alongside the application's Ultra packages.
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

For manual lifecycle management, call `InMemoryTestSession::start()` before booting the first
kernel in each test. Shut down the last kernel before calling `InMemoryTestSession::end()` in
cleanup. The fixture also works without Symfony. `start()` returns the new session, which exposes
the in-memory adapters for direct wiring. It accepts an optional Ultra clock for queues and
leases. The active session is local to the PHP process, so each parallel test runner process has
its own session.

The [Faculty test configuration](../../examples/faculty/config/services_test_memory.yaml) selects
memory adapters for the interfaces bound by the application. The
[HTTP tests](../../examples/faculty/tests/FacultyHttpTest.php) use multiple requests, process
pending projection work explicitly, and share the read model through the session. Run them from
`examples/faculty` after `composer install`.

```bash
php bin/phpunit --filter FacultyHttpTest
```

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

## Synchronous projections

The test bundle activates a synchronous projection just before the first append of an event it
handles. For buffered writes this happens at flush. The projection initializer runs through the
normal [managed activation](../projections/README.md#managed-reconstruction) path, which replays
existing history before the new append updates the model in `Live`. Prepare any application-owned
projection resources before that append. Later appends and kernel reboots reuse the live phase.

For a scenario that reads preloaded history before sending a write, call
`ProjectionRebuilder::activate()` after preparing the fixtures. To control the reconstruction
lifecycle explicitly, set this parameter in the test environment.

```yaml
parameters:
    ultra.testing.in_memory.activate_synchronous_projections: false
```

## Projection isolation

Each test session starts with all projections enabled. Disable projections by their
`#[Projection(name: ...)]` names before the part of the scenario that produces or processes events.
For example, a test for faculty registration can skip KPI and notification projections.

```php
InMemoryTestSession::current()->disableProjections('faculty_kpi', 'faculty_notifications');

$client = static::createClient();
$client->jsonRequest('POST', '/registrations', ['id' => 'one']);
static::assertResponseIsSuccessful();
```

The selection is shared by kernel reboots and resets with the next test session. For disabled
projections, the test profile skips automatic activation, synchronous execution and recording
activity for asynchronous scheduling. Workers also skip already queued work for those projections.
Events are still persisted and enabled projections continue to receive them. Explicit calls to
the projection runner and rebuilder remain available for scenarios that drive reconstruction themselves.

## Application wiring

Declare a custom adapter as an ordinary Symfony service and alias the interface to it in your
test configuration.

```yaml
services:
    App\Tests\RecordingEventStore:
        arguments: ['@Ultra\Testing\InMemory\InMemoryTestSession']
    Ultra\EventStore\EventStore: '@App\Tests\RecordingEventStore'
```

In the adapter's constructor, `getOrCreate()` can retrieve a backing object from the active session.
For example, a recording adapter can delegate event storage to its own memory store.

```php
$this->storage = $session->getOrCreate(self::class, static fn () => new InMemoryEventStore());
```

Use a distinct ID for each backing object and keep its type consistent for that ID. The factory
runs when the ID is first used in a session. After a kernel reboot the adapter receives the same
backing object. Keep container-scoped dependencies such as connections on the adapter. A fresh
session starts with an empty set of backing objects. The same method also works for application
state outside Ultra's built-in interfaces.

For named queues, define each test transport under the same service ID used by the application's
sender and worker. Keep the sender tag so the compiled router can select the channel.

```yaml
services:
    app.notifications.queue:
        class: Ultra\MessageHandling\Async\InMemoryQueue
        factory: ['@Ultra\Testing\InMemory\InMemoryTestSession', 'queue']
        arguments: ['notifications']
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

The bundle decorates the configured [`TransactionManager`](../transactions/README.md#transaction-manager).
It snapshots the session's Event Store, queues, projection state and coordination state
around owned transactions. A failed flush, projection batch or database commit restores
these stores to their previous state. Synchronous projection work and the outbox participate
in the enclosing flush when they use that manager.

Keep the same DBAL transaction manager when application writes or projection handlers still
use SQL. Those writes must use its connection. To enclose one or more runs in a transaction,
open it through the decorated manager. The flush joins that transaction and the decorator
holds the snapshots until the enclosing commit or rollback. It rejects an already active
transaction started directly on the underlying connection.

The application owns the storage and cleanup of its models. Custom in-memory stores can
participate by registering a snapshot when their session backing object is created. The
snapshot callback captures the current state and returns a closure that restores it.

```php
$model = $session->getOrCreate(RegistrationModel::class, static function () use ($session) {
    $model = new RegistrationModel();
    $session->transactions()->enlist($model->snapshot(...));

    return $model;
});
```

Use the real storage adapters in scenarios that verify database isolation or coordination
between processes.

The [session guarantee suite](../../src/Testing/Tests/InMemoryTestSessionTest.php) exercises
successive instances of the same compiled Symfony container, persisted projection work and
checkpoints, and isolation when a new session begins. It exercises an application-defined
Event Store, rollback after a failed flush, and rollback when PostgreSQL fails at commit
with either the runner or the application owning the transaction.

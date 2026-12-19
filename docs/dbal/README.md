# Ultra DBAL

[Ultra DBAL](../../src/Dbal/Runtime/composer.json) is a public PostgreSQL API for application
queries and ordered pipelines. Inject [`Ultra\Dbal\Connection`](../../src/Dbal/Runtime/Connection.php)
into repositories and pass the same connection to Ultra storage components. Use
`$db->transactions()` for the [unit of work](../transactions/README.md#transaction-manager).

For example, the [IAM application](../../examples/iam/README.md#lecture-et-intégration-applicative)
uses the same session for its [authorization query](../../examples/iam/src/Authorization.php)
and its [mapped writes](../../examples/iam/src/Infrastructure/Runtime.php).
The [standalone demo](../../examples/iam/bin/demo.php) runs without Doctrine.

## Which API am I calling?

| Entry point | SQL errors |
| --- | --- |
| `Ultra\Dbal\Connection` with either adapter | [`Ultra\Dbal\DatabaseException` and its subclasses](#sql-errors) |
| `Doctrine\DBAL\Connection` or `Ultra\Postgres_DBAL\Pipeline::execute()` | Doctrine DBAL exceptions |
| [`Ultra\Postgres\Connection`](../postgres/README.md) | `Ultra\Postgres\PostgresException` |

`ultra/dbal-doctrine` lets Ultra DBAL use a Doctrine session. In the other direction,
`ultra/postgres-dbal` lets Doctrine use the native Ultra driver. Calling
`Ultra\Postgres_DBAL\Pipeline::connection()` returns an Ultra DBAL connection on that session.

## Scope of the contract

The same contract supports [Mapped Table](../stored-state/mapped-table.md),
[Event Store](../event-sourcing/postgres.md), [Projection](../projections/README.md),
[CacheRefresh](../cache-refresh/README.md), [message queues](../message-handling/async.md),
[personal data](../personal-data/README.md) and [schema migrations](../schema/README.md#apply-from-symfony).

| Consumer | PostgreSQL requirements | Integration |
| --- | --- | --- |
| Mapped Table | Generated SQL, scalar parameters, cursors, row counts, advisory locks, ordered validations | Ultra DBAL |
| Event store | Conditional appends, ordered locking, JSONB event data and paginated stream reads | Ultra DBAL |
| Projection | Checkpoints and transaction ownership shared with the event store | Ultra DBAL |
| CacheRefresh | Ordered locks, cursor reads and recovery of failed worker batches | Ultra DBAL |
| Message queue | Ordered outbox inserts, binary envelopes, reservation locks and replacement recovery | Ultra DBAL |
| Personal data | Subject locks, version reads and transactional cleanup of copies | Ultra DBAL |
| Schema | Session locks, migration scripts and atomic journal entries | Ultra DBAL |
| Unit of work | Transaction ownership, joining, rollback-only state and isolation | Transaction manager |

Ultra DBAL consumers use positional parameters and PostgreSQL SQL. Statement caching belongs to
the adapter. The contract does not expose a query builder, schema introspection or a portable SQL
dialect. For dynamic queries, [compose SQL fragments](../sql/README.md) and pass their SQL and parameters to either adapter.

## Choose a connection

The [complete package](../development.md#what-composer-installs) includes both adapters.
Choose the dependencies for your installation before configuring the connection.

| Connection | Add to `ultra/ultra` | Install with individual packages |
| --- | --- | --- |
| Native PostgreSQL | Nothing | `ultra/dbal-postgres` |
| Existing Doctrine session | `doctrine/dbal:^4.0` | `ultra/dbal-doctrine` |
| Native pipeline on a Doctrine session | `doctrine/dbal:^4.0` | `ultra/dbal-postgres` and `ultra/postgres-dbal` |

For a standalone [native client](../postgres/README.md), the native adapter streams commands
within a pipeline and synchronizes groups of up to 64 commands by default. Set `pipelineSize: 1`
for validation before each subsequent command. The adapter also synchronizes before adding a
command that would push a nonempty group over 1 MiB of encoded requests. A larger command can
run alone. This limit does not bound result sizes.

The [driver](../postgres/README.md#pipeline) can read early replies to make room for more writes.
Reading ahead does not resolve futures or invoke `then()` callbacks. The adapter processes them
in order when it synchronizes the group. Submitting a command can therefore wait for socket
capacity or for a previous group to finish.

```php
$db = new Ultra\Dbal_Postgres\Connection(new Ultra\Postgres\Connection($dsn), pipelineSize: 64);
```

Use the Doctrine adapter to keep an existing Doctrine DBAL 4 connection, its middleware
and its transaction manager semantics. This adapter executes each command immediately.
It checks that Doctrine uses PostgreSQL when executing SQL, so constructing the adapter
does not open a database connection.

```php
$db = new Ultra\Dbal_Doctrine\Connection($doctrine);
```

If other participants need Doctrine and you want native pipelining,
configure the [Ultra driver for Doctrine](../postgres/README.md#doctrine-dbal) and borrow its
current session. Doctrine owns the transaction. The native adapter bypasses Doctrine middleware
and follows reconnections. Opening a second connection to the same DSN would split the transaction.

```php
$db = new Ultra\Postgres_DBAL\Pipeline($doctrine)->connection(64);
```

## Decorating SQL operations

Extend [ConnectionDecorator](../../src/Dbal/Runtime/ConnectionDecorator.php) and pass the decorated
connection to Ultra. It forwards every operation to `$this->inner`, including transaction management.
Inside `pipeline()`, callers submit SQL directly to the pipeline. Wrap that argument in a
[PipelineDecorator](../../src/Dbal/Runtime/PipelineDecorator.php) to intercept those submissions too.

For example, an application can share its role selection policy across both paths.

```php
use Ultra\Dbal\{Connection, ConnectionDecorator, Future, Pipeline, PipelineDecorator, Result};

final class RlsConnection extends ConnectionDecorator
{
    public function __construct(Connection $inner, private readonly Roles $roles)
    {
        parent::__construct($inner);
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->roles->apply($this->inner);
        return parent::query($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->roles->apply($this->inner);
        return parent::execute($sql, $params);
    }

    public function pipeline(callable $work): mixed
    {
        return parent::pipeline(fn(Pipeline $pipe) => $work(new RlsPipeline($pipe, $this->roles)));
    }
}

final class RlsPipeline extends PipelineDecorator
{
    public function __construct(Pipeline $inner, private readonly Roles $roles)
    {
        parent::__construct($inner);
    }

    public function query(string $sql, array $params = []): Future
    {
        $this->roles->apply($this->inner);
        return parent::query($sql, $params);
    }

    public function execute(string $sql, array $params = []): Future
    {
        $this->roles->apply($this->inner);
        return parent::execute($sql, $params);
    }
}

$db = new RlsConnection($db, $roles);
```

The application supplies `Roles::apply(Connection|Pipeline $inner)`. Check the desired role on each
submission. Use `$inner->execute()` for a role change to avoid recursion and preserve command order
without forcing synchronization. Choose roles from an application allowlist.

Only skip a change while the tracked role is reliable for that session. A queued change can still
fail. Invalidate tracked state on failure, rollback (including to a savepoint), reconnection or
external role changes. If using `SET LOCAL ROLE`, require an active transaction and discard the
tracked role when it ends.

## Recovering from a failed operation

Use `$db->atomic($work)` for work whose caller needs to recover inside a transaction. It opens a
transaction when idle and uses a savepoint when one is already active. Let exceptions escape
the callback. After rollback, the caller can catch the failure and continue the outer transaction.
Both adapters issue savepoint commands on the shared session. A nested `atomic()` call leaves
Doctrine's transaction nesting level unchanged. Reserve the name `ultra_dbal_atomic` for Ultra.
For example, a [refresh worker](../cache-refresh/README.md#transaction-lifetime) holds a work
lock, rolls back a failed batch and records the retry before committing.

A savepoint covers database changes. It cannot reset a transaction manager marked rollback-only,
restore application buffers or reverse external effects. For work that should fail the entire
transaction, use the [transaction manager](../transactions/README.md#transaction-manager).
Pipelines only group commands. They add no transaction boundaries or savepoints.

## SQL errors

Both adapters classify failures from `query()` and `execute()`, including pipeline commands,
by SQLSTATE. All exceptions below extend [DatabaseException](../../src/Dbal/Runtime/DatabaseException.php)
in `Ultra\Dbal`. An unknown or missing SQLSTATE yields `DatabaseException` itself.

| SQLSTATE | Exception | Catch together with |
| --- | --- | --- |
| `23505` | `UniqueConstraintViolation` | `ConstraintViolation` |
| `23503` | `ForeignKeyViolation` | `ConstraintViolation` |
| `23502` | `NotNullViolation` | `ConstraintViolation` |
| `23514` | `CheckViolation` | `ConstraintViolation` |
| `23P01` | `ExclusionViolation` | `ConstraintViolation` |
| `40001` | `SerializationFailure` | `DatabaseException` |
| `40P01` | `DeadlockDetected` | `DatabaseException` |
| `55P03` | `LockNotAvailable` | `DatabaseException` |

Inspect `sqlState`, `sql` and `params` for the available command details and `getPrevious()`
for the original driver exception. The Ultra PostgreSQL driver also exposes `constraintName`
when the server supplies it, including through Doctrine. The property is null when structured
diagnostics are unavailable, including with Doctrine's PDO and ext-pgsql drivers.

For example, handle only the expected duplicate after `atomic()` has rolled back.

```php
use Ultra\Dbal\UniqueConstraintViolation;

try {
    $db->atomic(static fn() => $db->execute('INSERT INTO users (email) VALUES (?)', [$email]));
} catch (UniqueConstraintViolation $error) {
    if ('users_email_key' !== $error->constraintName) {
        throw $error;
    }
    return false;
}
return true;
```

The same mapping applies to savepoints in `atomic()` and to driver errors raised by the
[transaction manager](../transactions/README.md#transaction-manager) returned by `$db->transactions()`.
A constraint checked at commit can fail after every statement succeeded. Catch the exception
around the entire transaction. The failed commit has `sql === null` and `params === []` because
the server does not identify a single offending statement. The owner decides whether to retry
the whole operation. Ultra DBAL never retries a command automatically.

Using transaction controls without an active transaction or committing a rollback-only
transaction raises `LogicException`. A callback that calls Doctrine or the native client directly
keeps that API's exceptions. Sharing the session does not change the exception types of direct
calls, including a commit performed by an external owner.

## Validating writes

The same code works with each connection. The transaction manager commits after the final
validation and rolls back an owned transaction if a command or validation fails.

```php
use Ultra\Dbal\Pipeline;

$db->transactions()->transactional(static function () use ($db, $changes): void {
    $db->pipeline(static function (Pipeline $pipe) use ($changes): void {
        foreach ($changes as [$id, $version, $title]) {
            $pipe->execute(
                'UPDATE documents SET title = ?, version = version + 1 WHERE id = ? AND version = ?',
                [$title, $id, $version],
            )->then(static function (int $affected) use ($id): void {
                if (1 !== $affected) {
                    throw new RuntimeException("Stale document $id");
                }
            });
        }
    });
});
```

## Execution

Outside a pipeline, `query()` returns a buffered forward cursor and `execute()` returns a count.
`fetchAllAssociative()` and `fetchAllNumeric()` consume only the remaining rows. Both return
an empty list once the cursor is exhausted.

Use positional `?` markers and a list of scalar values or null. Encode domain values, arrays,
dates and binary payloads explicitly before submission. Booleans use PostgreSQL text and floats
use PHP string conversion. Row values follow the driver's PostgreSQL decoding. Use SQL casts or
column codecs when types matter. `Sql::identifier()` quotes a single name, including literal dots.

Call `pipeline()` with or without an active transaction. Use only its argument for SQL inside
the callback. Keep transaction control outside the pipeline. For example, independent reads
can share a pipeline in autocommit mode.

```php
[$count, $latest] = $db->pipeline(static function (Ultra\Dbal\Pipeline $pipe): array {
    $count = $pipe->query('SELECT count(*) FROM documents');
    $latest = $pipe->query('SELECT title FROM documents ORDER BY id DESC LIMIT 1');

    return [$count->await()->fetchOne(), $latest->await()->fetchOne()];
});
```

In autocommit mode the native adapter commits each successful group at Sync, before PHP runs
its validations. The Doctrine adapter commits each successful command separately. A failed
`then()` cannot undo those writes. For example, with a native group size of 64, a failure on
insert 65 can leave the first 64 rows committed. For all-or-nothing writes, wrap the pipeline
in a [transaction](#validating-writes) and roll back on failure.

In autocommit mode the first `await()` on any future in a pending group reports SQL and
validation failures for the whole group, even from a later command. Explicit synchronization,
an automatic group limit or scope exit can surface the error first. The same failure escapes
the scope even if caught inside it. Futures from earlier successful groups keep their values.
Doctrine executes commands and callbacks immediately, skips further work after a failure and
defers reporting it until synchronization. In an explicit transaction Doctrine still throws
immediately.

- `query()` returns a `Future<Result>` and `execute()` a `Future<int>`. Commands execute in
  submission order. A driver may finish each immediately or send several before checking replies.
- `then()` maps a successful value to a new future. Register validations at submission. The
  driver retains them even if the returned future is discarded. A completed value runs the
  callback immediately. Keep callbacks synchronous. For dependent SQL, await the value in
  the scope before submitting another command.
- `await()` waits for the current group if necessary. Repeated awaits return the same value,
  including the same cursor position. `synchronize()` and successful scope exit finish pending work.
  Futures can outlive the scope. The pipeline itself cannot.
- A failed synchronization stops new submissions. The first failing validation takes precedence
  over a later server error in that group. A callback can read `$pipeline->error` to chain it.
  Commands after the conflict in the same group may already have executed. Do not rely on
  rollback to undo sequence increments or external effects.
- [SQL errors](#sql-errors) preserve the original driver exception. Application exceptions retain their type.

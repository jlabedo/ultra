# Ultra DBAL

[Ultra DBAL](../../src/Dbal/Runtime/composer.json) provides one connection interface for application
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

The connection contract covers positional parameters, results, futures and transaction
coordination. Each adapter owns its parameter bindings, driver diagnostics and statement caching.
The native adapter targets PostgreSQL. The Doctrine adapter executes SQL for the configured
Doctrine driver. Both PostgreSQL and SQLite exercise this adapter in the DBAL tests.

SQL still has to match the database. The Ultra storage implementations listed above use
PostgreSQL SQL and locking semantics. Switching their connection to SQLite will not translate
their statements. For dynamic queries, [compose SQL fragments](../sql/README.md).

## Choose a connection

The [complete package](../development.md#what-composer-installs) includes both adapters.
Choose the dependencies for your installation before configuring the connection.

| Connection | Add to `ultra/ultra` | Install with individual packages |
| --- | --- | --- |
| Native PostgreSQL | Nothing | `ultra/dbal-postgres` |
| Existing Doctrine session | `doctrine/dbal:^4.0` | `ultra/dbal-doctrine` |
| Native pipeline on a Doctrine session | `doctrine/dbal:^4.0` | `ultra/dbal-postgres`, `ultra/dbal-doctrine` and `ultra/postgres-dbal` |

The [native adapter](../postgres/README.md#pipeline) sends each command as it is submitted.
By default it synchronizes before accepting a 65th outstanding command. Set `pipelineSize: 1`
to validate before each subsequent command. It also synchronizes before a new command would
take the current batch of encoded requests over 1 MiB. A larger command can run alone.
Neither limit bounds result sizes.

The driver can read early replies to make room for more writes. Reading ahead does not
resolve futures or invoke `then()` callbacks. A submission can wait for socket capacity
or trigger [synchronization](#execution) at either limit.

```php
$db = new Ultra\Dbal_Postgres\Connection(new Ultra\Postgres\Connection($dsn), pipelineSize: 64);
```

Use the Doctrine adapter to keep an existing Doctrine DBAL 4 connection, its middleware
and its transaction manager semantics. This adapter executes each command immediately.
Constructing the adapter and obtaining its transaction manager keep the connection lazy.
Pass an optional `isolationLevel` to override isolation for transactions that the manager owns.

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
A single override sees submissions from every repository using this connection.
For example, an application can apply its row-level security policy before each query
and write.

```php
use Ultra\Dbal\{Connection, ConnectionDecorator, Future};

final class RlsConnection extends ConnectionDecorator
{
    public function __construct(Connection $inner, private readonly Roles $roles)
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

The application supplies `Roles::apply(Connection $inner)`. Require an active transaction
and use `$inner->execute()` for `SET LOCAL ROLE` to avoid recursion. Choose roles from an
application allowlist. Within the transaction, a failed role change aborts subsequent SQL.
In autocommit, a later command could still run under the previous role.

Only skip a change while the tracked role is reliable for that session. Invalidate tracked
state on failure, rollback (including to a savepoint), reconnection, external role changes
or transaction end.

## Recovering from a failed operation

Use `$db->atomic($work)` for work whose caller needs to recover inside a transaction. It opens a
transaction when idle and uses a savepoint when one is already active. Let exceptions escape
the callback. After rollback, the caller can catch the failure and continue the outer transaction.
Nested work requires savepoint support. The Doctrine adapter uses the platform's savepoint
operations without changing Doctrine's transaction nesting level. Reserve the savepoint name
prefix `ultra_dbal_atomic_` for Ultra.
For example, a [refresh worker](../cache-refresh/README.md#transaction-lifetime) holds a work
lock, rolls back a failed batch and records the retry before committing.

A savepoint covers database changes. It cannot reset a transaction manager marked rollback-only,
restore application buffers or reverse external effects. For work that should fail the entire
transaction, use the [transaction manager](../transactions/README.md#transaction-manager).
Pipelines only group commands. They add no transaction boundaries or savepoints.

## SQL errors

Both adapters classify failures from `query()` and `execute()`
by SQLSTATE. All exceptions below extend [DatabaseException](../../src/Dbal/Runtime/DatabaseException.php)
in `Ultra\Dbal`. An unknown or missing SQLSTATE yields `DatabaseException` itself.
The table lists the codes used by PostgreSQL. A different driver may return a less specific
code for the same failure, such as a duplicate key.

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
$db->transactions()->transactional(static function () use ($db, $changes): void {
    foreach ($changes as [$id, $version, $title]) {
        $db->execute(
            'UPDATE documents SET title = ?, version = version + 1 WHERE id = ? AND version = ?',
            [$title, $id, $version],
        )->then(static function (int $affected) use ($id): void {
            if (1 !== $affected) {
                throw new RuntimeException("Stale document $id");
            }
        });
    }
});
```

## Execution

Every connection has an implicit pipeline. Submit independent commands first, then read
their results. `query()` returns a `Future<Result>` and `execute()` a `Future<int>`.
Submission can fail immediately, for example during parameter encoding. **A returned future
does not confirm that the command succeeded.** Observe it with `await()`, synchronize the
connection, or let its transaction manager validate the work before commit.

Use `$db->query($sql)->await()->fetchOne()` to read a value or `$db->execute($sql)->await()`
to get the affected row count. Repeated awaits return the same value, including the same
forward cursor at its current position. `fetchAllAssociative()` and `fetchAllNumeric()` consume
only the remaining rows and return an empty list once the cursor is exhausted.

Use positional `?` markers and a list of scalar values or null. Encode domain values, arrays,
dates and binary payloads explicitly before submission. Floats use PHP string conversion.
The native adapter sends booleans as PostgreSQL text. The Doctrine adapter binds booleans,
integers and nulls with their corresponding Doctrine parameter types. Returned values follow
the driver's decoding. Use SQL casts or column codecs when types matter. `Sql::identifier()`
double-quotes a single name, including literal dots, for dialects that use SQL identifier quotes.

When migrating, remove `Connection::pipeline()` wrappers. All repositories on the same
connection share its queue. Replace the old callback exit with `$db->synchronize()` where
the caller needs to confirm all outstanding work. In particular, await a standalone write
before reporting success or taking an external action that depends on it. Use one SQL
statement per call with the native adapter, which uses the extended query protocol.

A repository can use `then()` to expose a typed value without waiting for a cursor.

```php
use Ultra\Dbal\{Connection, Future, Result};

final readonly class Documents
{
    public function __construct(private Connection $db) {}

    /** @return Future<int> */
    public function count(): Future
    {
        return $this->db->query('SELECT count(*) FROM documents')
            ->then(static fn(Result $rows): int => (int) $rows->fetchOne());
    }
}

$documents = new Documents($db);
$count = $documents->count();
$latest = $db->query('SELECT title FROM documents ORDER BY id DESC LIMIT 1');

return [$count->await(), $latest->await()->fetchOne()];
```

Register validations with `then()` at submission. They run when the command settles, even if
the caller discards the child future. A completed value runs the callback immediately. Keep
callbacks synchronous. Await the value before submitting dependent SQL on the same connection.

### Autocommit

The native adapter sends a Sync with each command. Awaiting a future reads replies in order
through that command, including its callbacks. Later replies can remain pending. A failed
command rejects its own future. Awaiting a later success still returns its value.
**Later commands already sent can still commit.** A failed validation cannot undo an
autocommitted write. Use a [transaction](#validating-writes) for all-or-nothing writes.

Awaiting a failed command throws its error. Repeated awaits throw the same error.
A subsequent `synchronize()` reports the first failure that has not already been observed,
including one passed while awaiting a later result. It drains the queue and clears that
report so the next operation can proceed. Each failed future keeps its own error.

Doctrine executes SQL immediately and delivers results, SQL errors and validations through
the same futures. It synchronizes before accepting a 65th outstanding autocommit command.

### Explicit transaction

The native adapter uses one Sync per group. Awaiting any pending future synchronizes its
whole group. A failure affects every future in that group. Earlier successful groups keep
their results. The first failing validation takes precedence over a later server error in
the same group. A callback can read `$db->pipelineError` to chain that error. Doctrine
validates each command before executing the next statement in a transaction.

### Transactions inside a pipeline

Use `$db->transactions()` or `$db->atomic()` on the same connection for every boundary,
including in an injected [unit of work](../transactions/README.md#recommended-ownership).
Direct calls to the underlying client, another manager or SQL transaction commands
bypass coordination. An external transaction owner must synchronize before taking back
the session and roll back on failure.

```php
$sql = 'SELECT value FROM counters WHERE id = ?';
$before = $db->query($sql, [1]);
$db->transactions()->transactional(static function () use ($db): void {
    $db->execute('UPDATE counters SET value = value + 1 WHERE id = ?', [1])
        ->then(static function (int $count): void {
            if (1 !== $count) {
                throw new RuntimeException('Missing counter');
            }
        });
});
$after = $db->query($sql, [1]);

return [$before->await()->fetchOne(), $after->await()->fetchOne()];
```

- Before opening a transaction or creating a savepoint, the adapter finishes earlier commands.
  A pending failure prevents entry. Earlier autocommit writes stay committed.
- Before commit or savepoint release, all pending SQL and validations must succeed.
  `transactional()` rolls back a transaction it owns on failure. With manual transaction
  control, roll back if the transaction remains active.
- Rollback drains outstanding replies and permits recovery even if a command or validation
  failed. The failed futures retain their errors. After successful recovery the pipeline
  can continue in the enclosing transaction or in autocommit.

### Synchronization

Call `$db->synchronize()` before returning a successful response, acknowledging a message
or giving the session to another caller if work may still be pending. This also applies
to long-running workers between jobs. Synchronization alone leaves open transactions open.
A caught error in a transaction managed by this connection still prevents commit until
rollback or recovery through [atomic()](#recovering-from-a-failed-operation).

The native adapter reserves the session until the last reply has been consumed. It also
synchronizes at its [submission limits](#choose-a-connection). A future can keep its queue
alive after the connection variable goes out of scope. When PHP destroys a queue with
pending work or unobserved errors, it emits `E_USER_WARNING`. Cleanup discards a native
transport with unread replies. It never waits for results or runs validations. Garbage
collection may delay the warning, so applications should handle failure during execution.

[SQL errors](#sql-errors) preserve the original driver exception. Application exceptions
retain their type. Rollback cannot undo sequence increments or external effects.

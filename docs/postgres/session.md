# PostgreSQL sessions and futures

Use the [native connection](README.md) directly for application queries. Ultra storage components
accept [`Ultra\Postgres\Session`](../../src/Postgres/Runtime/Session.php) so they can also run on an
existing Doctrine connection. Share one session across repositories and pass its
`transactions()` manager to the [unit of work](../transactions/README.md#transaction-manager).

For example, the [IAM application](../../examples/iam/README.md#lecture-et-intégration-applicative)
uses the same session for its [authorization query](../../examples/iam/src/Authorization.php)
and its [mapped writes](../../examples/iam/src/Infrastructure/Runtime.php).
The [standalone demo](../../examples/iam/bin/demo.php) runs without Doctrine.

## Scope of the contract

The same contract supports [Mapped Table](../stored-state/mapped-table.md),
[Event Store](../event-sourcing/postgres.md), [Projection](../projections/README.md),
[CacheRefresh](../cache-refresh/README.md), [message queues](../message-handling/async.md),
[personal data](../personal-data/README.md) and [schema migrations](../schema/README.md#apply-from-symfony).

Components use PostgreSQL features such as advisory locks, JSONB, constraints and
transactional notifications. A session supplies positional binding, futures, cursors,
error diagnostics and transaction coordination. Applications can also
[compose SQL fragments](../sql/README.md).

## Choose a connection

The [complete package](../development.md#what-composer-installs) includes the driver and Doctrine integration.
Choose the dependencies for your installation before configuring the connection.

| Connection | Add to `ultra/ultra` | Install with individual packages |
| --- | --- | --- |
| Native PostgreSQL | Nothing | `ultra/postgres` |
| Existing Doctrine session | `doctrine/dbal:^4.0` | `ultra/postgres-doctrine` |
| Native pipeline on a Doctrine session | `doctrine/dbal:^4.0` | `ultra/postgres-doctrine` |

The [native driver](README.md#pipeline) sends each command as it is submitted.
By default it synchronizes before accepting a 33rd outstanding command. Set `pipelineSize: 1`
to validate before each subsequent command. It also synchronizes before a new command would
take the current batch of encoded requests over 1 MiB. A larger command can run alone.
Neither limit bounds result sizes. The [pipeline measurements](../research/postgres-store-pipelines.md#choosing-a-native-pipeline-limit)
compare the cost of successful batches and early conflicts. To retain the previous native
limit, set `pipelineSize: 64` explicitly.

The driver can read early replies to make room for more writes. Reading ahead does not
resolve futures or invoke `then()` callbacks. A submission can wait for socket capacity
or trigger [synchronization](#execution) at either limit.

```php
$db = new Ultra\Postgres\Connection($dsn, pipelineSize: 64);
```

Use the Doctrine adapter to keep an existing Doctrine DBAL 4 connection, its middleware
and its transaction manager semantics. This adapter executes each command immediately.
Constructing the adapter and obtaining its transaction manager keep the connection lazy.
Pass an optional `isolationLevel` to override isolation for transactions that the manager owns.

```php
$db = new Ultra\Postgres_Doctrine\Connection($doctrine);
```

If other participants need Doctrine and you want native pipelining,
configure the [Ultra driver for Doctrine](README.md#doctrine-dbal) and borrow its
current session. Doctrine owns the transaction. The native driver bypasses Doctrine middleware for queries and writes
and follows reconnections. Opening a second connection to the same DSN would split the transaction.

```php
$db = new Ultra\Postgres_Doctrine\Connection($doctrine, pipelineSize: 32);
```

## Migrating an application

- Replace `ultra/dbal` and `ultra/dbal-postgres` with `ultra/postgres`. Pass the DSN directly
  to `Ultra\Postgres\Connection`. Replace synchronous `exec()` calls with `execute()->await()`
  and await `query()` before reading the cursor. Submit one statement per call.
- Replace `ultra/dbal-doctrine` and `ultra/postgres-dbal` with `ultra/postgres-doctrine`.
  Use `Ultra\Postgres_Doctrine\Driver` for Doctrine's `driverClass` when using the Ultra driver.
  Replace `Pipeline::connection()` with the adapter's `pipelineSize` option.
- Change the injected interface and Symfony service ID from `Ultra\Dbal\Connection` to
  `Ultra\Postgres\Session`. The shared cursor type is `Ultra\Postgres\Rows`.
  Catch [PostgresException](#sql-errors) or a specific subclass.
- For an old array-based pipeline, submit the commands, retain the futures and await the
  results. Wrap the group in a transaction when the statements must commit together.

## Decorating SQL operations

Extend [SessionDecorator](../../src/Postgres/Runtime/SessionDecorator.php) and pass the decorated
connection to Ultra. It forwards every operation to `$this->inner`, including transaction management.
A single override sees submissions from every repository using this connection.
For example, an application can apply its row-level security policy before each query
and write.

```php
use Ultra\Postgres\{Session, SessionDecorator, Future};

final class RlsConnection extends SessionDecorator
{
    public function __construct(Session $inner, private readonly Roles $roles)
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

The application supplies `Roles::apply(Session $inner)`. Require an active transaction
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
prefix `ultra_postgres_atomic_` for Ultra.
For example, a [refresh worker](../cache-refresh/README.md#transaction-lifetime) holds a work
lock, rolls back a failed batch and records the retry before committing.

A savepoint covers database changes. It cannot reset a transaction manager marked rollback-only,
restore application buffers or reverse external effects. For work that should fail the entire
transaction, use the [transaction manager](../transactions/README.md#transaction-manager).
Pipelines only group commands. They add no transaction boundaries or savepoints.

## SQL errors

PostgreSQL sessions classify failures from `query()` and `execute()`
by SQLSTATE. All exceptions below extend [PostgresException](../../src/Postgres/Runtime/PostgresException.php)
in `Ultra\Postgres`. An unknown or missing SQLSTATE yields `PostgresException` itself.
The table lists the codes used by PostgreSQL. A different driver may return a less specific
code for the same failure, such as a duplicate key.

| SQLSTATE | Exception | Catch together with |
| --- | --- | --- |
| `23505` | `UniqueConstraintViolation` | `ConstraintViolation` |
| `23503` | `ForeignKeyViolation` | `ConstraintViolation` |
| `23502` | `NotNullViolation` | `ConstraintViolation` |
| `23514` | `CheckViolation` | `ConstraintViolation` |
| `23P01` | `ExclusionViolation` | `ConstraintViolation` |
| `40001` | `SerializationFailure` | `PostgresException` |
| `40P01` | `DeadlockDetected` | `PostgresException` |
| `55P03` | `LockNotAvailable` | `PostgresException` |

Inspect `sqlState`, `sql` and `params` for the available command details. Native errors carry
PostgreSQL diagnostics directly in `fields`. Errors translated from Doctrine retain the
Doctrine exception in `getPrevious()`. Both paths expose `constraintName`
when the server supplies it, including through Doctrine. The property is null when structured
diagnostics are unavailable, including with Doctrine's PDO and ext-pgsql drivers.

For example, handle only the expected duplicate after `atomic()` has rolled back.

```php
use Ultra\Postgres\UniqueConstraintViolation;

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
the whole operation. Ultra never retries a command automatically.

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

## Batching store reads

Store reads return `Future` values. Submit independent reads before awaiting their
results. Give the adapters the same `Ultra\Postgres\Session` instance so their
queries share the [implicit pipeline](#execution).

```php
$orders = $states->observeMany(OrderState::class, $orderIds);
$history = $events->load($query);

$statesById = $orders->await();
$page = $history->await();
```

[Message handling](../message-handling/README.md#database-pipelines) can synchronize
the shared session after a handler finishes. Independent sessions have separate
queues. Pipelining alone provides neither a transaction nor a common snapshot.

- `then()` maps a result synchronously. A driver may invoke it while processing
  replies and reject new SQL from that callback.
- [Futures](../../src/Postgres/Runtime/Futures.php) supplies `value($value)` for
  immediate results and `all($reads)` for keyed groups. `after($read, $work)`
  first awaits its input outside driver validation. Its callback may issue
  dependent SQL, for example to hydrate [collections](../stored-state/README.md#reads-and-observations)
  or continue [replay](../event-sourcing/states.md#replay-across-pages).
- `Futures::finally($read, $release)` runs cleanup when the returned future is
  awaited, including on failure. For an immediate value it runs at once.
- Await the final future inside the intended unit of work. A continuation can
  run immediately on a completed value or wait for its own `await()`. Synchronizing
  the connection alone only finishes submitted SQL and its driver callbacks.
  Repeated awaits reuse the result or rethrow the failure.

## Execution

Every connection has an implicit pipeline. Submit independent commands first, then read
their results. The session contract returns `Future<Rows>` from `query()` and `Future<int>` from
`execute()`. Native queries return the more specific `Future<Result>`.
Submission can fail immediately, for example during parameter encoding. **A returned future
does not confirm that the command succeeded.** Observe it with `await()`, synchronize the
connection, or let its transaction manager validate the work before commit.

Use `$db->query($sql)->await()->fetchOne()` to read a value or `$db->execute($sql)->await()`
to get the affected row count. Repeated awaits return the same value, including the same
forward cursor at its current position. `fetchAllAssociative()` and `fetchAllNumeric()` consume
only the remaining rows and return an empty list once the cursor is exhausted.

Use positional `?` markers and a list of scalar values or null. Encode domain values, arrays,
dates and binary payloads explicitly before submission. Floats use PHP string conversion.
The native driver sends booleans as PostgreSQL text. The Doctrine adapter binds booleans,
integers and nulls with their corresponding Doctrine parameter types. Returned values follow
the driver's decoding. Use SQL casts or column codecs when types matter. `Sql::identifier()`
double-quotes a single name, including literal dots, for PostgreSQL.

When migrating, remove `Connection::pipeline()` wrappers. All repositories on the same
connection share its queue. Replace the old callback exit with `$db->synchronize()` where
the caller needs to confirm all outstanding work. In particular, await a standalone write
before reporting success or taking an external action that depends on it. Use one SQL
statement per call with the native driver, which uses the extended query protocol.

A repository can use `then()` to expose a typed value without waiting for a cursor.

```php
use Ultra\Postgres\{Session, Future, Rows};

final readonly class Documents
{
    public function __construct(private Session $db) {}

    /** @return Future<int> */
    public function count(): Future
    {
        return $this->db->query('SELECT count(*) FROM documents')
            ->then(static fn(Rows $rows): int => (int) $rows->fetchOne());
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

The native driver sends a Sync with each command. Awaiting a future reads replies in order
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

On a standalone native connection, `beginTransaction()` sends `BEGIN` immediately and
returns before PostgreSQL confirms it. `isTransactionActive()` is already true locally.
The first group of queries and writes shares one Sync with `BEGIN`. The control command
does not consume a slot in the group or change command indexes.

The transaction callback can therefore start before the server accepts `BEGIN`.
If PostgreSQL rejects it, the server skips the group and its futures report the opening
error. Call `$db->synchronize()` after opening if the application needs confirmation
before proceeding. An empty transaction, a savepoint or a synchronous operation also
confirms a pending `BEGIN` before proceeding. Doctrine retains its own transaction
boundaries even when the adapter borrows the native driver for queries and writes.

The native driver uses one Sync per group. Awaiting any pending future synchronizes its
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

The native driver reserves the session until the last reply has been consumed. It also
synchronizes at its [submission limits](#choose-a-connection). A future can keep its queue
alive after the connection variable goes out of scope. When PHP destroys a queue with
pending work or unobserved errors, it emits `E_USER_WARNING`. Cleanup discards a native
transport with unread replies. It never waits for results or runs validations. Garbage
collection may delay the warning, so applications should handle failure during execution.

See [SQL errors](#sql-errors) for diagnostics. Application exceptions
retain their type. Rollback cannot undo sequence increments or external effects.

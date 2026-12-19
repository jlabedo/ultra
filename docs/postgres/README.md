# PostgreSQL driver

[ultra/postgres](../../src/Postgres/Runtime/composer.json) speaks PostgreSQL protocol 3.0 directly over PHP streams.
It requires PHP 8.5. PDO, pgsql, libpq and Doctrine are optional. TLS uses PHP's OpenSSL support.
[ultra/postgres-dbal](../../src/Postgres/Doctrine/composer.json) provides the optional Doctrine DBAL 4 adapter.

## Connection and queries

```php
use Ultra\Postgres\Connection;
use Ultra\Postgres\Result;

$db = new Connection('pgsql:host=127.0.0.1;port=55432;dbname=ultra_test', 'ultra', 'ultra');
$db->exec('CREATE TEMP TABLE scores (id integer PRIMARY KEY, score integer)');
$db->exec('INSERT INTO scores VALUES (?, ?)', [1, 21]);

$read = $db->prepare('SELECT score FROM scores WHERE id = :id');
$read->execute(['id' => 1]);
$score = $read->fetchColumn(); // 21
```

The constructor accepts a semicolon-separated `pgsql:` DSN, a PostgreSQL URL or a parameter array.
URL schemes include `postgres`, `postgresql`, `pgsql`, `pdo-pgsql` and `ultra-pgsql`.
Pass credentials separately to override the DSN. Use a directory as `host` for a Unix socket.
The default host is localhost, port 5432. The database defaults to the user name.
`application_name`, startup `options` and `connect_timeout` are supported. The timeout in seconds
also applies to socket I/O and defaults to 30. The client requires UTF-8.

Remote hosts default to `sslmode=verify-full`. Loopback and Unix sockets default to `disable`.
Use `sslrootcert` for a private CA and `sslcert` and `sslkey` for a client certificate.
`verify-ca` checks the certificate chain only, `require` encrypts without verifying identity,
and `prefer` also permits plaintext when the server declines TLS. Use `verify-full` on untrusted networks.
The driver handles trust or peer access, SCRAM-SHA-256, legacy MD5 and password authentication.
SCRAM uses the supplied password bytes directly. Supply normalized credentials for non-ASCII passwords.
Channel binding, GSSAPI and multi-host failover are unsupported.

Use `query($sql, $params)` for a one-off execution. Native `prepare()` checks parameter markers locally.
The first `execute()` or `executeQuery()` sends Parse, Bind, Describe and Execute with a single Sync.
PostgreSQL reports SQL errors at that point. Reading `columnCount()`, `getColumnMeta()` or `columns`
before execution requests a separate server description and can surface those errors earlier.

By default, the server retains a named statement and the client caches its column description.
PostgreSQL decides whether to reuse a generic plan according to `plan_cache_mode`.
Destroying the statement or calling `$statement->release()` queues a protocol Close on the next
exchange. Explicit release preserves buffered results and bindings. The next execution prepares
the statement again. Avoid manually deallocating live statements.
Use `prepare($sql, named: false)` to parse an unnamed statement on each execution.
Both modes send parameters separately from SQL.

`exec()` returns the last command's affected row count. Simple queries without parameters can contain
several commands. Use `nextRowset()` to advance through their results.

- Choose positional `?`, named `:name` or PostgreSQL `$1` markers per statement. Supply a zero-based list
  or a map with optional leading colons. Repeat a name to reuse one value. In prepared or parameterized
  SQL write `??` for a literal question mark, including JSON operators. Keep standard-conforming strings enabled.
- Values travel in Bind messages. `bindParam()` holds a reference and `bindValue()` captures a value.
  Both accept one-based positions or names. A parameter array overrides bindings for that execution.
  Use `Statement::PARAM_LOB` for raw bytea strings. Streams are read from their current position.
  Use `escapeIdentifier()` for a single identifier and `quote()` for a literal when binding is impossible.
- `execute()` updates the statement cursor. `executeQuery()` returns an independent result.
  Results support iteration, `fetch()`, `fetchAll()`, `fetchObject()`, `fetchColumn()`, `bindColumn()`,
  `setFetchMode()`, `rowCount()`, `columnCount()`, `getColumnMeta()` and `closeCursor()`.
  The default is `Result::FETCH_ASSOC`. Other modes are `FETCH_NUM`, `FETCH_BOTH`, `FETCH_OBJ`,
  `FETCH_BOUND`, `FETCH_COLUMN` and, with `fetchAll()`, `FETCH_KEY_PAIR`.
  Booleans, integers, floats, bytea and nulls become native PHP values. Other types, including
  exact numerics, timestamps, arrays and JSON, retain their PostgreSQL text representation.
- Use `beginTransaction()`, `commit()`, `rollBack()` and `inTransaction()`. The server reports transaction state
  even for explicit SQL commands. Prefer `INSERT ... RETURNING` for generated keys.
  `lastInsertId()` reads the last sequence value and accepts an optional sequence name.
- `getAttribute()` exposes the driver name, server version, timeout, error mode, default fetch mode and
  prepare emulation flag. Set `Connection::ATTR_DEFAULT_FETCH_MODE` through the fourth constructor argument
  or `setAttribute()`. Set `ATTR_TIMEOUT` at construction. Native prepares and exceptions are always enabled.
  The API shares common PDO constants and method conventions. It has its own types and omits scrollable
  cursors, custom class hydration and other PDO attributes.

## Pipeline

```php
[$before, $update, $after] = $db->pipeline([
    [$read, ['id' => 1]],
    ['UPDATE scores SET score = score * 2 WHERE id = ?', [1]],
    [$read, ['id' => 1]],
]);

$values = [$before->fetchColumn(), $update->rowCount(), $after->fetchColumn()]; // [21, 1, 42]
```

Each item is a SQL string, a prepared statement from this connection, or a pair containing either
one and its parameters. Each item runs one command. A bare statement uses its bound values.
The client builds the batch before sending it. PostgreSQL receives extended-protocol commands with
a single final Sync and executes them sequentially. A named statement first used in the batch is
parsed once, even when it appears multiple times. SQL strings use unnamed statements.
There is no per-command round trip. The call returns one independent result per item in order.

The socket stays non-blocking from the first write through the final Sync, even for small batches.
When a write cannot finish, the driver waits for either direction to become ready and buffers
incoming replies while sending the remaining bytes. This prevents a large early result from
blocking the server while the client is still sending later commands. Once Sync is fully sent,
the driver can use blocking reads to finish the exchange.

The PHP call waits for completion. The driver buffers wire rows and decodes them on fetch.
Bound the batch size by both request and result volume. Use separate calls for dependent
parameters or streaming COPY.

Without explicit transaction commands, the batch runs in one implicit transaction. On a server error
PostgreSQL skips the remaining commands and rolls back that transaction. Within an existing transaction
the caller must roll back or recover to a savepoint. Keep transaction control outside the batch for
predictable recovery. The driver consumes ReadyForQuery before throwing `PostgresException`.
Its `pipelineIndex` is zero-based, or null for errors outside a command such as a deferred constraint
failure at Sync. The `completedRowCounts` list contains the row counts of commands acknowledged
before the error, in order. It excludes any partial result of the failed command. These counts
describe execution even when the transaction rolls back.
Inspect `sqlState` and `fields` for server diagnostics. Connections and statements also
expose `errorCode()` and `errorInfo()`. Transport failures close the connection. A lost reply can leave
the outcome of a write unknown.

## PostgreSQL operations

- `copyFrom('COPY scores FROM STDIN', $chunks)` takes an iterable of string chunks.
  `copyTo('COPY scores TO STDOUT', $consume)` invokes a callback with each chunk. Supply one complete
  COPY command and format bytes according to its options. Both methods return the row count.
- `lobCreate()` returns an OID. Use `lobWrite($oid, $bytes, $offset)`, `lobRead($oid, $offset, $length)`
  and `lobUnlink($oid)` for large objects. Group related operations in a transaction.
- Issue `LISTEN` and `NOTIFY` as SQL. `getNotify($timeoutMilliseconds)` returns a map with `message`
  (channel), `pid` and `payload`, or false on timeout. It polls by default. Use `getPid()` for the
  session PID and `parameterStatus($name)` for server-reported settings. `setNoticeCallback()` receives
  server notice messages. Avoid reusing the busy connection inside callbacks.

## Doctrine DBAL

With `ultra/ultra`, require `doctrine/dbal:^4.0` explicitly. With individual packages, install
`ultra/postgres-dbal`. See [connection choices](../dbal/README.md#choose-a-connection) for sharing a session.

```php
$dbal = Doctrine\DBAL\DriverManager::getConnection([
    'driverClass' => Ultra\Postgres_DBAL\Driver::class,
    'host' => '127.0.0.1',
    'port' => 55432,
    'dbname' => 'ultra_test',
    'user' => 'ultra',
    'password' => 'ultra',
]);
$results = $dbal->getNativeConnection()->pipeline(['SELECT 1', 'SELECT 2']);
```

DBAL uses unnamed statements, including for repeated calls to a DBAL statement. Each parameterized
execution takes one round trip and leaves no named statement to close. To reuse a named statement,
call `$dbal->getNativeConnection()->prepare($sql)`.

The native client shares DBAL's session. Let DBAL manage transaction boundaries and nesting.
Native calls bypass DBAL middleware, value conversion and exception translation.

Use `Ultra\Postgres_DBAL\Pipeline` to translate server errors to the same DBAL exceptions as
ordinary queries. It resolves the current native connection at execution time. Each command
pairs a SQL string or a native statement from the same session with positional values.
Parameters and results use the native driver and the calls bypass DBAL middleware. When PostgreSQL
identifies the failed command, the exception's `getQuery()` includes its SQL and parameters.
A failure at Sync has no associated query. Use `Pipeline::completedRowCounts($error)` on a DBAL
driver exception to inspect the acknowledged commands as described [above](#pipeline).

```php
$pipeline = new Ultra\Postgres_DBAL\Pipeline($dbal);
$select = $pipeline->client()->prepare('SELECT ?::int');
[$first, $second] = $pipeline->execute([[$select, [1]], [$select, [2]]]);
```

With `ultra/dbal-postgres` and `ultra/dbal-doctrine`, `$pipeline->connection(64)` exposes the same session through
[Ultra DBAL](../dbal/README.md#choose-a-connection). [Mapped Table](../stored-state/mapped-table.md#pipelined-flushes)
uses its futures to validate affected row counts. This API reports `Ultra\Dbal\DatabaseException`
for failed SQL commands. Its [connection-scoped pipeline](../dbal/README.md#execution)
is implicit and supports progressive reads in autocommit and grouped validation in a transaction.
Await the last outstanding reply or call `synchronize()` before using the underlying session
directly. Synchronization also reports earlier unobserved failures.
The driver's array-based `pipeline()` and the Doctrine bridge's `execute()` return the whole batch.

## Persistent connections for test suites

Enable persistence to reuse an authenticated PostgreSQL session across successive DBAL connections
and Symfony kernel restarts in the same PHP process. Each PHPUnit or ParaTest worker has its own cache.
The cache lives for one PHP execution. It does not survive separate PHP-FPM requests or PHPUnit process isolation.

For DoctrineBundle with a `postgresql://` URL, put this in `config/packages/test/doctrine.yaml`.
The URL scheme must match the key under `driver_schemes`. For `postgres://`, use `postgres` instead.

```yaml
doctrine:
    dbal:
        driver_schemes:
            postgresql: Ultra\Postgres_DBAL\Driver
        url: '%env(resolve:DATABASE_URL)%'
        charset: UTF8
        persistent: true
```

With separate host, port, user, password and database settings, use
`driver_class: Ultra\Postgres_DBAL\Driver`, `charset: UTF8` and `persistent: true`.
Remove any inherited URL in that case, since a driver selected by the URL overrides `driver_class`.
In the DBAL example above, add `'persistent' => true` to the connection parameters.
The driver also accepts `driverOptions[Connection::ATTR_PERSISTENT]` when `persistent` is absent.
To opt in directly from PHP, use the native client’s constructor option.

```php
$db = new Ultra\Postgres\Connection($dsn, options: [
    Ultra\Postgres\Connection::ATTR_PERSISTENT => true,
]);
try {
    $pid = $db->getPid();
} finally {
    $db->close();
}
```

- DoctrineBundle closes DBAL connections at kernel shutdown. If tests retain the same kernel,
  call `$dbal->close()` in teardown to end a session's use by one test. With the native API,
  call `close()` explicitly when retaining statements. Otherwise the session becomes available
  when the last connection or statement owning it is destroyed.
- A release rolls back any open or failed transaction and runs `DISCARD ALL`. This clears
  temporary tables, prepared statements, session settings, advisory locks and subscriptions.
  **Committed data remains in the database.** Use fixtures or test transactions for data isolation.
  Recreate session settings and statements after reconnecting. Old native handles obtained
  through DBAL and their statements expire on DBAL close.
- The driver keeps one idle connection per configuration, including credentials, TLS and timeout.
  Concurrent borrowers receive separate sessions. A failed reset or a detected idle disconnect
  causes the driver to discard the socket. Application commands are never replayed automatically.
  `Ultra\Postgres\Connection::clearPersistentConnections()` closes idle sockets only.
- Check reuse with `SELECT pg_backend_pid()` before and after a kernel restart. To exercise
  the repository's DBAL fixtures with persistence enabled, use the following test URL.

```bash
ULTRA_TEST_POSTGRES_DSN='ultra-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test?persistent=1' bin/phpunit
```

## Optional native decoding

Load the [binary extension](../../tools/binary-format/README.md#build-and-test)
to accelerate result decoding in both the driver and its DBAL adapter. Detection
is automatic. Without the extension, Ultra keeps using PHP's built-in `unpack()`
even when another library has installed the legacy BinaryFormat polyfill.

The extension reads frame lengths and decodes multi-column rows on demand.
The driver caches separate numeric and associative layouts with each result
description. The [row format](../../tools/binary-format/README.md#migration)
uses a signed length with a null marker of -1. Native multi-column boolean
fields accept the PostgreSQL text bytes `t` and `f`. Other tags raise
`Binary\DecodeException`. For unbound `FETCH_NUM` and `FETCH_ASSOC`, `fetchAll()`
can decode the remaining independent buffers in one call to `unpackAll()`. Duplicate aliases
use positional decoding to preserve the last value. Single-column reads,
`fetchColumn()` and rows containing `bytea` keep their specialized PHP decoders.

PostgreSQL still sends text values. The acceleration does not change server
result formats, batching, round trips or when PHP values are materialized.
See [the DBAL comparison](../../tools/binary-format/README.md#compare-dbal-decoding-paths)
to measure the cost of each implementation.

## Verification and performance

The [pipeline experiment](../research/postgres-pipeline-flush.md) compares first-result latency
and total time with selective Flush, per-command Sync and [simulated network delay](../research/postgres-pipeline-flush.md#network-delay).

Use the [development setup](../development.md#tests) and the [driver guarantees](../../src/Postgres/Tests).
Each benchmark except `benchPipelinePayload` runs 100 queries per revolution.
The [DBAL benchmark](../../src/Postgres/Tests/Benchmark/DbalBench.php)
includes preparation on each call with the default Ultra and PDO adapters.
The `Associative` and `Numeric` subjects read the same 32 rows of six columns with
`fetchAllAssociative()` and `fetchAllNumeric()`. They verify column order, keys and PHP types,
including booleans, nulls and exact decimals.
The [native benchmark](../../src/Postgres/Tests/Benchmark/DriverBench.php) measures fresh Ultra statements,
serial reuse of a named statement with Ultra and PDO, and pipelined reuse with Ultra.
`benchPipelinePayload` sends two queries in one batch, a prepared integer read followed by
an anonymous query that returns the byte length of a 15, 17, 256 or 1024 KiB text parameter.
The small reply keeps the measurement focused on sending the parameter. Compare revisions
at the same payload size with `--filter=benchPipelinePayload`.
The two `Rows` subjects fetch 32 integers per execution with `fetchAll(FETCH_COLUMN)`.
The two `SelectedColumn` subjects return five columns per row and use `setFetchMode(FETCH_COLUMN, 1)`
to read the second column across 32 rows with `fetchAll()`.
The DBAL `Alternating` subjects switch between an integer and a text column on successive queries.
The remaining subjects fetch one integer per query.
Use a `pdo-pgsql` URL and the PDO PostgreSQL extension for the full comparison.
Connection setup, warmup and result validation run outside timed revolutions.
Network latency and query cost determine how much pipelining helps.

```bash
bin/phpunit src/Postgres/Tests
ULTRA_TEST_POSTGRES_DSN=ultra-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test bin/phpunit
bin/phpbench run src/Postgres/Tests/Benchmark --report=aggregate --iterations=10 --revs=30
```

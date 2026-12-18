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

Use `query($sql, $params)` for a one-off execution. `prepare()` parses a named statement on the server
and caches its column description. Its executions reuse that statement and its metadata. Releasing it queues
a protocol Close on the next exchange. Avoid manually deallocating live statements.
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
  The API shares common PDO constants and method conventions. It has its own types and omits persistent
  connections, scrollable cursors, custom class hydration and other PDO attributes.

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
a single final Sync and executes them sequentially. There is no per-command round trip.
Large writes drain incoming data concurrently. The call returns one independent result per item in order.
The driver buffers wire rows and decodes them on fetch. Bound the batch size by both request and result
volume. Use separate calls for dependent parameters or streaming COPY.

Without explicit transaction commands, the batch runs in one implicit transaction. On a server error
PostgreSQL skips the remaining commands and rolls back that transaction. Within an existing transaction
the caller must roll back or recover to a savepoint. Keep transaction control outside the batch for
predictable recovery. The driver consumes ReadyForQuery before throwing `PostgresException`.
Its `pipelineIndex` is zero-based, or null for errors outside a command such as a deferred constraint
failure at Sync. Inspect `sqlState` and `fields` for server diagnostics. Connections and statements also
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

The native client shares DBAL's session. Let DBAL manage transaction boundaries and nesting.
Native calls bypass DBAL middleware, value conversion and exception translation.

## Verification and performance

Use the [development setup](../development.md#tests) and the [driver guarantees](../../src/Postgres/Tests).
The [benchmark](../../src/Postgres/Tests/Benchmark/DriverBench.php) compares 100 prepared integer
reads per revolution. The serial and pipeline subjects use Ultra. The PDO baseline needs a
`pdo-pgsql` URL and the PDO PostgreSQL extension. Setup, warmup and result validation are outside
timed revolutions. Network latency and query cost determine how much pipelining helps.

```bash
bin/phpunit src/Postgres/Tests
ULTRA_TEST_POSTGRES_DSN=ultra-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test bin/phpunit
bin/phpbench run src/Postgres/Tests/Benchmark --report=aggregate --iterations=10 --revs=30
```

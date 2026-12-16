<?php

declare(strict_types=1);

namespace Ultra\PersonalData\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\StreamRead;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\PersonalData\InMemoryPersonalDataStorage;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData\SubjectErased;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\PersonalData_Postgres\TextIndex;
use Ultra\Testing\Concurrent\Cluster;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

#[CoversNamespace('Ultra\PersonalData')]
#[CoversNamespace('Ultra\PersonalData_Postgres')]
final class PersonalDataTest extends TestCase
{
    private ?Connection $connection = null;
    private string $prefix;
    private array $cleanup = [];

    public static function stores(): iterable
    {
        yield 'memory' => ['memory'];
        yield 'postgres' => ['postgres'];
    }

    public static function journals(): iterable
    {
        yield 'memory' => ['memory'];
        foreach (PostgresTestSupport::supportedImplementations() as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('stores')]
    public function test_versions_are_snapshots_and_erasure_covers_only_one_subject(string $backend): void
    {
        [$data, $work] = $this->fixture($backend);
        $subject = new Subject('student:1', '0');
        $other = new Subject('student', '1:0');
        $value = ['name' => "Zoë\0", 'optional' => null, 'nested' => [1.0, false, 42]];
        $previous = $work->run(fn() => $data->record($subject, 'identity', $value));
        $now = $data->record($subject, 'identity', []);
        $different = $data->record($other, 'identity', ['name' => 'B']);
        $references = ['b' => $different, 0 => $previous, 5 => $now, 'again' => $previous];
        self::assertNotEquals($previous, $now);
        self::assertSame(
            ['b' => ['name' => 'B'], 0 => $value, 5 => [], 'again' => $value],
            $data->resolveMany($references),
        );
        $work->flush();
        self::assertFalse($data->hasPendingChanges());
        $data->erase($subject);
        self::assertNull($data->resolve($previous));
        $data->clear();
        self::assertSame($value, $data->resolve($previous));
        $last = $data->record($subject, 'identity', ['name' => 'C']);
        $data->erase($subject);
        self::assertNull($data->resolve($last));
        $work->flush();
        $work->run(fn() => $data->erase($subject));
        self::assertSame(
            ['b' => ['name' => 'B'], 0 => null, 5 => null, 'again' => null, 'last' => null],
            $data->resolveMany($references + ['last' => $last]),
        );
    }

    #[DataProvider('stores')]
    public function test_erasing_a_category_closes_all_its_versions_and_preserves_other_categories(string $backend): void
    {
        [$data, $work] = $this->fixture($backend);
        $customer = new Subject('customer', '1');
        $old = $data->record($customer, 'address', ['street' => 'First']);
        $other = $data->record(new Subject('customer', '2'), 'address', ['street' => 'Second']);
        $geo = $data->record($customer, 'geography', ['postalCode' => '01234']);
        $work->flush();

        $new = $data->record($customer, 'address', ['street' => 'Third']);
        $data->erase($customer, 'address');
        $name = $data->record($customer, 'identity', ['name' => 'Ada']);
        $references = [$old, $new, $geo, $name, $other];
        $expected = [null, null, ['postalCode' => '01234'], ['name' => 'Ada'], ['street' => 'Second']];
        self::assertSame($expected, $data->resolveMany($references));
        $work->flush();
        self::assertSame($expected, $data->resolveMany($references));

        $work->run(fn() => $data->erase($customer, 'identity'));
        $work->run(fn() => $data->erase($customer, 'identity'));
        $updated = $work->run(fn() => $data->record($customer, 'geography', ['postalCode' => '44000']));
        try {
            $work->run(function () use ($data, $customer): void {
                $data->erase($customer, 'geography');
                $data->record($customer, 'address', ['street' => 'Late']);
            });
            self::fail('A later erasure must preserve the first category marker.');
        } catch (SubjectErased) {
            self::assertSame([null, ['postalCode' => '44000']], $data->resolveMany([$name, $updated]));
        }

        $work->run(fn() => $data->erase($customer));
        $work->run(fn() => $data->erase($customer, 'geography'));
        self::assertSame([null, null, null, null, ['street' => 'Second']], $data->resolveMany($references));
        $this->expectException(SubjectErased::class);
        $work->run(fn() => $data->record($customer, 'newCategory', []));
    }

    #[DataProvider('stores')]
    public function test_abandoned_and_unknown_references_are_not_erased_values(string $backend): void
    {
        [$data, $work] = $this->fixture($backend);
        $subject = new Subject('tenant', 'a');
        $known = $work->run(fn() => $data->record($subject, 'identity', ['name' => 'before']));
        $lost = $data->record($subject, 'identity', []);
        $data->clear();
        try {
            $work->run(function () use ($data, $subject, $work, $known): void {
                $data->erase($subject);
                $work->flush();
                self::assertNull($data->resolve($known));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $error) {
            self::assertSame('rollback', $error->getMessage());
        }
        self::assertSame(['name' => 'before'], $data->resolve($known));
        $this->expectException(\UnexpectedValueException::class);
        $data->resolveMany([$known, $lost]);
    }

    #[DataProvider('journals')]
    public function test_multi_subject_events_replay_unchanged_after_erasure_and_failed_writes_roll_back(string $backend): void
    {
        [$data, $work, $events] = $this->fixture($backend, journal: true);
        $student = new Subject('student', '1');
        $tutor = new Subject('tutor', '1');
        $query = StreamQuery::forStream(new DomainIdentifier('student', '1'));
        $stale = $events->load($query)->appendCondition();
        $ids = ['student' => '1', 'tutor' => '1'];
        $name = $data->record($student, 'identity', ['name' => 'Ada']);
        $mentor = $data->record($tutor, 'identity', ['name' => 'Grace']);
        $events->append([new Event('assigned', ['name' => $name->id, 'mentor' => $mentor->id], $ids)], $stale);
        $work->flush();
        $before = $events->load($query);
        $data->erase($student);
        $work->flush();
        $after = $events->load($query, to: $before->checkpoint);
        self::assertEquals($before->events, $after->events);
        self::assertSame($before->sequences, $after->sequences);
        $pages = $events->loadMany([new StreamRead($query), new StreamRead(StreamQuery::all())]);
        foreach ($pages as $page) {
            self::assertEquals($before->checkpoint, $page->checkpoint);
            $payload = $page->events[0]->payload;
            self::assertNull($data->resolve(new Reference($payload['name'])));
            self::assertSame(['name' => 'Grace'], $data->resolve(new Reference($payload['mentor'])));
        }
        try {
            $work->run(function () use ($data, $student, $events, $ids): void {
                $late = $data->record($student, 'identity', ['name' => 'Late']);
                $events->append([new Event('changed', ['name' => $late->id], $ids)]);
            });
            self::fail('An erased subject must reject future writes.');
        } catch (SubjectErased) {
            self::assertEquals($before, $events->load($query));
        }

        try {
            $work->run(function () use ($data, $tutor, $events, $ids, $stale, $work): void {
                $data->erase($tutor);
                $work->flush();
                $events->append([new Event('changed', [], $ids)], $stale);
            });
            self::fail('The stale append must roll back the preceding erasure.');
        } catch (ConcurrencyException) {
            self::assertSame(['name' => 'Grace'], $data->resolve($mentor));
        }
    }

    public function test_resolution_batches_reads_and_never_treats_corruption_as_erasure(): void
    {
        $trace = new SqlTrace();
        [$data, $work] = $this->fixture('postgres', trace: $trace);
        $trace->clear();
        $references = [];
        for ($i = 0; $i < 1000; ++$i) {
            $references[] = $data->record(new Subject('sender', (string) $i), 'identity', [$i]);
        }
        self::assertSame([], $data->resolveMany([]));
        $expected = $data->resolveMany($references);
        self::assertSame([], $trace->entries());
        $work->flush();
        self::assertCount(1, array_filter(array_column($trace->entries(), 'sql')));
        $trace->clear();
        self::assertSame([...$expected, ...$expected], $data->resolveMany([...$references, ...$references]));
        self::assertCount(1, $trace->entries());
        $this->connection->executeStatement("UPDATE {$this->prefix}records SET payload = 'null' WHERE id = ?", [
            $references[0]->id,
        ]);
        $this->expectException(\UnexpectedValueException::class);
        $data->resolve($references[0]);
    }

    public function test_delivery_after_erasure_carries_only_the_original_reference(): void
    {
        [$data, $work] = $this->fixture('memory');
        $subject = new Subject('student', '1');
        $name = $work->run(fn() => $data->record($subject, 'identity', ['name' => 'Ada']));
        $codec = new MapperAsyncEnvelopeCodec(new UltraNormalizer(generationNamespace: 'PersonalDataTests\\Queue'));
        $encoded = $codec->encode(new AsyncEnvelope(new Enrollment($name), MessageContext::fromArray([])));
        self::assertSame(['identity' => $name->id], json_decode($encoded->body, true, flags: JSON_THROW_ON_ERROR));

        $work->run(fn() => $data->erase($subject));
        $delivered = $codec->decode($encoded->body, $encoded->headers, $encoded->attributes);
        self::assertEquals($name, $delivered->message->identity);
        self::assertNull($data->resolve($delivered->message->identity));
    }

    public static function erasureScopes(): iterable
    {
        yield 'whole subject' => [null];
        yield 'one category' => ['identity'];
    }

    #[DataProvider('erasureScopes')]
    public function test_pending_erasure_discards_data_before_sql_and_blocks_new_writes(?string $category): void
    {
        $trace = new SqlTrace();
        [$data, $work] = $this->fixture('postgres', trace: $trace);
        $subject = new Subject('student', '1');
        $first = $work->run(fn() => $data->record($subject, 'identity', ['name' => 'Ada']));
        $trace->clear();
        $last = $data->record($subject, 'identity', ['name' => 'Augusta']);
        $data->erase($subject, $category);
        try {
            $data->record($subject, 'identity', ['name' => 'No']);
            self::fail('An erasure already in the buffer must reject the write immediately.');
        } catch (SubjectErased) {
            $work->flush();
        }
        self::assertStringNotContainsString('Augusta', serialize($trace->entries()));
        self::assertCount(2, array_filter(array_column($trace->entries(), 'sql')));
        self::assertSame([null, null], $data->resolveMany([$first, $last]));
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                "SELECT count(*) FROM {$this->prefix}records WHERE subject IS NULL AND category IS NULL AND payload IS NULL",
            ),
        );
    }

    public function test_text_search_matches_current_projection_references_across_changes_and_erasures(): void
    {
        $name = new TextIndex('identity', 'lastName', ignoreCase: true);
        $street = new TextIndex('address', 'street');
        [$data, $work] = $this->fixture('postgres', indexes: [$name, $street]);
        $db = $this->connection;
        $storage = new PostgresPersonalDataStorage($db, $this->prefix);
        $customer = new Subject('customer', '1');
        $old = $data->record($customer, 'identity', ['lastName' => "O'Neil"]);
        $new = $data->record($customer, 'identity', ['lastName' => 'King']);
        $address = $data->record($customer, 'address', ['street' => 'King', 'lastName' => "O'Neil"]);
        $data->record($customer, 'notes', ['body' => "Unindexed\0text"]);
        $work->flush();

        // Verify that the query expression can use its index even on this tiny fixture.
        $db->transactional(function () use ($db, $storage, $name): void {
            $db->executeStatement('SET LOCAL enable_seqscan = off');
            $plan = $db->fetchFirstColumn('EXPLAIN ' . $storage->matchingReferences($name), ['king']);
            self::assertStringContainsString('Index Cond', implode("\n", $plan));
        });
        $db->executeStatement('CREATE TEMP TABLE directory (ref text PRIMARY KEY)');
        $db->executeStatement('INSERT INTO directory VALUES (?), (?)', [$old->id, $address->id]);
        $search = static fn(TextIndex $index, string $value): array => $db->fetchFirstColumn(
            "SELECT ref FROM directory WHERE ref IN ({$storage->matchingReferences($index)})",
            [$value],
        );
        self::assertSame([$old->id], $search($name, "o'NEIL"));
        self::assertSame([], $search($name, "' OR true --"));
        self::assertSame([], $search($street, 'king'));
        self::assertSame([$address->id], $search($street, 'King'));
        $db->executeStatement('UPDATE directory SET ref = ? WHERE ref = ?', [$new->id, $old->id]);
        self::assertSame([], $search($name, "O'Neil"));
        self::assertSame([$new->id], $search($name, 'king'));

        try {
            $work->run(function () use ($data, $customer, $work, $search, $name): void {
                $data->erase($customer, 'identity');
                $work->flush();
                self::assertSame([], $search($name, 'king'));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $error) {
            self::assertSame('rollback', $error->getMessage());
        }
        self::assertSame([$new->id], $search($name, 'king'));
        $work->run(fn() => $data->erase($customer, 'identity'));
        self::assertSame([null, null], $data->resolveMany([$old, $new]));
        self::assertSame([], $search($name, 'king'));
        self::assertSame([$address->id], $search($street, 'King'));
        $work->run(fn() => $data->erase($customer));
        self::assertSame([], $search($street, 'King'));
    }

    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'wildcard' => ['*'];
        yield 'numeric key' => ['0'];
        yield 'SQL' => ["name' OR true --"];
    }

    #[DataProvider('invalidNames')]
    public function test_category_and_index_names_are_validated_before_use(string $invalid): void
    {
        [$data] = $this->fixture('memory');
        $customer = new Subject('customer', '1');
        foreach ([
            fn() => $data->record($customer, $invalid, []),
            fn() => $data->erase($customer, $invalid),
            fn() => new TextIndex($invalid, 'name'),
            fn() => new TextIndex('identity', $invalid),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid name accepted.');
            } catch (\InvalidArgumentException) {
                self::assertFalse($data->hasPendingChanges());
            }
        }
    }

    public static function concurrentChanges(): iterable
    {
        yield 'write waits for first erasure' => [true, null];
        yield 'erasure waits for first write' => [false, null];
        yield 'write waits for category erasure' => [true, 'identity'];
        yield 'category erasure waits for first write' => [false, 'identity'];
        yield 'another category stays open' => [true, 'address'];
    }

    #[Group('slow')]
    #[DataProvider('concurrentChanges')]
    public function test_concurrent_changes_see_the_commit_that_released_them(bool $eraseFirst, ?string $category): void
    {
        [$data, $work] = $this->fixture('postgres');
        $holder = $this->connection;
        $holder->beginTransaction();
        $subject = new Subject('student', '1');
        if ($eraseFirst) {
            $data->erase($subject, $category);
        } else {
            $first = $data->record($subject, 'identity', ['name' => 'Ada']);
        }
        $work->flush();
        $prefix = $this->prefix;
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $cluster = new Cluster(timeout: 5.0);
        $worker = $cluster->spawn(static function () use ($dsn, $prefix, $subject, $eraseFirst, $category): void {
            $db = PostgresConnectionSupport::connection($dsn);
            $competitor = new PersonalData(new PostgresPersonalDataStorage($db, $prefix));
            if ($eraseFirst) {
                $competitor->record($subject, 'identity', ['name' => 'Late']);
            } else {
                $competitor->erase($subject, $category);
            }
            checkpoint('attempt', (int) $db->fetchOne('SELECT pg_backend_pid()'));
            $db->transactional($competitor->flush(...));
        });
        try {
            $pid = $worker->awaitCheckpoint('attempt')->payload;
            $worker->release('attempt');
            $deadline = microtime(true) + 5.0;
            do {
                $blocked = (int) $holder->fetchOne('SELECT (pg_backend_pid() = ANY(pg_blocking_pids(?)))::int', [$pid]);
                if ($blocked || null !== $worker->outcome()) {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);
            self::assertSame(1, $blocked, 'The subject lock must exclude the competitor.');
            $holder->commit();
            $outcome = $worker->join();
            if ('address' === $category) {
                self::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
            } elseif ($eraseFirst) {
                self::assertSame(SubjectErased::class, $outcome->exceptionClass());
            } else {
                self::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
                self::assertNull($data->resolve($first));
            }
        } finally {
            $worker->stop();
        }
    }

    /** @return array{PersonalData, UnitOfWork, ?EventStoreUnitOfWork} */
    private function fixture(
        string $backend,
        bool $journal = false,
        ?SqlTrace $trace = null,
        array $indexes = [],
    ): array {
        if ('memory' === $backend) {
            $memory = new InMemoryStorage();
            $transactions = new InMemoryTransactionManager($memory);
            $storage = new InMemoryPersonalDataStorage($memory);
            $store = $journal ? new InMemoryEventStore($memory) : null;
        } else {
            $dsn = getenv('ULTRA_TEST_POSTGRES_DSN') ?: self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN.');
            $configuration = new Configuration();
            if (null !== $trace) {
                $configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);
            }
            $db = $this->connection = PostgresConnectionSupport::connection($dsn, $configuration);
            $prefix = $this->prefix = PostgresTestSupport::uniquePrefix();
            $transactions = new DbalTransactionManager($db);
            $storage = new PostgresPersonalDataStorage($db, $prefix);
            $this->cleanup = ["DROP TABLE IF EXISTS {$prefix}subjects, {$prefix}records"];
            foreach ($storage::createStatements($prefix, $indexes) as $sql) {
                $db->executeStatement($sql);
            }
            $store = null;
            if ($journal) {
                $schema = PostgresTestSupport::schemaForImplementation($prefix, $backend);
                array_push($this->cleanup, ...$schema->dropStatements());
                foreach ($schema->createStatements() as $sql) {
                    $db->executeStatement($sql);
                }
                $store = PostgresTestSupport::storeForImplementation($db, $prefix, $backend);
            }
        }

        $data = new PersonalData($storage);
        $events = null === $store ? null : new EventStoreUnitOfWork($store);
        $work = new UnitOfWork(array_filter([$events, $data]), $transactions);

        return [$data, $work, $events];
    }

    protected function tearDown(): void
    {
        if (null !== $this->connection) {
            PostgresConnectionSupport::resetSharedConnection($this->connection);
            foreach ($this->cleanup as $sql) {
                $this->connection->executeStatement($sql);
            }
            $this->connection->close();
        }
    }
}

final readonly class Enrollment
{
    public function __construct(
        public Reference $identity,
    ) {}
}

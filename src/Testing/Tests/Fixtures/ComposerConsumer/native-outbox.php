<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Ultra\Dbal_Postgres\Connection;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncQueueUnitOfWork;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Messages\MessageTypeMap;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Reference;
use Ultra\PersonalData\Subject;
use Ultra\PersonalData_Postgres\PostgresPersonalDataStorage;
use Ultra\Postgres\Connection as Client;
use Ultra\UnitOfWork\UnitOfWork;

require __DIR__ . '/vendor/autoload.php';

final readonly class NotifyStudent
{
    public function __construct(
        public Reference $identity,
    ) {}
}

if (InstalledVersions::isInstalled('doctrine/dbal') || InstalledVersions::isInstalled('ultra/postgres-dbal')) {
    throw new LogicException('A native outbox must work without Doctrine.');
}

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the native connection.');
}

$db = new Connection(new Client($dsn));
$schema = 'native_outbox_' . bin2hex(random_bytes(6));
$db->execute('CREATE SCHEMA ' . $schema);
try {
    $db->execute('SET search_path TO ' . $schema)->await();
    foreach ([
        ...new PostgresAsyncQueueSchema()->createStatements(),
        ...PostgresPersonalDataStorage::createStatements(),
    ] as $sql) {
        $db->execute($sql)->await();
    }
    $queue = new PostgresAsyncQueue(
        $db,
        new MapperAsyncEnvelopeCodec(
            new UltraNormalizer(__DIR__ . '/generated'),
            new MessageTypeMap(['notify' => NotifyStudent::class]),
        ),
    );
    $outbox = new AsyncQueueUnitOfWork($queue);
    $data = new PersonalData(new PostgresPersonalDataStorage($db));
    $work = new UnitOfWork([$data, $outbox], $db->transactions());
    $subject = new Subject('student', '42');
    $identity = $work->run(static function () use ($data, $subject, $outbox): Reference {
        $identity = $data->record($subject, 'identity', ['name' => 'Ada']);
        $message = new AsyncEnvelope(new NotifyStudent($identity), MessageContext::empty());
        $outbox->enqueue($message);
        $outbox->enqueue($message);
        return $identity;
    });
    if (['name' => 'Ada'] !== $data->resolve($identity)) {
        throw new LogicException('The outbox and identity must commit together.');
    }
    $bodies = $db->query("SELECT convert_from(body, 'UTF8') FROM async_queue_messages")->await()->fetchAllNumeric();
    foreach ($bodies as [$body]) {
        if (['identity' => $identity->id] !== json_decode($body, true, flags: JSON_THROW_ON_ERROR)) {
            throw new LogicException('Only the reference belongs in the message.');
        }
    }
    $work->run(static fn() => $data->erase($subject));
    for ($i = 0; $i < 2; ++$i) {
        $delivery = $queue->reserve() ?? throw new LogicException('Missing notification.');
        $ref = $delivery->envelope->message->identity;
        if ($identity->id !== $ref->id || null !== $data->resolve($ref)) {
            throw new LogicException('Delivery must retain the reference after erasure.');
        }
        $queue->acknowledge($delivery);
    }
    if (null !== $queue->reserve()) {
        throw new LogicException('Unexpected notification.');
    }
} finally {
    $db->execute('DROP SCHEMA ' . $schema . ' CASCADE')->await();
}

echo "Consumer smoke passed.\n";

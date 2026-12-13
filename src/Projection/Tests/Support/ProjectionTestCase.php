<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Ultra\EventStore\Event;
use Ultra\Time\ClockInterface;

require_once __DIR__ . '/Fixtures.php';

abstract class ProjectionTestCase extends ProjectionFunctionalTestCase
{
    /** @var list<ProjectionFixture> */
    private array $fixtures = [];

    public static function backends(): iterable
    {
        yield 'memory' => ['memory'];
        yield 'postgres' => ['postgres'];
        yield 'postgres-hstore' => ['hstore'];
    }

    protected function fixture(string $backend, ?ClockInterface $clock = null): ProjectionFixture
    {
        $fixture = new ProjectionFixture($backend, $clock);
        $this->fixtures[] = $fixture;

        return $fixture;
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->fixtures) as $fixture) {
            $fixture->close();
        }
        parent::tearDown();
    }

    /** @param array<array-key, mixed> $metadata */
    protected static function courseCreatedEvent(string $courseId, string $name, array $metadata = []): Event
    {
        return new Event(
            'runner.course.created',
            ['courseId' => $courseId, 'name' => $name],
            ['courseId' => $courseId],
            metadata: $metadata,
        );
    }
}

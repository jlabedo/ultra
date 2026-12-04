<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\Projection\Tests\Support\ProjectionTestCase;

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
final class OperatorCommandsTest extends ProjectionTestCase
{
    public function test_rebuild_command_resumes_without_activity_and_activates_a_managed_projection(): void
    {
        require_once __DIR__ . '/Support/ProjectionModes.php';
        $f = new \Ultra\Projection\Tests\Support\ProjectionModeFixture(
            $this->fixture('memory'),
            \Ultra\Projection\ProjectionMode::Synchronous,
            true,
        );
        $f->fixture->store->append([self::courseCreatedEvent('c', 'history')]);
        $tester = new CommandTester(
            new \Ultra\Projection\Bundle\Command\RebuildProjectionCommand($f->catalog, $f->rebuilder),
        );
        static::assertSame(0, $tester->execute([
            'projection-id' => 'mode_projection',
            '--activate' => true,
            '--batch-size' => '1',
        ]));
        static::assertStringContainsString('processed 1 events, live', $tester->getDisplay());
        static::assertSame(['history'], $f->projection->names());
        static::assertSame(0, $tester->execute(['projection-id' => 'mode_projection', '--activate' => true]));
        static::assertStringContainsString('processed 0 events, live', $tester->getDisplay());
        static::assertSame('live', $f->refresh->phase('mode_projection'));
    }
}

<?php

declare(strict_types=1);

namespace Ultra\Coordination\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Maintenance\ReadModelMaintenance;

/** @internal */
#[CoversNamespace('Ultra\Coordination\Maintenance')]
final class ReadModelCoordinatorTest extends TestCase
{
    public function test_each_registered_model_gets_one_turn_with_the_same_worker_and_budget(): void
    {
        $expected = [
            'sources' => MaintenanceResult::Retry,
            'eligibility' => MaintenanceResult::Progressed,
            'reports' => MaintenanceResult::Idle,
        ];
        $models = [];
        foreach ($expected as $id => $result) {
            $model = $this->createMock(ReadModelMaintenance::class);
            $model->expects($this->once())->method('run')->with('worker-1', 3)->willReturn($result);
            $models[$id] = $model;
        }

        $coordinator = new ReadModelCoordinator($models);

        static::assertSame($expected, $coordinator->run('worker-1', 3));
    }

    #[TestWith([''])]
    #[TestWith([0])]
    public function test_model_identifiers_must_be_non_empty_string_keys(string|int $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Read model maintenance identifiers must be non-empty string keys.');

        new ReadModelCoordinator([$id => $this->createStub(ReadModelMaintenance::class)]);
    }

    public function test_invalid_wiring_identifies_the_model_with_no_maintenance(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Read model "reports" must implement ' . ReadModelMaintenance::class . '.');

        new ReadModelCoordinator(['reports' => null]);
    }

    public function test_a_non_positive_budget_is_rejected_before_any_model_runs(): void
    {
        $model = $this->createMock(ReadModelMaintenance::class);
        $model->expects($this->never())->method('run');
        $coordinator = new ReadModelCoordinator(['reports' => $model]);

        $this->expectException(\InvalidArgumentException::class);
        $coordinator->run('worker-1', 0);
    }
}

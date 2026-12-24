<?php

declare(strict_types=1);

namespace App\Tests;

use App\Concert\Persistence\ConcertSchema;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\StateStore\StateStore;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;

/**
 * Races run the competitor in a second kernel (its own container, connection and unit of work), like
 * another PHP worker. Inside UnitOfWork::run() our decision is decided and buffered; the competitor
 * commits; then our flush runs.
 */
abstract class ConcertTestCase extends KernelTestCase
{
    private ?Kernel $otherKernel = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        self::getContainer()->get(ConcertSchema::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->otherKernel?->shutdown();
        $this->otherKernel = null;
        parent::tearDown();
        restore_exception_handler();
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected function send(object $command): mixed
    {
        return self::getContainer()->get(MediatorInterface::class)->send($command);
    }

    /** A second application instance: its commands commit on their own connection. */
    protected function otherWorker(): MediatorInterface
    {
        $this->otherKernel = new Kernel('test', true);
        $this->otherKernel->boot();

        return $this->otherKernel->getContainer()->get('test.service_container')->get(MediatorInterface::class);
    }

    protected function assertConflict(callable $work): void
    {
        try {
            $this->unitOfWork()->run($work);
        } catch (ConcurrencyException) {
            return;
        }
        self::fail('The first decision should have lost the race.');
    }

    /** @return array{capacity: int, seats_sold: int} */
    protected function row(string $concertId): array
    {
        $row = $this->connection()->fetchAssociative('SELECT capacity, seats_sold FROM concerts WHERE concert_id = ?', [
            $concertId,
        ]);
        self::assertIsArray($row);

        return ['capacity' => (int) $row['capacity'], 'seats_sold' => (int) $row['seats_sold']];
    }

    protected function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    protected function unitOfWork(): UnitOfWork
    {
        return self::getContainer()->get(UnitOfWork::class);
    }

    protected function stateStore(): StateStore
    {
        return self::getContainer()->get(StateStore::class);
    }
}

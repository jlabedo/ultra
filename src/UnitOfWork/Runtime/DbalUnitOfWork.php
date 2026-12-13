<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Doctrine\DBAL\Connection;
use Ultra\Transaction\DbalTransactionManager;

final class DbalUnitOfWork extends UnitOfWork
{
    /** @param iterable<UnitOfWorkParticipant>|UnitOfWorkParticipant $participants */
    public function __construct(
        iterable|UnitOfWorkParticipant $participants,
        private readonly DbalTransactionManager $manager,
    ) {
        parent::__construct($participants, $manager);
    }

    public function connection(): Connection
    {
        return $this->manager->connection;
    }
}

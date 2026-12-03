<?php

declare(strict_types=1);

namespace ComplianceExample;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'compliance:setup', description: 'Installer le schéma PostgreSQL de compliance.')]
final class SetupCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schema = CliDatabase::schema();
        $this->connection->transactional(static function (Connection $connection) use ($schema): void {
            $connection->executeStatement('CREATE SCHEMA ' . $connection->quoteSingleIdentifier($schema));
            CliDatabase::selectSchema($connection, $schema);
            Schema::install($connection);
        });
        $output->writeln(sprintf('Schéma %s installé.', $schema));

        return self::SUCCESS;
    }
}

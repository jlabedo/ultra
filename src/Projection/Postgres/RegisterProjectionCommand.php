<?php

declare(strict_types=1);

namespace Ultra\Projection_Postgres;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'ultra:projection:register',
    description: 'Register a PostgreSQL projection and schedule its initial replay.',
)]
final class RegisterProjectionCommand extends Command
{
    public function __construct(
        private readonly PostgresProjectionRefresh $projections,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('projection-id', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (string) $input->getArgument('projection-id');
        $this->projections->activate($id);
        $output->writeln(sprintf('Projection "%s" is registered.', $id));
        return Command::SUCCESS;
    }
}

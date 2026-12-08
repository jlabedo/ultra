<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'ultra:cache-refresh:drain', description: 'Process available cache refresh batches and exit.')]
final class DrainRefreshCommand extends Command
{
    public function __construct(
        private readonly RefreshWorker $worker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'family',
            InputArgument::OPTIONAL,
            'Refresh family to process (all configured families by default)',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var ?string $family */
        $family = $input->getArgument('family');
        $count = $this->worker->drain($family);
        $output->writeln(sprintf('%d refresh batches attempted.', $count));

        return Command::SUCCESS;
    }
}

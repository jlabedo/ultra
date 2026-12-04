<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\MessageHandling\Async\QueueWorker;

#[AsCommand(name: 'ultra:queue:drain', description: 'Process available deliveries from selected queues and exit.')]
final class DrainQueueCommand extends Command
{
    public function __construct(
        private readonly QueueWorker $worker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::IS_ARRAY, 'Queue names to consume (all by default)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $names */
        $names = $input->getArgument('queue');
        $output->writeln(sprintf('%d deliveries processed.', $this->worker->drain(...$names)));

        return Command::SUCCESS;
    }
}

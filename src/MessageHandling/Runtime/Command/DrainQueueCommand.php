<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\Time\Duration;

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
        $this->addOption(
            'time-limit',
            null,
            InputOption::VALUE_REQUIRED,
            'Stop reserving deliveries after this many seconds',
        );
        $this->addArgument('queue', InputArgument::IS_ARRAY, 'Queue names to consume (all by default)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $names */
        $names = $input->getArgument('queue');
        $limit = $input->getOption('time-limit');
        $budget = null;
        if (null !== $limit) {
            if (!is_numeric($limit) || (float) $limit < 0 || ((float) $limit * 1_000_000) >= PHP_INT_MAX) {
                throw new \InvalidArgumentException(
                    'The time limit must be a non-negative number of seconds representable as a duration.',
                );
            }
            $budget = Duration::seconds((float) $limit);
        }
        $count = $this->worker->drainFor($budget, ...$names);
        $output->writeln(sprintf('%d deliveries processed.', $count));

        return Command::SUCCESS;
    }
}

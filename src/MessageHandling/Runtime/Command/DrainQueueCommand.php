<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Command;

use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\MessageHandling\Async\QueueWorker;

#[AsCommand(name: 'ultra:queue:drain', description: 'Process available deliveries from one queue and exit.')]
final class DrainQueueCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $workers,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::OPTIONAL, 'Registered queue worker name', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('queue');
        if (!is_string($name)) {
            throw new \InvalidArgumentException('The queue name must be a string.');
        }
        if (!$this->workers->has($name)) {
            throw new \InvalidArgumentException(sprintf('Unknown queue "%s".', $name));
        }
        /** @var QueueWorker $worker */
        $worker = $this->workers->get($name);
        $output->writeln(sprintf('%d deliveries processed.', $worker->drain()));

        return Command::SUCCESS;
    }
}

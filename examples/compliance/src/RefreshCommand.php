<?php

declare(strict_types=1);

namespace ComplianceExample;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\MessageHandling\Async\QueueWorker;

#[AsCommand(
    name: 'compliance:refresh',
    description: 'Traiter les réveils disponibles de la projection et des habilitations.',
)]
final class RefreshCommand extends Command
{
    public function __construct(
        private readonly QueueWorker $worker,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('%d réveil(s) traité(s).', $this->worker->drain()));
        return Command::SUCCESS;
    }
}

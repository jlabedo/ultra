<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\Projection\ProjectionRefresh;

#[AsCommand(name: 'ultra:projection:segments', description: 'Split or merge asynchronous projection works.')]
final class ProjectionSegmentsCommand extends Command
{
    public function __construct(
        private readonly ProjectionRefresh $refresh,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('operation', InputArgument::REQUIRED, 'split or merge')
            ->addArgument('projection-id', InputArgument::REQUIRED)
            ->addArgument('from', InputArgument::REQUIRED, 'Start bucket of the first segment')
            ->addArgument('to', InputArgument::REQUIRED, 'Inclusive end bucket');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (string) $input->getArgument('projection-id');
        $from = self::bucket($input->getArgument('from'));
        $to = self::bucket($input->getArgument('to'));
        match ($input->getArgument('operation')) {
            'split' => $this->refresh->split($id, $from, $to),
            'merge' => $this->refresh->merge($id, $from, $to),
            default => throw new \InvalidArgumentException('Choose split or merge.'),
        };
        return Command::SUCCESS;
    }

    private static function bucket(mixed $value): int
    {
        if (!is_scalar($value) || !ctype_digit((string) $value) || (int) $value > 255) {
            throw new \InvalidArgumentException('Expected a bucket between 0 and 255.');
        }
        return (int) $value;
    }
}

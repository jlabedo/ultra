<?php

declare(strict_types=1);

namespace Ultra\Coordination\Symfony\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;

#[AsCommand(name: 'ultra:read-model:run', description: 'Run read-model maintenance.')]
final class ReadModelWorkerCommand extends Command
{
    private const int IDLE_DELAY_MICROSECONDS = 100_000;

    public function __construct(
        private readonly ReadModelCoordinator $coordinator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Give each model one turn and exit')
            ->addOption('worker-id', null, InputOption::VALUE_REQUIRED, 'Unique worker identifier')
            ->addOption('max-steps', null, InputOption::VALUE_REQUIRED, 'Maximum number of steps per model per turn');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $workerId = $input->getOption('worker-id') ?? (string) gethostname() . '-' . (string) getmypid();
        if (!is_string($workerId) || '' === trim($workerId)) {
            $output->writeln('<error>--worker-id must be non-empty.</error>');

            return self::INVALID;
        }

        $steps = $input->getOption('max-steps');
        $maxSteps = null;
        if (null !== $steps) {
            $maxSteps = is_string($steps) || is_int($steps) ? filter_var($steps, FILTER_VALIDATE_INT) : false;
            if (false === $maxSteps || $maxSteps < 1) {
                $output->writeln('<error>--max-steps must be a positive integer.</error>');

                return self::INVALID;
            }
        }

        $output->writeln(
            sprintf('<info>Starting read-model worker "%s".</info>', OutputFormatter::escape($workerId)),
            OutputInterface::VERBOSITY_VERBOSE,
        );

        $once = true === $input->getOption('once');
        while (true) {
            $results = $this->coordinator->run($workerId, $maxSteps);
            if ($output->isVerbose()) {
                foreach ($results as $modelId => $result) {
                    $output->writeln(sprintf('%s: %s', OutputFormatter::escape($modelId), $result->name));
                }
            }
            if ($once) {
                return self::SUCCESS;
            }
            if (!in_array(MaintenanceResult::Progressed, $results, true)) {
                usleep(self::IDLE_DELAY_MICROSECONDS);
            }
        }
    }
}

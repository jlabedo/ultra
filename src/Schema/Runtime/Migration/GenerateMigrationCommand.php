<?php

declare(strict_types=1);

namespace Ultra\Schema\Migration;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Ultra\Schema\SchemaDefinition;

/** @internal */
final class GenerateMigrationCommand extends Command
{
    /** @param list<array{service: \Closure(): object, methods: list<string>}> $providers */
    public function __construct(
        string $name,
        private readonly ?string $compiledSchema = null,
        private readonly ?string $historyDirectory = null,
        private readonly array $providers = [],
    ) {
        parent::__construct($name);
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        if ($input instanceof ArgvInput) {
            $tokens = $input->getRawTokens();
            $separator = array_search('--', $tokens, true);
            $options = false === $separator ? $tokens : array_slice($tokens, 0, $separator);
            $bare = array_keys($options, '--allow-destructive', true);
            if ([] !== $bare) {
                // Symfony consumes the next positional token for an optional value. Only "=" supplies a value here.
                $remaining = array_diff_key($options, array_fill_keys($bare, true));
                $normalized = new ArgvInput([
                    '',
                    ...array_values($remaining),
                    ...array_fill(0, count($bare), '--allow-destructive'),
                    ...(false === $separator ? [] : array_slice($tokens, $separator)),
                ]);
                $normalized->setInteractive($input->isInteractive());
                $input = $normalized;
            }
        }

        return parent::run($input, $output);
    }

    protected function configure(): void
    {
        $this->setDescription('Generate a PostgreSQL migration from the last recorded schema');
        if (null === $this->compiledSchema) {
            $this->addArgument('schema', InputArgument::REQUIRED, 'PHP file returning a SchemaDefinition');
        }
        if (null === $this->historyDirectory) {
            $this->addArgument(
                'history-directory',
                InputArgument::REQUIRED,
                'Directory containing the versioned migration history',
            );
        }
        $this->addArgument(
            'name',
            InputArgument::REQUIRED,
            'Migration name in lowercase letters and digits separated by hyphens',
        )->addOption(
            'allow-destructive',
            null,
            InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY,
            'Contract the entire schema, or authorize a specific drop with column:table.column or check:table.name',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schema = null === $this->compiledSchema
            ? SchemaDefinitionFile::load((string) $input->getArgument('schema'))
            : SchemaDefinitionData::decode(json_decode($this->compiledSchema, flags: JSON_THROW_ON_ERROR));
        $fragments = [$schema];
        foreach ($this->providers as $provider) {
            $service = $provider['service']();
            foreach ($provider['methods'] as $name) {
                $method = [$service, $name];
                if (!is_callable($method) || !($fragment = $method()) instanceof SchemaDefinition) {
                    throw new \LogicException(sprintf(
                        'Schema fragment "%s::%s" must return %s.',
                        $service::class,
                        $name,
                        SchemaDefinition::class,
                    ));
                }
                $fragments[] = $fragment;
            }
        }

        $history = $this->historyDirectory ?? (string) $input->getArgument('history-directory');
        $name = (string) $input->getArgument('name');
        /** @var list<string|null> $options */
        $options = $input->getOption('allow-destructive');
        $authorizations = array_values(array_filter($options, static fn(?string $option): bool => null !== $option));
        try {
            $migration = new MigrationGenerator($history)->generate(
                SchemaDefinition::merge(...$fragments),
                $name,
                allowDestructive: in_array(null, $options, true),
                authorizations: $authorizations,
                reportRetained: static function (array $retained) use ($output): void {
                    $output->writeln(
                        'Deferred until contract: ' . implode(', ', $retained),
                        OutputInterface::OUTPUT_RAW,
                    );
                },
            );
        } catch (ExpansionConflict $exception) {
            $command = null === $this->compiledSchema
                ? 'vendor/bin/ultra-schema generate '
                . escapeshellarg((string) $input->getArgument('schema'))
                . ' '
                . escapeshellarg($history)
                : 'bin/console ultra:schema:generate';
            $command .= ' ' . escapeshellarg($name);
            foreach ([...$authorizations, ...$exception->authorizations] as $authorization) {
                $command .= ' --allow-destructive=' . escapeshellarg($authorization);
            }
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln(
                [$exception->getMessage(), 'To authorize these specific changes:', $command],
                OutputInterface::OUTPUT_RAW,
            );

            return Command::FAILURE;
        }

        $output->writeln(
            null === $migration
                ? 'No schema changes.'
                : sprintf(
                    'Generated %s/%s/migration.sql and migration.lock, and updated the root snapshot.',
                    $history,
                    $migration,
                ),
            OutputInterface::OUTPUT_RAW,
        );

        return Command::SUCCESS;
    }
}

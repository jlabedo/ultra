<?php

declare(strict_types=1);

namespace Ultra\SymfonyBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Ultra\Container\ContainerExtension;
use Ultra\Coordination_Postgres\PostgresCoordinationSchema;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\Mapper\MappingDirection;
use Ultra\Mapper_Bundle\MapperCompilerPass;
use Ultra\Mapper_Bundle\MapperExtension;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueueSchema;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Schema\Migration\RunMigrationCommand;
use Ultra\SymfonyBundle\Coordination\PostgresCoordinationConfiguration;
use Ultra\SymfonyBundle\EventStore\PostgresEventStoreConfiguration;
use Ultra\SymfonyBundle\MessageHandling\PostgresAsyncQueueConfiguration;
use Ultra\SymfonyBundle\Projection\PostgresProjectionConfiguration;

final class UltraBundle extends AbstractBundle
{
    /**
     * @param list<ContainerExtension> $extensions
     */
    public function __construct(
        private readonly array $extensions = [],
    ) {}

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        foreach ([] === $this->extensions ? self::defaultExtensions() : $this->extensions as $extension) {
            $extension->build($container);
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $schema = $definition->rootNode()->children()->arrayNode('schema')->addDefaultsIfNotSet()->children();
        $schema->scalarNode('migrations_directory')->defaultValue('migrations/schema')->cannotBeEmpty();
        $schema->scalarNode('connection')->defaultValue('database_connection')->cannotBeEmpty();
        $schema->scalarNode('metadata_table')->defaultValue('public.ultra_schema_migrations')->cannotBeEmpty();

        if (class_exists(MapperExtension::class)) {
            $mapper = $definition->rootNode()->children()->arrayNode('mapper')->children();
            $mapper->booleanNode('allow_runtime_generation');
            $mapper
                ->arrayNode('types')
                ->useAttributeAsKey('class')
                ->validate()
                ->ifTrue(static fn(array $types): bool => !array_all($types, static fn(
                    mixed $direction,
                    int|string $type,
                ): bool => is_string($type)))
                ->thenInvalid('Mapper type directions must be keyed by class name.')
                ->end()
                ->enumPrototype()
                ->values(array_column(MappingDirection::cases(), 'value'));
        }
        if (class_exists(PostgresEventStoreHStore::class)) {
            PostgresEventStoreConfiguration::configure($definition);
        }
        if (class_exists(PostgresProjectionImplementation::class)) {
            PostgresProjectionConfiguration::configure($definition);
        }
        if (class_exists(PostgresAsyncQueueSchema::class)) {
            PostgresAsyncQueueConfiguration::configure($definition);
        }
        if (class_exists(PostgresCoordinationSchema::class)) {
            PostgresCoordinationConfiguration::configure($definition);
        }
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $schema = $config['schema'] ?? null;
        $directory = is_array($schema) ? $schema['migrations_directory'] ?? null : null;
        if (!is_string($directory)) {
            throw new \InvalidArgumentException('The schema migrations directory must be a string.');
        }
        if (!Path::isAbsolute($directory) && $container->hasParameter('kernel.project_dir')) {
            $projectDirectory = $container->getParameter('kernel.project_dir');
            assert(is_string($projectDirectory), 'The Symfony project directory is a string.');
            $directory = Path::makeAbsolute($directory, $projectDirectory);
        }

        $configurator->parameters()->set('ultra.schema.migrations_directory', $directory);
        if (class_exists(RunMigrationCommand::class)) {
            $this->registerMigrationCommands(
                $container,
                $schema['connection'] ?? null,
                $schema['metadata_table'] ?? null,
            );
        }

        $mapper = $config['mapper'] ?? null;
        if (is_array($mapper)) {
            $allowRuntimeGeneration = $mapper['allow_runtime_generation'] ?? null;
            if (is_bool($allowRuntimeGeneration) || is_string($allowRuntimeGeneration)) {
                $container->setParameter(
                    MapperCompilerPass::ALLOW_RUNTIME_GENERATION_PARAMETER,
                    $allowRuntimeGeneration,
                );
            }

            $directions = $mapper['types'] ?? [];
            if (is_array($directions) && [] !== $directions) {
                $container->setParameter(MapperCompilerPass::DIRECTIONS_PARAMETER, $directions);
            }
        }

        $eventStore = $config['event_store'] ?? null;
        $postgres = is_array($eventStore) ? $eventStore['postgres'] ?? null : null;
        if (is_array($postgres)) {
            PostgresEventStoreConfiguration::load($postgres, $container);
        }

        $projection = $config['projection'] ?? null;
        $postgres = is_array($projection) ? $projection['postgres'] ?? null : null;
        if (is_array($postgres)) {
            PostgresProjectionConfiguration::load($postgres, $container);
        }

        $queue = $config['async_queue'] ?? null;
        $postgres = is_array($queue) ? $queue['postgres'] ?? null : null;
        if (is_array($postgres)) {
            PostgresAsyncQueueConfiguration::load($postgres, $container);
        }

        $coordination = $config['coordination'] ?? null;
        $postgres = is_array($coordination) ? $coordination['postgres'] ?? null : null;
        if (is_array($postgres)) {
            PostgresCoordinationConfiguration::load($postgres, $container);
        }
    }

    private function registerMigrationCommands(ContainerBuilder $container, mixed $connection, mixed $table): void
    {
        if (!is_string($connection) || !is_string($table)) {
            throw new \InvalidArgumentException('The schema connection and metadata table must be strings.');
        }

        $connections = new ServiceLocatorArgument([
            $connection => new Reference($connection, ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
        ]);
        foreach (RunMigrationCommand::DESCRIPTIONS as $command => $_) {
            $container
                ->register($command, RunMigrationCommand::class)
                ->setArguments([$command, $connections, $connection, '%ultra.schema.migrations_directory%', $table])
                ->addTag('console.command', ['command' => $command]);
        }
    }

    /**
     * @return list<ContainerExtension>
     */
    public static function defaultExtensions(): array
    {
        $extensionClasses = [
            'Ultra\\Events\\EventsExtension',
            'Ultra\\MessageHandling\\MessageHandlingExtension',
            'Ultra\\UnitOfWork\\UnitOfWorkExtension',
            MapperExtension::class,
            'Ultra\\EventSourcedState\\EventSourcedStateExtension',
            'Ultra\\Schema\\Symfony\\SchemaExtension',
            'Ultra\\MappedTable\\Symfony\\MappedTableExtension',
            'Ultra\\StateStore_Bundle\\StateStoreExtension',
            'Ultra\\StatefulMessageHandling\\StatefulMessageHandlingExtension',
            'Ultra\\Projection\\Bundle\\ProjectionExtension',
        ];

        $extensions = [];
        foreach ($extensionClasses as $extensionClass) {
            if (!class_exists($extensionClass)) {
                continue;
            }

            // @mago-expect analysis:ambiguous-instantiation-target
            $extension = new $extensionClass();
            // @mago-expect analysis:impossible-condition
            if (!$extension instanceof ContainerExtension) {
                throw new \LogicException(sprintf(
                    'Ultra extension "%s" must implement "%s".',
                    $extensionClass,
                    ContainerExtension::class,
                ));
            }

            $extensions[] = $extension;
        }

        return $extensions;
    }
}

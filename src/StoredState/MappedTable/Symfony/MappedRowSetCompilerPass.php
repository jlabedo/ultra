<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Symfony;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MappedTable\MappedColumn;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedRowSetCompiler;
use Ultra\MappedTable\MappedRowSetMapping;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\MappedRowSetOwner;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\Plan\RowSetDependencies;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\Schema\Codec\ArrayCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TemporalCodec;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\ColumnCodec;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\UnitOfWork\TagNames;

/** @internal */
final class MappedRowSetCompilerPass implements CompilerPassInterface
{
    public const string MAPPINGS = 'ultra.mapped_table.compiling.mappings';
    public const string COORDINATORS = 'ultra.mapped_table.compiling.coordinators';
    public const string ROW_SETS = 'ultra.mapped_table.compiling.row_sets';

    public function process(ContainerBuilder $container): void
    {
        /** @var list<array{id: string, table: string, coordinator: string, singleWriter: bool}> $configured */
        $configured = $container->hasParameter(self::ROW_SETS) ? $container->getParameter(self::ROW_SETS) : [];
        $container->getParameterBag()->remove(self::ROW_SETS);
        if ([] === $configured) {
            $container->setParameter(self::MAPPINGS, []);
            $container->setParameter(self::COORDINATORS, []);

            return;
        }

        $schema = SchemaExtension::compiledSchema($container);
        $selections = $this->selectWithOwners($configured, $schema);
        $adapter = $container->findDefinition(MappedTableAdapter::class);
        if (!$adapter->isShared()) {
            throw new \LogicException('Compiled mapped row sets require a shared MappedTableAdapter.');
        }
        $adapterClass = $container->getParameterBag()->resolveValue($adapter->getClass());
        if (!is_string($adapterClass) || !is_a($adapterClass, MappedTableAdapter::class, true)) {
            throw new \LogicException('The mapped table adapter service must extend MappedTableAdapter.');
        }
        if (new \ReflectionClass($adapterClass)->isAbstract()) {
            throw new \LogicException('The mapped table adapter service must declare its concrete class.');
        }
        $postgres = is_a($adapterClass, PostgresMappedTableAdapter::class, true);

        $coordinators = [];
        $mappings = [];
        $rowSets = [];
        foreach ($selections as $id => $selection) {
            if ($container->has($id)) {
                throw new \LogicException(sprintf('Mapped row set "%s" conflicts with another service.', $id));
            }
            $table = $schema->table($selection['table']);
            $coordinator = $selection['coordinator'];
            $services = [];
            $references = [];
            foreach ($table->columns as $column) {
                $codec = $column->codec;
                if (!is_string($codec)) {
                    continue;
                }
                $class = $container->getParameterBag()->resolveValue($container->findDefinition($codec)->getClass());
                if (!is_string($class) || !is_a($class, ColumnCodec::class, true)) {
                    throw new \LogicException(sprintf('Codec service "%s" must declare a ColumnCodec class.', $codec));
                }
                $services[$codec] = $class;
                $references[$column->name] = new Reference($codec);
            }
            $mapping = MappedRowSetCompiler::compile(
                $table,
                $schema,
                $selection['singleWriter'],
                $services,
                $selection['owner'],
            );
            $coordinators[$id] = $coordinator;
            $mappings[$id] = $mapping;
            $rowSets[$id] = new Reference($id);
            $columns = [];
            foreach ($mapping->columns as $name => $column) {
                $codec = $column->codec instanceof ColumnCodec
                    ? $this->inlineCodec($column->codec)
                    : $references[$name];
                $columns[$name] = new Definition(MappedColumn::class, [
                    $column->nullable,
                    $codec,
                    $container->getParameterBag()->escapeValue($column->sqlType),
                    $column->hasExplicitCollation,
                ]);
            }
            $metadata = new Definition(MappedRowSetMetadata::class, [
                $mapping->table,
                $columns,
                $mapping->keyColumns,
                $mapping->ownerColumns,
                null === $mapping->owner
                    ? null
                    : new Definition(MappedRowSetOwner::class, [$mapping->owner->definition, $mapping->owner->columns]),
                $mapping->columnNames,
                $mapping->nonKeyColumns,
                $mapping->keyColumnSet,
                $mapping->ownerColumnSet,
                $mapping->singleWriter,
            ]);
            $rowSet = $postgres
                ? $this->postgresRowSet($container, $mapping, $metadata)
                : new Definition(MappedRowSet::class)->setFactory([
                    new Reference(MappedTableAdapter::class),
                    'createDefined',
                ])->setArguments([$metadata]);
            $container->setDefinition($id, $rowSet);
        }

        $groups = [MappedTableUnitOfWork::class => []];
        foreach ($mappings as $rowSet => $mapping) {
            $coordinator = $coordinators[$rowSet];
            $groups[$coordinator][$rowSet] = $mapping;
        }
        $container->setParameter(self::MAPPINGS, $mappings);
        $container->setParameter(self::COORDINATORS, $coordinators);
        foreach ($groups as $id => $group) {
            $schedule = RowSetDependencies::compile($group);
            if ($container->has($id)) {
                throw new \LogicException(sprintf(
                    'Mapped table coordinator "%s" conflicts with an existing service.',
                    $id,
                ));
            }
            $unit = $container->register($id, MappedTableUnitOfWork::class);
            if (MappedTableUnitOfWork::class === $id) {
                $unit->addTag(TagNames::UNIT_OF_WORK);
            }
            if ($postgres) {
                $unit->addTag(TagNames::DBAL_CONNECTION_PROVIDER, ['service' => MappedTableAdapter::class]);
            }
            $unit->setArguments([
                array_intersect_key($rowSets, $schedule),
                new Reference(MappedTableAdapter::class),
                $schedule,
            ]);
        }
    }

    /**
     * @param list<array{id: string, table: string, coordinator: string, singleWriter: bool}> $configured
     * @return array<string, array{table: string, coordinator: string, singleWriter: bool, owner: ?string}>
     */
    private function selectWithOwners(array $configured, SchemaDefinition $schema): array
    {
        $selections = [];
        $byCoordinator = [];
        $activated = [];
        $queue = [];
        foreach ($configured as $selection) {
            [
                'id' => $id,
                'table' => $table,
                'coordinator' => $coordinator,
                'singleWriter' => $singleWriter,
            ] = $selection;
            if ('' === $id || is_numeric($id) || '' === $coordinator || is_numeric($coordinator)) {
                throw new \InvalidArgumentException(
                    'Row sets and their coordinators need non-empty, non-numeric service IDs.',
                );
            }
            if (isset($selections[$id]) || isset($byCoordinator[$coordinator][$table])) {
                throw new \LogicException(sprintf('Duplicate activation of row set "%s" for table "%s".', $id, $table));
            }
            $selections[$id] = [
                'table' => $table,
                'coordinator' => $coordinator,
                'singleWriter' => $singleWriter,
                'owner' => null,
            ];
            $byCoordinator[$coordinator][$table] = $id;
            $activated[$table] = true;
            $queue[] = $id;
        }

        for ($position = 0; $position < count($queue); ++$position) {
            $id = $queue[$position];
            $selection = $selections[$id];
            $table = $schema->table($selection['table']);
            $reference = MappedRowSetCompiler::ownerReference($table);
            if (null === $reference) {
                continue;
            }

            $parent = $reference->table;
            $coordinator = $selection['coordinator'];
            $owner = $byCoordinator[$coordinator][$parent] ?? null;
            if (null === $owner) {
                if (isset($activated[$parent])) {
                    throw new \LogicException(sprintf(
                        'Mapped row set "%s" and its owner "%s" must use the same coordinator.',
                        $id,
                        $parent,
                    ));
                }
                if (isset($selections[$parent])) {
                    throw new \LogicException(sprintf(
                        'Implicit owner row set "%s" conflicts with an activated service ID.',
                        $parent,
                    ));
                }
                $owner = $parent;
                $selections[$owner] = [
                    'table' => $parent,
                    'coordinator' => $coordinator,
                    'singleWriter' => false,
                    'owner' => null,
                ];
                $activated[$parent] = true;
                $byCoordinator[$coordinator][$parent] = $owner;
                $queue[] = $owner;
            }
            $selections[$id]['owner'] = $owner;
        }

        return $selections;
    }

    private function inlineCodec(ColumnCodec $codec): Definition
    {
        $arguments = match (true) {
            $codec instanceof ArrayCodec => [$this->inlineCodec($codec->element)],
            $codec instanceof IntegerCodec => [$codec->int32],
            $codec instanceof TemporalCodec => [$codec->format],
            $codec instanceof TextCodec => [$codec->maxLength, $codec->stringableKeys],
            [] === get_mangled_object_vars($codec)
                && 0 === (new \ReflectionClass($codec)->getConstructor()?->getNumberOfRequiredParameters() ?? 0)
                => [],
            default => throw new \LogicException(sprintf(
                'Register the configured codec %s as a Symfony service and use its ID for the column.',
                $codec::class,
            )),
        };

        return new Definition($codec::class, $arguments);
    }

    private function postgresRowSet(
        ContainerBuilder $container,
        MappedRowSetMapping $mapping,
        Definition $metadata,
    ): Definition {
        $sql = PostgresRowSetSql::compile($mapping);
        $compiledSql = new Definition(PostgresRowSetSql::class, array_map(
            $container->getParameterBag()->escapeValue(...),
            [
                $sql->table,
                $sql->columns,
                $sql->keyPredicates,
                $sql->keyPredicate,
                $sql->keyList,
                $sql->ownerColumns,
                $sql->ownerPredicates,
                $sql->ownerWhere,
                $sql->columnNames,
                $sql->nonKeyColumns,
                $sql->rowColumns,
                $sql->rowSetColumns,
                $sql->absentRowLockNamespace,
            ],
        ));

        return new Definition(MappedRowSet::class)->setFactory([
            new Reference(MappedTableAdapter::class),
            'createCompiled',
        ])->setArguments([$metadata, $compiledSql]);
    }
}

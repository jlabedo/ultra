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
    public const string TABLE_TAG = 'ultra.mapped_table.table';

    /** @return array<string, list<string>> Scope columns by physical table name, before row sets are compiled. */
    public static function scopesByTableName(ContainerBuilder $container): array
    {
        $schema = null;
        $scopes = [];
        foreach (self::configured($container) as $selection) {
            $scope = $selection['scope'] ?? [];
            if ([] === $scope) {
                continue;
            }

            $schema ??= SchemaExtension::compiledSchema($container);
            $table = $schema->table($selection['table']);
            $scopes[$table->name] = $scope;
        }

        return $scopes;
    }

    /** @return list<array{id: string, table: string, singleWriter: bool, scope?: list<string>}> */
    private static function configured(ContainerBuilder $container): array
    {
        $configured = [];
        foreach ($container->findTaggedServiceIds(self::TABLE_TAG, throwOnAbstract: true) as $tags) {
            /** @var list<array{id: string, table: string, singleWriter: bool, scope?: list<string>}> $tags */
            array_push($configured, ...$tags);
        }
        return $configured;
    }

    public function process(ContainerBuilder $container): void
    {
        $configured = self::configured($container);
        if ([] === $configured) {
            $container->setParameter(self::MAPPINGS, []);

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

        $mappings = [];
        $rowSets = [];
        foreach ($selections as $id => $selection) {
            if ($container->has($id)) {
                throw new \LogicException(sprintf('Mapped row set "%s" conflicts with another service.', $id));
            }
            $table = $schema->table($selection['table']);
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
                $selection['scope'],
            );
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
                $mapping->scopeColumns,
            ]);
            $rowSet = $postgres
                ? $this->postgresRowSet($container, $mapping, $metadata)
                : new Definition(MappedRowSet::class)->setFactory([
                    new Reference(MappedTableAdapter::class),
                    'createDefined',
                ])->setArguments([$metadata]);
            $container->setDefinition($id, $rowSet);
        }

        if ($container->has(MappedTableUnitOfWork::class)) {
            throw new \LogicException('The mapped table coordinator conflicts with an existing service.');
        }
        $container->setParameter(self::MAPPINGS, $mappings);
        $container
            ->register(MappedTableUnitOfWork::class, MappedTableUnitOfWork::class)
            ->addTag(TagNames::UNIT_OF_WORK, ['priority' => 0])
            ->setArguments([
                $rowSets,
                new Reference(MappedTableAdapter::class),
                RowSetDependencies::compile($mappings),
            ]);
        if ($postgres) {
            $adapter->addTag('ultra.transaction.connection_provider');
        }
    }

    /**
     * @param list<array{id: string, table: string, singleWriter: bool, scope?: list<string>}> $configured
     * @return array<string, array{table: string, singleWriter: bool, scope: list<string>, owner: ?string}>
     */
    private function selectWithOwners(array $configured, SchemaDefinition $schema): array
    {
        $selections = [];
        $byTable = [];
        $queue = [];
        foreach ($configured as $selection) {
            [
                'id' => $id,
                'table' => $table,
                'singleWriter' => $singleWriter,
            ] = $selection;
            if ('' === $id || is_numeric($id)) {
                throw new \InvalidArgumentException('Row sets need non-empty, non-numeric service IDs.');
            }
            if (isset($selections[$id]) || isset($byTable[$table])) {
                throw new \LogicException(sprintf('Duplicate activation of row set "%s" for table "%s".', $id, $table));
            }
            $selections[$id] = [
                'table' => $table,
                'singleWriter' => $singleWriter,
                'scope' => $selection['scope'] ?? [],
                'owner' => null,
            ];
            $byTable[$table] = $id;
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
            $owner = $byTable[$parent] ?? null;
            if (null === $owner) {
                if (isset($selections[$parent])) {
                    throw new \LogicException(sprintf(
                        'Implicit owner row set "%s" conflicts with an activated service ID.',
                        $parent,
                    ));
                }
                $owner = $parent;
                $selections[$owner] = [
                    'table' => $parent,
                    'singleWriter' => false,
                    'scope' => [],
                    'owner' => null,
                ];
                $byTable[$parent] = $owner;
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
            $codec instanceof TemporalCodec => [$codec->format, $codec->precision],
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
                $sql->conflictKey,
                $sql->scopePredicate,
            ],
        ));

        return new Definition(MappedRowSet::class)->setFactory([
            new Reference(MappedTableAdapter::class),
            'createCompiled',
        ])->setArguments([$metadata, $compiledSql]);
    }
}

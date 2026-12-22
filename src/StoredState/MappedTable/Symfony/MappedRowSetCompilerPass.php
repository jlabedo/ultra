<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Symfony;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MappedTable\MappedColumn;
use Ultra\MappedTable\MappedRowSetCompiler;
use Ultra\MappedTable\MappedRowSetMapping;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\MappedRowSetOwner;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\Plan\RowSetDependencies;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowMappings;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\Schema\Codec\ArrayCodec;
use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\DateCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\JsonbCodec;
use Ultra\Schema\Codec\ScalarCodec;
use Ultra\Schema\Codec\TemporalCodec;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\Codec\UuidCodec;
use Ultra\Schema\ColumnCodec;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\UnitOfWork\TagNames;

/** @internal */
final class MappedRowSetCompilerPass implements CompilerPassInterface
{
    public const string MAPPINGS = 'ultra.mapped_table.compiling.mappings';

    /** @return array<string, list<string>> Scope columns by Schema table ID, before row sets are compiled. */
    public static function scopesByTableId(ContainerBuilder $container): array
    {
        $scopes = [];
        foreach (self::schema($container)->tables as $table) {
            $mapping = RowMappings::forTable($table);
            if (null === $mapping || [] === $mapping->scope) {
                continue;
            }
            $scopes[$table->id] = $mapping->scope;
        }

        return $scopes;
    }

    private static function schema(ContainerBuilder $container): SchemaDefinition
    {
        return (
            $container->hasParameter(SchemaExtension::COMPILED_SCHEMA)
                ? SchemaExtension::compiledSchema($container)
                : new SchemaDefinition([])
        );
    }

    public function process(ContainerBuilder $container): void
    {
        $schema = self::schema($container);
        $tables = RowMappings::tablesIn($schema);
        if ([] === $tables) {
            $container->setParameter(self::MAPPINGS, []);

            return;
        }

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
        foreach ($tables as $table) {
            $id = $table->id;
            if ('' === $id || is_numeric($id)) {
                throw new \InvalidArgumentException('Row sets need non-empty, non-numeric service IDs.');
            }
            if ($container->has($id)) {
                throw new \LogicException(sprintf('Mapped row set "%s" conflicts with another service.', $id));
            }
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
            $mapping = MappedRowSetCompiler::compile($table, $schema, $services);
            $mappings[$id] = $mapping;
            $columns = [];
            $serviceKeys = [];
            foreach ($mapping->columns as $name => $column) {
                if (isset($references[$name], $mapping->keyColumnSet[$name])) {
                    $serviceKeys[] = $name;
                }
                $columns[$name] = $this->column($container, $column, $references[$name] ?? null);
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
                $mapping->writeMode,
                $mapping->scopeColumns,
                $mapping->foreignKeyTargets,
                $mapping->scopeColumnSet,
                $mapping->unscopedKey,
                $mapping->incrementableColumnSet,
                $mapping->mergeWrites,
                $mapping->independentKeys,
            ]);
            $rowSet = $postgres
                ? $this->postgresRowSet($container, $mapping, $metadata, $serviceKeys)
                : new Definition($mapping->rowSetClass())->setFactory([
                    new Reference(MappedTableAdapter::class),
                    'createDefined',
                ])->setArguments([$metadata]);
            $rowSet->setConfigurator([new Reference(MappedTableUnitOfWork::class), 'register']);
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
                [],
                new Reference(MappedTableAdapter::class),
                RowSetDependencies::compile($mappings),
            ]);
        if ($postgres) {
            $adapter->addTag('ultra.transaction.connection_provider');
        }
    }

    private function column(
        ContainerBuilder $container,
        MappedColumn $column,
        ?Reference $service,
    ): Definition|Reference {
        $codec = $column->codec;
        $id = null;
        // Only built-in codecs have immutable configuration and no application lifecycle.
        if (
            $codec instanceof ArrayCodec
            || $codec instanceof BooleanCodec
            || $codec instanceof DateCodec
            || $codec instanceof IntegerCodec
            || $codec instanceof JsonbCodec
            || $codec instanceof ScalarCodec
            || $codec instanceof TemporalCodec
            || $codec instanceof TextCodec
            || $codec instanceof UuidCodec
        ) {
            $id = '.ultra.mapped_table.column.' . hash('xxh128', serialize($column));
            if ($container->has($id)) {
                return new Reference($id);
            }
        }

        $definition = new Definition(MappedColumn::class, [
            $column->nullable,
            $codec instanceof ColumnCodec ? $this->inlineCodec($codec) : $service,
            $container->getParameterBag()->escapeValue($column->sqlType),
            $column->hasExplicitCollation,
            $container->getParameterBag()->escapeValue($column->defaultExpression),
            $column->indexed,
        ]);
        if (null === $id) {
            return $definition;
        }
        $container->setDefinition($id, $definition);

        return new Reference($id);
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

    /** @param list<string> $serviceKeys */
    private function postgresRowSet(
        ContainerBuilder $container,
        MappedRowSetMapping $mapping,
        Definition $metadata,
        array $serviceKeys,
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

        return new Definition($mapping->rowSetClass())->setFactory([
            new Reference(MappedTableAdapter::class),
            'createCompiled',
        ])->setArguments([] === $serviceKeys ? [$metadata, $compiledSql] : [$metadata, $compiledSql, $serviceKeys]);
    }
}

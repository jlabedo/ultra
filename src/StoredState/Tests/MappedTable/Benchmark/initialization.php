<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Benchmark;

use Doctrine\DBAL\DriverManager;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;

// Run this script against each installed checkout. No connection is opened.
if (3 !== count($argv) || !in_array($argv[2], ['10', '100', '1000'], true)) {
    throw new \InvalidArgumentException('Usage: php initialization.php CHECKOUT 10|100|1000');
}
require $argv[1] . '/vendor/autoload.php';

final class InitializationSchema
{
    public static int $size;

    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        $columns = [];
        foreach ([
            'integer',
            'text',
            'text',
            'text',
            'integer',
            'date',
            'boolean',
            'uuid',
            'text',
            'bigint',
        ] as $i => $type) {
            $columns[] = new ColumnDefinition('c' . $i, type: $type);
        }
        $tables = [];
        for ($i = 0; $i < self::$size; ++$i) {
            $tables[] = new TableDefinition(
                'records_' . $i,
                columns: $columns,
                primaryKey: ['c0'],
                attributes: [new OptimisticRowMapping()],
            );
        }

        return new SchemaDefinition($tables);
    }
}

$size = InitializationSchema::$size = (int) $argv[2];
$builder = new ContainerBuilder();
new SchemaExtension()->build($builder);
$builder->register(InitializationSchema::class)->setAutoconfigured(true);
new MappedTableExtension()->build($builder);
$builder->register(MappedTableAdapter::class, PostgresMappedTableAdapter::class)->setSynthetic(true)->setPublic(true);
$builder->setAlias('unit', MappedTableUnitOfWork::class)->setPublic(true);
for ($i = 0; $i < $size; ++$i) {
    $builder->setAlias('table.' . $i, 'records_' . $i)->setPublic(true);
}
$builder->compile();
$class = 'InitializationContainer' . bin2hex(random_bytes(6));
eval(substr(new PhpDumper($builder)->dump(['class' => $class]), 5));
$connection = DriverManager::getConnection(['driver' => 'pdo_pgsql']);
$iterations = intdiv(10000, $size);
foreach ([0, 1, 5, 100] as $percent) {
    $used = (int) ceil(($size * $percent) / 100);
    $samples = [];
    // Discard the first batch to warm up generated services and autoloading.
    for ($batch = 0; $batch <= 9; ++$batch) {
        $start = hrtime(true);
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $container = new $class();
            $container->set(MappedTableAdapter::class, new PostgresMappedTableAdapter($connection));
            $unit = $container->get('unit');
            for ($i = 0; $i < $used; ++$i) {
                $container->get('table.' . $i)->withKey(7);
            }
            if ($unit->hasPendingChanges()) {
                throw new \LogicException('Resolving keys must leave the buffers clean.');
            }
            $unit->flush();
            $unit->clear();
        }
        if ($batch > 0) {
            $samples[] = ((hrtime(true) - $start) / $iterations) / 1000;
        }
    }
    $initialized = 0;
    for ($i = 0; $i < $size; ++$i) {
        $initialized += (int) $container->initialized('table.' . $i);
    }
    if ($initialized < $used || $connection->isConnected()) {
        throw new \LogicException('Unexpected table initialization or database access.');
    }
    sort($samples);
    printf(
        "tables=%d percent=%d used=%d initialized=%d median_us=%.2f\n",
        $size,
        $percent,
        $used,
        $initialized,
        $samples[4],
    );
}

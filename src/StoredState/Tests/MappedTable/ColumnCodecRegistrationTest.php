<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\ColumnCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;
use Ultra\Time\Instant;

#[CoversNamespace('Ultra\MappedTable')]
final class ColumnCodecRegistrationTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_manual_registration_configures_one_column_with_its_own_representation(string $backend): void
    {
        $fixture = $this->fixture($backend, columnTypes: [
            'level' => new ColumnDefinition(
                'level',
                type: 'smallint',
                codec: new LevelCodec(new LevelPrefix('level:')),
            ),
        ]);
        $rows = $fixture->rows;
        $row = $rows->withKey('entry')->insert()->setColumns(['level' => 7, 'note' => '007']);
        self::assertSame(['level' => 'level:7'], $row->get(['level']));
        $fixture->flush($rows);

        $row = $rows->withKey('entry');
        self::assertSame(['level' => 'level:7', 'note' => '007'], $row->observe(['level', 'note']));
        $row->expectColumnValue('level', 7)->setColumn('level', 8);
        $fixture->flush($rows);
        self::assertSame(['level' => 'level:8'], $rows->withKey('entry')->get(['level']));
    }

    public function test_postgres_reads_detach_nested_values_reused_by_a_custom_codec(): void
    {
        $codec = new class extends ColumnCodec {
            private readonly \stdClass $decoded;

            public function __construct()
            {
                $this->decoded = (object) ['nested' => (object) ['value' => '']];
            }

            public function normalize(mixed $value): \stdClass
            {
                return (object) ['nested' => clone $value->nested];
            }

            public function decode(mixed $value): \stdClass
            {
                $this->decoded->nested->value = (string) $value;

                return $this->decoded;
            }

            public function encode(mixed $value): string
            {
                return $value->nested->value;
            }
        };
        $fixture = $this->fixture('postgres', columnTypes: [
            'note' => new ColumnDefinition('note', type: 'text', nullable: true, codec: $codec),
        ]);
        $fixture->seed(['id' => 'a', 'note' => 'first']);
        $fixture->seed(['id' => 'b', 'note' => 'second']);
        $rows = $fixture->rows;

        $first = $rows->withKey('a')->get(['note']);
        $second = $rows->withKey('b')->get(['note']);
        self::assertSame('first', $first['note']->nested->value);
        self::assertSame('second', $second['note']->nested->value);

        [$first, $second] = $rows->observeMany(['a', 'b'], ['note']);
        self::assertSame('first', $first['note']->nested->value);
        self::assertSame('second', $second['note']->nested->value);
        $first['note']->nested->value = 'changed by the caller';
        $fixture->flush($rows);
    }

    public function test_the_dumped_container_uses_a_private_codec_service_for_one_mapped_column(): void
    {
        $builder = new ContainerBuilder();
        new SchemaExtension()->build($builder);
        $builder->register(LevelsSchema::class)->setAutoconfigured(true);
        new MappedTableExtension()->build($builder);
        $builder->register(MappedTableAdapter::class, InMemoryMappedTableAdapter::class)->setSynthetic(true);
        $builder->setAlias('public.levels', 'levels')->setPublic(true);
        $builder->register('test.counter', IntegerCodec::class);
        $builder->register('test.level_prefix', LevelPrefix::class)->setArguments(['rank:']);
        $builder->register('test.level_codec', LevelCodec::class)->setArguments([new Reference('test.level_prefix')]);
        $builder->compile();

        $class = 'CompiledCodecRowSets' . bin2hex(random_bytes(6));
        $file = tempnam(sys_get_temp_dir(), 'mapped-column-codec-');
        assert(is_string($file));
        try {
            file_put_contents($file, new PhpDumper($builder)->dump(['class' => $class]));
            require $file;
        } finally {
            unlink($file);
        }

        $compiled = new $class();
        $compiled->set(MappedTableAdapter::class, new InMemoryMappedTableAdapter(new InMemoryRowDatabase()));
        $entry = $compiled->get('public.levels')->withKey('entry');
        $entry->insert(['level' => 12]);
        $entry->update(['counter' => 2]);
        $entry->update(['counter' => new Increment(3)]);
        self::assertSame(['counter' => 5], $entry->get(['counter']));
        $entry->update(['created_at' => Instant::fromEpochMicroseconds(999999)]);
        self::assertSame(['created_at' => '1970-01-01 00:00:00'], $entry->get(['created_at']));
        self::assertSame(['level' => 'rank:12'], $entry->get(['level']));
    }

    public function test_manual_compilation_requires_a_codec_instance(): void
    {
        $definition = LevelsSchema::definition()->table('levels');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('test.level_codec');
        new InMemoryMappedTableAdapter(new InMemoryRowDatabase())->compileRowSet($definition);
    }
}

final class LevelsSchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(
            'levels',
            columns: [
                new ColumnDefinition('id', type: 'text'),
                new ColumnDefinition('created_at', type: 'timestamp(0)'),
                new ColumnDefinition('level', type: 'smallint', codec: 'test.level_codec'),
                new ColumnDefinition('counter', type: 'bigint', codec: 'test.counter'),
            ],
            primaryKey: ['id'],
            attributes: [new BatchedRowMapping()],
        )]);
    }
}

final readonly class LevelPrefix
{
    public function __construct(
        public string $text,
    ) {}
}

final class LevelCodec extends ColumnCodec
{
    public function __construct(
        private readonly LevelPrefix $prefix,
    ) {}

    public function normalize(mixed $value): string
    {
        return match (true) {
            is_int($value) => $this->prefix->text . $value,
            is_string($value) && str_starts_with($value, $this->prefix->text) => $value,
            default => throw new \InvalidArgumentException('Expected a level.'),
        };
    }

    public function encode(mixed $value): int
    {
        return (int) substr($value, strlen($this->prefix->text));
    }
}

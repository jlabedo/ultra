<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\Codec\ScalarCodec;
use Ultra\Schema\ColumnCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class KeyIsolationTest extends RowSetTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function singleColumnAddresses(): iterable
    {
        foreach (self::backends() as $backendName => [$backend]) {
            foreach (['scalar', 'Stringable', 'structured Stringable', 'associative Stringable'] as $address) {
                yield $backendName . ' ' . $address => [$backend, $address];
            }
        }
    }

    #[DataProvider('singleColumnAddresses')]
    public function test_the_default_single_column_key_accepts_equivalent_addresses(
        string $backend,
        string $address,
    ): void {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $key = match ($address) {
            'scalar' => 'row',
            'Stringable' => self::stringable('row'),
            'structured Stringable' => new MappedKey(['id' => self::stringable('row')]),
            'associative Stringable' => ['id' => self::stringable('row')],
        };
        $rows->withKey($key)->insert()->setColumn('status', 'pending');
        $rows->withKey('row')->setColumn('status', 'saved');
        static::assertSame(['status' => 'saved'], $rows->withKey($key)->get(['status']));
        $rows->expectSameRowKeys([$key]);
        $fixture->flush($rows);
        $rows->clear();
        static::assertSame(['status' => 'saved'], $rows->withKey($key)->get(['status']));
        static::assertSame(['id' => 'row'], $rows->withKey($key)->get([]));
        $rows->expectSameRowKeys([$key]);
        $fixture->flush($rows);
    }

    public function test_keys_without_a_codec_preserve_integer_and_string_identity(): void
    {
        $fixture = $this->fixture('memory');
        $definition = new TableDefinition(
            $fixture->tableName,
            columns: [
                new ColumnDefinition('id', type: 'text', codec: new ScalarCodec()),
                new ColumnDefinition('status', type: 'text', nullable: true),
            ],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping()],
        );
        $rows = $fixture->adapter->compileRowSet($definition)();
        $rows->withKey(1)->insert()->setColumn('status', 'integer');
        $rows->withKey('1')->insert()->setColumn('status', 'string');

        static::assertSame(['status' => 'integer'], $rows->withKey(1)->get(['status']));
        static::assertSame(['status' => 'string'], $rows->withKey('1')->get(['status']));
        $fixture->flush($rows);
        static::assertSame(['status' => 'integer'], $rows->withKey(1)->get(['status']));
        static::assertSame(['status' => 'string'], $rows->withKey('1')->get(['status']));
    }

    public function test_a_custom_codec_normalizes_a_domain_key_before_buffering(): void
    {
        $codec = new class extends ColumnCodec {
            public static function representation(): string
            {
                return 'string';
            }

            public static function supportsKeys(): bool
            {
                return true;
            }

            public function normalize(mixed $value): string
            {
                return match (true) {
                    $value instanceof WarehouseKey => $value->value,
                    is_string($value) => $value,
                    default => throw new \InvalidArgumentException('Expected a warehouse key.'),
                };
            }
        };
        $fixture = $this->fixture('memory', columnTypes: ['id' => new ColumnDefinition(
            'id',
            type: 'text',
            codec: $codec,
        )]);
        $rows = $fixture->rows;
        $rows->withKey(WarehouseKey::North)->insert()->setColumn('status', 'pending');
        $rows->withKey('north')->setColumn('status', 'saved');

        $updates = $rows->updatePlan()->rowUpdates;
        static::assertCount(1, $updates);
        static::assertSame(['id' => 'north'], $updates[0]->key->values);
        $fixture->flush($rows);
        static::assertSame([['status' => 'saved']], $rows->getMany([WarehouseKey::North], ['status']));
    }

    #[TestWith(['text'])]
    #[TestWith(['varchar(32)'])]
    public function test_postgres_grouped_reads_preserve_literal_text_keys_and_projection_order(string $type): void
    {
        $fixture = $this->fixture('postgres', columnTypes: ['id' => $type]);
        $ids = ['', 'NULL', 'null', '1', '01', 'a,b', '{x}', 'a"b', 'a\\b', " \nété\t "];
        $expected = [];
        foreach ($ids as $index => $id) {
            $row = ['status' => (string) $index, 'id' => $id];
            $fixture->seed($row);
            $expected[] = $row;
        }

        static::assertSame(array_reverse($expected), $fixture->rows->getMany(array_reverse($ids), ['status', 'id']));
        static::assertSame(
            [['status' => '5'], null, ['status' => '1'], ['status' => '5']],
            $fixture->rows->getMany(['a,b', 'missing', 'NULL', 'a,b'], ['status']),
        );
    }

    #[TestWith(['integer', 2147483647])]
    #[TestWith(['bigint', PHP_INT_MAX])]
    public function test_postgres_grouped_reads_match_canonical_integers_across_the_key_range(
        string $type,
        int $max,
    ): void {
        $fixture = $this->fixture('postgres', columnTypes: ['id' => $type]);
        $fixture->seed(['id' => $max]);
        $fixture->seed(['id' => -1]);

        static::assertSame(
            [['id' => -1], null, ['id' => $max], ['id' => -1]],
            $fixture->rows->getMany(['-01', 0, (string) $max, -1], []),
        );
    }

    public function test_postgres_integer_aliases_share_the_buffer_and_plan(): void
    {
        $fixture = $this->fixture('postgres', columnTypes: ['id' => 'integer']);
        $fixture->seed(['id' => 1, 'status' => 'draft']);
        $rows = $fixture->rows;
        $rows->withKey('01')->expectColumnValue('status', 'draft')->setColumn('status', 'ready');
        static::assertSame(['status' => 'ready'], $rows->withKey(1)->get(['status']));

        $rows
            ->withKey(new MappedKey(['id' => '+0001']))
            ->expectColumnValue('id', '01')
            ->expectColumnValue('status', 'ready')
            ->setColumn('status', 'saved');

        $updates = $rows->updatePlan()->rowUpdates;
        static::assertCount(1, $updates);
        static::assertSame(['id' => 1], $updates[0]->key->values);
        static::assertSame(['status' => 'draft'], $updates[0]->expectedColumns);
        static::assertSame(['status' => 'saved'], $updates[0]->setColumns);
        $fixture->flush($rows);
        static::assertSame(['status' => 'saved'], $fixture->stored(1, ['status']));
        static::assertSame(['id' => 1], $rows->withKey('1')->get([]));
    }

    #[DataProvider('backends')]
    public function test_date_aliases_share_the_buffer_and_plan(string $backend): void
    {
        $fixture = $this->fixture($backend, columnTypes: ['id' => 'date']);
        $fixture->seed(['id' => '2026-03-07', 'status' => 'draft']);
        $rows = $fixture->rows;
        $date = new \DateTimeImmutable('2026-03-07T00:15:00+02:00');
        $rows->withKey($date)->setColumn('status', 'ready');
        static::assertSame(['status' => 'ready'], $rows->withKey('2026-3-7')->get(['status']));
        $rows->withKey(['id' => $date])->expectColumnValue('id', '2026-3-07')->setColumn('status', 'saved');

        $updates = $rows->updatePlan()->rowUpdates;
        static::assertCount(1, $updates);
        static::assertSame(['id' => '2026-03-07'], $updates[0]->key->values);
        $fixture->flush($rows);
        $rows->clear();
        static::assertSame(
            [['id' => '2026-03-07', 'status' => 'saved'], null],
            $rows->getMany([$date, '2026-3-8'], ['id', 'status']),
        );
    }

    #[TestWith(['2025-02-29'])]
    #[TestWith(['03/07/2026'])]
    #[TestWith(['0000-01-01'])]
    #[TestWith([null, 'Expected a date string or DateTimeInterface.'])]
    public function test_an_invalid_date_key_is_rejected_before_it_enters_the_postgres_buffer(
        mixed $key,
        string $reason = 'Use a valid date key in YYYY-MM-DD format.',
    ): void {
        $fixture = $this->fixture('postgres', columnTypes: ['id' => 'date']);
        $rows = $fixture->rows;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid key for mapped column "%s.id". %s',
            $fixture->tableName,
            $reason,
        ));
        $rows->withKey($key);
    }

    public function test_postgres_normalizes_the_owner_and_item_keys_to_the_same_identity(): void
    {
        $fixture = $this->fixture('postgres', ['owner', 'id'], columnTypes: ['owner' => 'integer', 'id' => 'integer']);
        $rows = $fixture->adapter->compileRowSet(
            new TableDefinition(
                $fixture->tableName,
                columns: [
                    new ColumnDefinition('owner', type: 'integer'),
                    new ColumnDefinition('id', type: 'integer'),
                ],
                primaryKey: ['owner', 'id'],
                attributes: [new OptimisticRowMapping(ownerColumns: ['owner'])],
            ),
        )();
        $rows->withKey(['owner' => '01', 'id' => '02'])->insert();

        $key = new MappedKey(['owner' => 1, 'id' => 2]);
        static::assertEquals([$key], $rows->observeKeysForOwner(['owner' => 1]));
        static::assertEquals([$key], $rows->observeKeysForOwner(['owner' => '+001']));
        static::assertCount(1, $rows->updatePlan()->memberships);
        $fixture->flush($rows);
        static::assertEquals([$key], $rows->observeKeysForOwner(['owner' => '01']));
    }

    public function test_an_out_of_range_integer_is_rejected_before_it_enters_the_postgres_buffer(): void
    {
        $fixture = $this->fixture('postgres', columnTypes: ['id' => 'integer']);
        $rows = $fixture->rows;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid key for mapped column "%s.id". Mapped integer is outside the PostgreSQL integer range.',
            $fixture->tableName,
        ));
        $rows->withKey('002147483648');
    }

    public function test_postgres_keeps_distinct_utf8_key_spellings_in_separate_rows(): void
    {
        $fixture = $this->fixture('postgres');
        $rows = $fixture->rows;
        $composed = "\u{e9}";
        $decomposed = "e\u{301}";
        $rows->withKey($composed)->insert()->setColumn('status', 'composed');
        $rows->withKey($decomposed)->insert()->setColumn('status', 'decomposed');

        static::assertCount(2, $rows->updatePlan()->rowUpdates);
        $fixture->flush($rows);
        static::assertSame(
            [['status' => 'composed'], ['status' => 'decomposed']],
            $rows->getMany([$composed, $decomposed], ['status']),
        );
    }

    #[DataProvider('backends')]
    public function test_composite_keys_keep_colliding_item_ids_independent(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $one = ['owner' => self::stringable('one'), 'tenant' => 'prod'];
        $two = ['owner' => 'two', 'tenant' => 'prod'];
        $dev = ['owner' => 'one', 'tenant' => 'dev'];
        foreach ([$one, $two, $dev] as $index => $owner) {
            $item = [...$owner, 'id' => self::stringable('same')];
            $rows
                ->withKey($item)
                ->insert()
                ->setColumn('status', 'value-' . $index);
        }
        $fixture->flush($rows);

        $key = new MappedKey([...$one, 'id' => self::stringable('same')]);
        static::assertSame(['id' => 'same', 'owner' => 'one', 'tenant' => 'prod'], $key->values);
        static::assertTrue($key->matches($one));
        static::assertEquals($key, new MappedKey($one)->mergedWith(['id' => 'same']));
        static::assertSame($key->values, $rows->withKey($key->values)->get([]));
        static::assertEquals([$key], $rows->observeKeysForOwner($one));
        $other = [...$two, 'id' => 'other'];
        $fixture->seed([...$other, 'status' => 'draft']);
        $rows->withKey($other)->setColumn('status', 'published');
        $rows->withKey($key)->setColumn('status', 'updated');
        $fixture->flush($rows);

        static::assertSame(['status' => 'published'], $rows->withKey($other)->get(['status']));
        static::assertSame(['status' => 'updated'], $rows->withKey($key)->get(['status']));
        $rows->withKey($key)->delete();
        $fixture->flush($rows);
        static::assertNull($rows->withKey($key)->get());
        static::assertSame(['status' => 'value-1'], $rows->withKey([...$two, 'id' => 'same'])->get(['status']));
        static::assertSame(['status' => 'value-2'], $rows->withKey([...$dev, 'id' => 'same'])->get(['status']));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidAddresses(): iterable
    {
        yield 'scalar for a composite key' => ['scalar'];
        yield 'missing key column' => ['missing'];
        yield 'positional key array' => ['positional'];
        yield 'associative key outside the collection' => ['outside'];
    }

    #[DataProvider('invalidAddresses')]
    public function test_addresses_must_match_the_declared_key_or_owner(string $case): void
    {
        [, $rows] = $this->ownedRows('memory');
        $owner = ['tenant' => 'prod', 'owner' => 'one'];
        $outside = ['tenant' => 'prod', 'owner' => 'two', 'id' => 'same'];
        $this->expectException(\InvalidArgumentException::class);
        match ($case) {
            'scalar' => $rows->withKey('same'),
            'missing' => $rows->withKey(new MappedKey(['id' => 'same'])),
            'positional' => $rows->withKey(['prod', 'one', 'same']),
            'outside' => $rows->expectSameRowKeysForOwner($owner, [$outside]),
        };
    }

    public function test_the_in_memory_storage_api_preserves_scopes_and_unscoped_upserts(): void
    {
        $database = new InMemoryRowDatabase();
        $database->writeRow('rows', 'id', ['id' => 'same', 'owner' => 'one', 'status' => 'first'], ['owner' => 'one']);
        $database->writeRow('rows', 'id', ['id' => 'same', 'owner' => 'two', 'status' => 'second'], ['owner' => 'two']);
        $database->writeRow('rows', 'id', ['id' => 'other', 'owner' => 'one'], ['owner' => 'one']);
        $database->writeRow(
            'rows',
            'id',
            ['id' => 'same', 'owner' => 'one', 'status' => 'updated'],
            ['owner' => 'one'],
        );
        static::assertSame('updated', $database->row('rows', 'id', 'same', scopeColumns: ['owner' => 'one'])['status']);
        static::assertSame('second', $database->row('rows', 'id', 'same', scopeColumns: ['owner' => 'two'])['status']);
        static::assertSame(['other', 'same'], array_keys($database->rows('rows', 'id', scopeColumns: [
            'owner' => 'one',
        ])));
        $database->deleteRow('rows', 'id', 'same', ['owner' => 'one']);
        static::assertFalse($database->row('rows', 'id', 'same', scopeColumns: ['owner' => 'one']));
        static::assertSame('second', $database->row('rows', 'id', 'same', scopeColumns: ['owner' => 'two'])['status']);
        $database->writeRow('unscoped', 'id', ['id' => 'same', 'status' => 'first']);
        $database->writeRow('unscoped', 'id', ['id' => 'same', 'status' => 'last']);
        static::assertSame('last', $database->row('unscoped', 'id', 'same')['status']);
        static::assertCount(1, $database->rows('unscoped', 'id'));
    }

    public function test_rollback_restores_scoped_rows_after_an_unscoped_delete(): void
    {
        $database = new InMemoryRowDatabase();
        $first = new MappedKey(['owner' => 'one', 'id' => 1]);
        $second = new MappedKey(['owner' => 'two', 'id' => 1]);
        $database->writeRowByKey('rows', $first, ['status' => 'first']);
        $database->writeRowByKey('rows', $second, ['status' => 'second']);
        static::assertSame('first', $database->row('rows', 'id', 1)['status']);

        $database->beginTransaction();
        $database->deleteRow('rows', 'id', 1);
        static::assertFalse($database->rowByKey('rows', $first));
        static::assertFalse($database->rowByKey('rows', $second));
        $database->seedRow('rows', 'id', ['id' => 1, 'status' => 'replacement']);
        static::assertSame('replacement', $database->row('rows', 'id', 1)['status']);
        $database->rollBack();

        static::assertSame('first', $database->row('rows', 'id', 1)['status']);
        static::assertSame('second', $database->rowByKey('rows', $second)['status']);
    }

    private static function stringable(string $value): \Stringable
    {
        return new readonly class($value) implements \Stringable {
            public function __construct(
                private string $value,
            ) {}

            public function __toString(): string
            {
                return $this->value;
            }
        };
    }
}

enum WarehouseKey: string
{
    case North = 'north';
}

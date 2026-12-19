<?php

declare(strict_types=1);

namespace Ultra\Sql\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ultra\Sql\Columns;
use Ultra\Sql\Joins;
use Ultra\Sql\Where;

use function Ultra\Sql\all;
use function Ultra\Sql\any;
use function Ultra\Sql\assignments;
use function Ultra\Sql\expr;
use function Ultra\Sql\identifier;
use function Ultra\Sql\in;
use function Ultra\Sql\join;
use function Ultra\Sql\not_in;
use function Ultra\Sql\rows;
use function Ultra\Sql\sql;
use function Ultra\Sql\values;
use function Ultra\Sql\where;

final class CompositionTest extends TestCase
{
    public function test_repeated_subqueries_and_scalar_slots_bind_in_sql_order(): void
    {
        $scope = sql('SELECT id FROM teams WHERE owner = {id}', id: 8);
        $input = "O'Brien {id} ? --";
        $query = sql(
            'SELECT {name}, {id}, {name} WHERE {id} IN ({scope}) OR {other} IN ({scope})',
            other: null,
            scope: $scope,
            id: 2,
            name: $input,
        );

        self::assertSame(
            'SELECT ?, ?, ? WHERE ? IN (SELECT id FROM teams WHERE owner = ?) OR ? IN (SELECT id FROM teams WHERE owner = ?)',
            $query->sql,
        );
        self::assertSame([$input, 2, $input, 2, 8, null, 8], $query->params);
    }

    public function test_markers_in_postgres_literals_identifiers_and_comments_remain_untouched(): void
    {
        $template = <<<'SQL'
            SELECT '{x}''?', E'it\'s {x}?', "a""{x}?", $$?{x}$$, $tag$ {x}? $tag$,
                   data ?? 'key', data ??| array['x'] -- {x} ?
            /* {x} /* ? */ {x} */ WHERE id = {id}::int
            SQL;
        $query = sql($template, id: 42);
        self::assertSame(str_replace('{id}', '?', $template), $query->sql);
        self::assertSame([42], $query->params);
        self::assertEquals($query, expr($query->sql, 42));
    }

    public function test_snapshots_share_a_source_without_leaking_later_filters_or_joins(): void
    {
        $columns = new Columns()->add('u.id', 'u.name');
        $joins = new Joins()->define('company', 'LEFT JOIN companies c ON u.company = c.id');
        $where = new Where()->and('u.active = ?', false);
        $source = sql('FROM users u{joins} {where}', joins: $joins, where: $where);
        $page = sql('SELECT {columns} {source} LIMIT {n}', columns: $columns, source: $source, n: 10);

        $columns->add(expr('? AS label', 'filtered'));
        $joins->require('company')->add('JOIN countries k ON c.country = k.id')->require('company');
        $where->and(in('k.id', [1, 2]));
        $filtered = sql(
            'SELECT {columns} FROM users u {joins} {where}',
            where: $where,
            joins: $joins,
            columns: $columns,
        );
        $count = sql('SELECT count(*) {source}', source: $source);

        self::assertSame('SELECT u.id, u.name FROM users u WHERE (u.active = ?) LIMIT ?', $page->sql);
        self::assertSame([false, 10], $page->params);
        self::assertSame('SELECT count(*) FROM users u WHERE (u.active = ?)', $count->sql);
        self::assertSame([false], $count->params);
        self::assertSame(
            "SELECT u.id, u.name, ? AS label FROM users u LEFT JOIN companies c ON u.company = c.id\n"
            . 'JOIN countries k ON c.country = k.id WHERE (u.active = ?) AND (k.id IN (?, ?))',
            $filtered->sql,
        );
        self::assertSame(['filtered', false, 1, 2], $filtered->params);
    }

    public function test_empty_lists_and_optional_predicates_keep_distinct_meanings(): void
    {
        self::assertSame('', where(null)->sql);
        self::assertSame('', join(', ')->sql);
        self::assertSame('TRUE', all(null)->sql);
        self::assertSame('FALSE', any()->sql);
        self::assertSame('WHERE (FALSE)', where(null, in('id', []))->sql);
        self::assertSame('TRUE', not_in('id', [])->sql);
        $query = not_in(expr('coalesce(id, ?)', 0), [3, 5]);
        self::assertSame('coalesce(id, ?) NOT IN (?, ?)', $query->sql);
        self::assertSame([0, 3, 5], $query->params);
    }

    public function test_names_are_quoted_as_one_identifier_and_values_stay_bound(): void
    {
        $changes = assignments(['contact."name' => 'NULL', 'phone' => null, 'price' => 1.5]);
        $query = sql('UPDATE {table} SET {changes}', table: identifier('my."table'), changes: $changes);

        self::assertSame('UPDATE "my.""table" SET "contact.""name" = ?, "phone" = ?, "price" = ?', $query->sql);
        self::assertSame(['NULL', null, 1.5], $query->params);
    }

    public function test_list_bindings_snapshot_referenced_values(): void
    {
        $value = 1;
        $list = values([&$value, null]);
        $value = 2;

        self::assertSame('?, ?', $list->sql);
        self::assertSame([1, null], $list->params);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_composition_fails_before_execution(callable $compose): void
    {
        $this->expectException(InvalidArgumentException::class);
        $compose();
    }

    public static function invalidInputs(): iterable
    {
        yield 'missing name' => [static fn() => sql('SELECT {missing}')];
        yield 'unused name' => [static fn() => sql("SELECT '{x}'", x: null)];
        yield 'missing value' => [static fn() => expr('? + ?', 1)];
        yield 'extra value' => [static fn() => expr('?', 1, 2)];
        yield 'mixed markers' => [static fn() => sql('? + {x}', x: 1)];
        yield 'native marker' => [static fn() => expr('$1')];
        yield 'pdo name' => [static fn() => sql('SELECT :value')];
        yield 'unclosed quote' => [static fn() => sql("SELECT '")];
        yield 'zero byte' => [static fn() => sql("SELECT \0")];
        yield 'empty name' => [static fn() => identifier('')];
        yield 'unknown join' => [static fn() => new Joins()->require('team')];
        yield 'duplicate definition' => [
            static fn() => new Joins()
                ->define('x', 'JOIN x')
                ->define('x', 'JOIN y'),
        ];
        yield 'extra predicate argument' => [static fn() => new Where()->and(sql('TRUE'), 1)];
        yield 'empty assignment' => [static fn() => assignments([])];
        yield 'separator marker' => [static fn() => join(' ? ', sql('a'), sql('b'))];
        yield 'keyed list' => [static fn() => values(['id' => 1])];
        yield 'empty list' => [static fn() => values([])];
        yield 'nested list' => [static fn() => values([[1]])];
        yield 'empty batch' => [static fn() => rows([])];
        yield 'empty row' => [static fn() => rows([[]])];
        yield 'unequal widths' => [static fn() => rows([[1], [1, 2]])];
    }
}

<?php

declare(strict_types=1);

namespace Ultra\Sql\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ultra\Dbal\Connection;
use Ultra\Dbal_Doctrine\Connection as Doctrine;
use Ultra\Dbal_Postgres\Connection as Native;
use Ultra\Postgres\Connection as Client;
use Ultra\Sql\Columns;
use Ultra\Sql\Joins;
use Ultra\Sql\Where;
use Ultra\Testing\PostgresConnectionSupport;

use function Ultra\Sql\all;
use function Ultra\Sql\any;
use function Ultra\Sql\assignments;
use function Ultra\Sql\expr;
use function Ultra\Sql\in;
use function Ultra\Sql\rows;
use function Ultra\Sql\sql;
use function Ultra\Sql\where;

final class PostgresTest extends TestCase
{
    public static function adapters(): iterable
    {
        yield 'native' => ['native'];
        yield 'Doctrine' => ['doctrine'];
    }

    private function connection(string $adapter): Connection
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise SQL composition on PostgreSQL.');
        }

        return 'native' === $adapter
            ? new Native(new Client($dsn))
            : new Doctrine(PostgresConnectionSupport::connection($dsn));
    }

    public function test_native_json_operators_work_with_and_without_an_outer_parameter(): void
    {
        $db = $this->connection('native');
        $check = sql(<<<'SQL'
            '{"??":1}'::jsonb ?? '??'
            SQL);
        $plain = sql('SELECT 1 WHERE {check}', check: $check);
        $bound = sql('SELECT {n}::int WHERE {predicate}', n: 2, predicate: all($check));

        self::assertSame(2, $db->query($bound->sql, $bound->params)->await()->fetchOne());
        self::assertSame(1, $db->query($plain->sql, $plain->params)->await()->fetchOne());
    }

    #[DataProvider('adapters')]
    public function test_a_disjunction_cannot_bypass_the_tenant_condition(string $adapter): void
    {
        $db = $this->connection($adapter);
        $query = sql(<<<'SQL'
            SELECT id FROM (VALUES
                (1, 7, false, '{"open":true}'::jsonb),
                (2, 8, false, '{"open":true}'::jsonb),
                (3, 7, true, '{}'::jsonb),
                (4, 7, false, '{}'::jsonb)
            ) AS docs(id, tenant, shared, metadata)
            {where}
            ORDER BY id
            SQL, where: where(expr('tenant = ?', 7), expr('shared OR jsonb_exists(metadata, ?)', 'open')));
        self::assertSame([[1], [3]], $db->query($query->sql, $query->params)->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_a_filter_and_sort_share_one_join_and_on_preserves_untranslated_products(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE products (id int, tenant int)');
        $db->execute('CREATE TEMP TABLE labels (product int, locale text, title text)');
        $db->execute('INSERT INTO products VALUES (1, 7), (2, 7), (3, 7), (4, 8)');
        $db->execute(
            "INSERT INTO labels VALUES (1, 'fr', 'Vin'), (1, 'en', 'Wine'), (2, 'fr', 'Eau'), (3, 'en', 'Water')",
        );

        $where = new Where()->and('p.tenant = ?', 7);
        $columns = new Columns()->add('p.id');
        $joins = new Joins()->define('label', sql('LEFT JOIN labels l ON {on}', on: all(
            sql('l.product = p.id'),
            expr('l.locale = ?', 'fr'),
        )));

        $page = static fn(string $sort) => sql(
            'SELECT {columns} FROM products p {joins} {where} ORDER BY {sort} LIMIT {limit}',
            limit: 5,
            where: $where,
            joins: $joins,
            columns: $columns,
            sort: sql($sort),
        );

        $plain = $page('p.id');
        self::assertStringNotContainsString('JOIN', $plain->sql);
        self::assertSame([[1], [2], [3]], $db->query($plain->sql, $plain->params)->await()->fetchAllNumeric());

        $joins->require('label');
        $columns->add('l.title');
        $sorted = $page('l.title NULLS LAST');
        self::assertSame(['fr', 7, 5], $sorted->params);
        self::assertSame(
            [[2, 'Eau'], [1, 'Vin'], [3, null]],
            $db->query($sorted->sql, $sorted->params)->await()->fetchAllNumeric(),
        );

        $joins->require('label');
        $where->and(any(expr('l.title = ?', 'Vin'), null, sql('l.title IS NULL')));
        $filtered = $page('l.title NULLS LAST');
        self::assertSame(
            [[1, 'Vin'], [3, null]],
            $db->query($filtered->sql, $filtered->params)->await()->fetchAllNumeric(),
        );
    }

    #[DataProvider('adapters')]
    public function test_batch_upserts_and_partial_changes_bind_values_and_preserve_unselected_rows(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE people (id int PRIMARY KEY, name text, phone text)');
        $db->execute("INSERT INTO people VALUES (2, 'Old', '123')");
        $name = "O'Brien {x} ? --";
        $insert = sql('INSERT INTO people (id, name, phone) VALUES {rows} ON CONFLICT (id) DO UPDATE SET name = excluded.name', rows: rows([
            [1, $name, '456'],
            [2, 'New', null],
        ]));
        self::assertSame(2, $db->execute($insert->sql, $insert->params)->await());

        $update = sql(
            'UPDATE people SET {changes} {where} RETURNING name, phone',
            where: where(in('id', [1])),
            changes: assignments(['phone' => null]),
        );
        self::assertSame([[$name, null]], $db->query($update->sql, $update->params)->await()->fetchAllNumeric());
        self::assertSame(
            [['New', '123']],
            $db->query('SELECT name, phone FROM people WHERE id = 2')->await()->fetchAllNumeric(),
        );
    }
}

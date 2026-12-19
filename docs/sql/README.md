# SQL composition

[ultra/sql](../../src/Sql/Runtime/composer.json) builds PostgreSQL queries with PHP 8.5+ alone.
It is included in [ultra/ultra](../development.md#what-composer-installs). Composer loads the
[functions](../../src/Sql/Runtime/functions.php) in the `Ultra\Sql` namespace.

## Optional filters

Keep the fixed part of the query in SQL. Compose just the parts that vary.

```php
use function Ultra\Sql\{any, expr, sql, where};

$query = sql(
    <<<'SQL'
    SELECT u.id, u.name
    FROM users u
    {where}
    ORDER BY u.name, u.id
    LIMIT {limit}
    SQL,
    where: where(
        expr('u.tenant_id = ?', $tenantId),
        $active === null ? null : expr('u.active = ?', $active),
        $search === null ? null : any(
            expr('u.name ILIKE ?', "%$search%"),
            expr('u.email ILIKE ?', "%$search%"),
        ),
    ),
    limit: 20,
);

$users = $db->query($query->sql, $query->params)->await()->fetchAllAssociative();
```

[Fragment](../../src/Sql/Runtime/Fragment.php) is an immutable pair of SQL text and ordered
parameters. Pass the same pair to [Ultra DBAL](../dbal/README.md#execution), including inside
a pipeline. The caller chooses the connection, operation and transaction.

- `sql()` accepts `{name}` slots and PHP named arguments. Use ASCII letters, digits and underscores,
  starting with a letter or underscore. PHP reserves `template` for the first argument.
- A scalar or `null` becomes a positional `?`. Each fragment contributes its SQL and parameters
  at the slot. Repeated slots repeat their parameters in SQL order. `expr()` accepts positional
  `?` markers and their values directly. Missing, unused and mixed markers raise `InvalidArgumentException`.
- Keep templates, expressions, separators and column or join SQL under application control.
  Pass external values as parameters. Select sort expressions and writable fields from an allowlist.
  `identifier($name)` quotes one name, including literal dots. Compose qualified names with
  `sql('{schema}.{table}', schema: identifier($schema), table: identifier($table))`.
- The scanner skips standard strings, escape strings, quoted identifiers, dollar quotes and
  SQL comments, including nested block comments. Keep standard-conforming strings enabled.
  Supply complete SQL tokens and leave whitespace between adjacent clauses.
- For the [native PostgreSQL driver](../postgres/README.md), write `??` for an operator question
  mark. Fragments retain that escape for parameterized execution and emit `?` when the final
  parameter list is empty. Other drivers can parse these markers differently. Prefer
  `expr('jsonb_exists(metadata, ?)', $key)` for a key check shared across adapters.

## Shared joins

A filter and a sort can independently request one join. Keep any condition that should
preserve unmatched rows in the `ON` clause.

```php
use Ultra\Sql\{Columns, Joins, Where};
use function Ultra\Sql\{expr, sql};

$columns = new Columns()->add('p.id', 'p.price');
$joins = new Joins()->define('label', expr(
    'LEFT JOIN labels l ON l.product = p.id AND l.locale = ?',
    $locale,
));
$where = new Where()->and('p.tenant = ?', $tenantId);
$order = sql('p.id');

if ($search !== null) {
    $joins->require('label');
    $where->and('l.title ILIKE ?', "%$search%");
}
if ($sortByTitle) {
    $joins->require('label');
    $columns->add('l.title');
    $order = sql('l.title NULLS LAST, p.id');
}

$source = sql(
    <<<'SQL'
    FROM products p
    {joins}
    {where}
    SQL,
    joins: $joins,
    where: $where,
);
$count = sql('SELECT count(*) {source}', source: $source);
$page = sql('SELECT {columns} {source} ORDER BY {order} LIMIT {n}',
    columns: $columns, source: $source, order: $order, n: 20,
);
```

`Joins::add()` always appends a join. `define()` registers one by name and `require()` appends it
on first request. Duplicate definitions and unknown names fail. Request dependent joins after
their prerequisites. The application owns aliases and cardinality. The example assumes at most
one label per product and locale. Consider `EXISTS` for a filter over a one-to-many relation.

`Columns`, `Joins` and `Where` implement [FragmentBuilder](../../src/Sql/Runtime/FragmentBuilder.php).
Composition calls `build()` to capture each named slot. Later changes leave existing fragments intact.

## Groups and lists

| Function | Result | Empty input |
| --- | --- | --- |
| `join($separator, ...$parts)` | Fragments joined in order | Empty fragment |
| `where(...$conditions)` | `WHERE` with grouped `AND` predicates | Empty fragment |
| `all(...$conditions)` | Grouped `AND` expression | `TRUE` |
| `any(...$conditions)` | Grouped `OR` expression | `FALSE` |
| `in($expression, $values)` | Membership in a bound list | `FALSE` |
| `not_in($expression, $values)` | Exclusion from a bound list | `TRUE` |
| `values($values)` | Comma-separated markers without parentheses | Exception |
| `rows($rows)` | Parenthesized groups for `VALUES` | Exception |
| `assignments($changes)` | Quoted names and bound values for `SET` | Exception |

`join`, `where`, `all` and `any` skip `null` and empty fragments. Keep mandatory restrictions
explicit, especially on writes. A `null` value passed to `expr()`, `sql()` or `assignments()`
remains a bound SQL null. Use `IS NULL` for a null test.

## Writes

```php
use function Ultra\Sql\{assignments, rows, sql};

$insert = sql(
    <<<'SQL'
    INSERT INTO products (id, price) VALUES {rows}
    ON CONFLICT (id) DO UPDATE SET price = excluded.price
    SQL,
    rows: rows([[1, 1200], [2, 900]]),
);
$db->execute($insert->sql, $insert->params);

$update = sql(
    'UPDATE products SET {changes} WHERE id = {id} RETURNING price',
    changes: assignments(['price' => 1300]),
    id: 1,
);
$price = $db->query($update->sql, $update->params)->await()->fetchOne();
```

Each row must be a non-empty list of the same width. Encode domain values before binding.
Every value must be scalar or null. Skip an empty batch or patch in the caller.

## Composition benchmark

Run [CompositionBench](../../src/Sql/Tests/Benchmark/CompositionBench.php) from the repository root
after [development setup](../development.md#setup).

```sh
bin/phpbench run src/Sql/Tests/Benchmark --report=aggregate
```

The wrapper uses PostgreSQL for environment metadata. The timed subjects only build fragments.
Each iteration warms up with 500 calls, measures 10,000 calls and checks the final SQL and
parameter order outside the timed loop. The page and count case builds both queries per call.
Use the [benchmark comparison procedure](../development.md#benchmarks) for repeated measurements.

Compare the named lookup and search with their heredoc counterparts. The latter use a
benchmark-only closure to collect bindings during PHP interpolation. The search pair shares
the same filter construction. Manual search assembles the entire statement directly.
These comparisons measure the cost of composition and validation together. The heredoc
experiment cannot detect an accidentally interpolated raw value. Keep using named slots
for application templates.

The report reuses a large template with changing values. The distinct-template case changes
the SQL text on every call to expose the cost of handling previously unseen templates.

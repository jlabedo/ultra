<?php

declare(strict_types=1);

namespace Ultra\Sql\Tests\Benchmark;

use Closure;
use PhpBench\Attributes as Bench;
use RuntimeException;
use Ultra\Sql\Columns;
use Ultra\Sql\Fragment;
use Ultra\Sql\Joins;
use Ultra\Sql\Where;

use function Ultra\Sql\any;
use function Ultra\Sql\expr;
use function Ultra\Sql\sql;
use function Ultra\Sql\where;

/** One composition per revolution. Check the last result outside the timed loop. */
#[Bench\Warmup(500)]
#[Bench\Revs(10_000)]
final class CompositionBench
{
    private Fragment $result;
    private Fragment $count;
    private int $id = 0;
    private ?bool $active = true;
    private ?string $search = 'item';
    private string $report;

    #[Bench\AfterMethods('verifyExpression')]
    public function benchDirectExpression(): void
    {
        $this->result = new Fragment('u.tenant_id = ?', [++$this->id]);
    }

    #[Bench\AfterMethods('verifyExpression')]
    public function benchExpression(): void
    {
        $this->result = expr('u.tenant_id = ?', ++$this->id);
    }

    public function verifyExpression(): void
    {
        self::check($this->result, 'u.tenant_id = ?', [$this->id]);
    }

    #[Bench\AfterMethods('verifyStatic')]
    public function benchStatic(): void
    {
        $this->result = sql('SELECT id, name FROM users ORDER BY name, id');
    }

    public function verifyStatic(): void
    {
        self::check($this->result, 'SELECT id, name FROM users ORDER BY name, id', []);
    }

    #[Bench\AfterMethods('verifyLookup')]
    public function benchNamedLookup(): void
    {
        $this->result = sql('SELECT id FROM users WHERE id = {id}', id: ++$this->id);
    }

    /** PHP interpolation experiment. The closure captures the value and returns only a marker. */
    #[Bench\AfterMethods('verifyLookup')]
    public function benchHeredocLookup(): void
    {
        $id = ++$this->id;
        $params = [];
        $bind = self::binder($params);
        $text = <<<SQL
            SELECT id FROM users WHERE id = {$bind($id)}
            SQL;
        $this->result = new Fragment($text, $params);
    }

    public function verifyLookup(): void
    {
        self::check($this->result, 'SELECT id FROM users WHERE id = ?', [$this->id]);
    }

    #[Bench\AfterMethods('verifySearch')]
    public function benchManualSearch(): void
    {
        $conditions = ['(u.tenant_id = ?)'];
        $params = [++$this->id];
        if (null !== $this->active) {
            $conditions[] = '(u.active = ?)';
            $params[] = $this->active;
        }
        if (null !== $this->search) {
            $conditions[] = '(((u.name ILIKE ?) OR (u.email ILIKE ?)))';
            $params[] = "%{$this->search}%";
            $params[] = "%{$this->search}%";
        }
        $params[] = 20;
        $this->result = new Fragment(
            'SELECT u.id, u.name FROM users u WHERE '
            . implode(' AND ', $conditions)
            . ' ORDER BY u.name, u.id LIMIT ?',
            $params,
        );
    }

    #[Bench\AfterMethods('verifySearch')]
    public function benchSearch(): void
    {
        $this->result = sql(
            'SELECT u.id, u.name FROM users u {where} ORDER BY u.name, u.id LIMIT {limit}',
            where: $this->filters(),
            limit: 20,
        );
    }

    #[Bench\AfterMethods('verifySearch')]
    public function benchHeredocSearch(): void
    {
        $where = $this->filters();
        $params = [];
        $bind = self::binder($params);
        $text = <<<SQL
            SELECT u.id, u.name FROM users u {$bind($where)} ORDER BY u.name, u.id LIMIT {$bind(20)}
            SQL;
        $this->result = new Fragment($text, $params);
    }

    private function filters(): Fragment
    {
        return where(
            expr('u.tenant_id = ?', ++$this->id),
            null === $this->active ? null : expr('u.active = ?', $this->active),
            null === $this->search
                ? null
                : any(expr('u.name ILIKE ?', "%{$this->search}%"), expr('u.email ILIKE ?', "%{$this->search}%")),
        );
    }

    /** @param list<scalar|null> $params */
    private static function binder(array &$params): Closure
    {
        return static function (Fragment|string|int|float|bool|null $value) use (&$params): string {
            if ($value instanceof Fragment) {
                array_push($params, ...$value->params);
                return $value->parameterized();
            }
            $params[] = $value;
            return '?';
        };
    }

    public function verifySearch(): void
    {
        self::check(
            $this->result,
            'SELECT u.id, u.name FROM users u WHERE (u.tenant_id = ?) AND (u.active = ?)'
            . ' AND (((u.name ILIKE ?) OR (u.email ILIKE ?))) ORDER BY u.name, u.id LIMIT ?',
            [$this->id, true, '%item%', '%item%', 20],
        );
    }

    #[Bench\AfterMethods('verifyPageAndCount')]
    public function benchPageAndCount(): void
    {
        $columns = new Columns()->add('p.id', 'p.price');
        $joins = new Joins()->define('label', expr('LEFT JOIN labels l ON l.product = p.id AND l.locale = ?', 'fr'));
        $where = new Where()->and('p.tenant = ?', ++$this->id);

        $joins->require('label');
        $where->and('l.title ILIKE ?', '%item%');
        $joins->require('label');
        $columns->add('l.title');

        $source = sql('FROM products p {joins} {where}', joins: $joins, where: $where);
        $this->count = sql('SELECT count(*) {source}', source: $source);
        $this->result = sql(
            'SELECT {columns} {source} ORDER BY {order} LIMIT {n}',
            columns: $columns,
            source: $source,
            order: sql('l.title NULLS LAST, p.id'),
            n: 20,
        );
    }

    public function verifyPageAndCount(): void
    {
        $source =
            'FROM products p LEFT JOIN labels l ON l.product = p.id AND l.locale = ?'
            . ' WHERE (p.tenant = ?) AND (l.title ILIKE ?)';
        $params = ['fr', $this->id, '%item%'];
        self::check($this->count, 'SELECT count(*) ' . $source, $params);
        self::check(
            $this->result,
            'SELECT p.id, p.price, l.title ' . $source . ' ORDER BY l.title NULLS LAST, p.id LIMIT ?',
            [...$params, 20],
        );
    }

    public function prepareReport(): void
    {
        $columns = [];
        for ($i = 1; $i <= 80; ++$i) {
            $columns[] = "sum(t.amount) FILTER (WHERE t.kind = {$i}) AS group_{$i}";
        }
        $this->report = 'SELECT ' . implode(",\n", $columns) . ' FROM tasks t WHERE owner = {id}';
    }

    #[Bench\BeforeMethods('prepareReport')]
    #[Bench\AfterMethods('verifyReport')]
    public function benchRepeatedReport(): void
    {
        $this->result = sql($this->report, id: ++$this->id);
    }

    public function verifyReport(): void
    {
        self::check($this->result, str_replace('{id}', '?', $this->report), [$this->id]);
    }

    #[Bench\AfterMethods('verifyDistinctTemplate')]
    public function benchDistinctTemplate(): void
    {
        $id = ++$this->id;
        $this->result = sql("SELECT id FROM users WHERE id = {id} /* variant {$id} */", id: $id);
    }

    public function verifyDistinctTemplate(): void
    {
        self::check($this->result, "SELECT id FROM users WHERE id = ? /* variant {$this->id} */", [$this->id]);
    }

    /** @param list<scalar|null> $params */
    private static function check(Fragment $fragment, string $sql, array $params): void
    {
        if ($fragment->sql !== $sql || $fragment->params !== $params) {
            throw new RuntimeException("Unexpected SQL or bindings for {$sql}.");
        }
    }
}

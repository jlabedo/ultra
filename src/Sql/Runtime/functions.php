<?php

declare(strict_types=1);

namespace Ultra\Sql;

use InvalidArgumentException;
use Ultra\Sql\Internal\Bindings;
use Ultra\Sql\Internal\Template;

/** Only trusted SQL belongs in the template. Strings in named slots are always bound. */
function sql(string $template, FragmentBuilder|string|int|float|bool|null ...$arguments): Fragment
{
    return Template::compose($template, $arguments, false);
}

function expr(string $expression, string|int|float|bool|null ...$params): Fragment
{
    return Template::compose($expression, $params, true);
}

/** Quote one name. A dot inside the name is literal. */
function identifier(string $name): Fragment
{
    if ('' === $name || str_contains($name, "\0")) {
        throw new InvalidArgumentException('Expected a non-empty SQL identifier without zero bytes.');
    }

    return new Fragment('"' . str_replace('"', '""', $name) . '"');
}

function join(string $separator, ?FragmentBuilder ...$parts): Fragment
{
    $sql = [];
    $params = [];
    foreach ($parts as $part) {
        if (null === $part) {
            continue;
        }
        $fragment = $part->build();
        if ('' !== $fragment->sql) {
            $sql[] = $fragment->parameterized();
            array_push($params, ...$fragment->params);
        }
    }

    return new Fragment(implode(sql($separator)->parameterized(), $sql), $params);
}

function where(?FragmentBuilder ...$conditions): Fragment
{
    $body = namespace\join(') AND (', ...$conditions);

    return '' === $body->sql ? $body : new Fragment('WHERE (' . $body->parameterized() . ')', $body->params);
}

function all(?FragmentBuilder ...$conditions): Fragment
{
    $body = namespace\join(') AND (', ...$conditions);

    return '' === $body->sql ? new Fragment('TRUE') : new Fragment('((' . $body->parameterized() . '))', $body->params);
}

function any(?FragmentBuilder ...$conditions): Fragment
{
    $body = namespace\join(') OR (', ...$conditions);

    return '' === $body->sql
        ? new Fragment('FALSE')
        : new Fragment('((' . $body->parameterized() . '))', $body->params);
}

/** @param list<scalar|null> $values */
function values(array $values): Fragment
{
    $params = Bindings::copy($values);
    return new Fragment(implode(', ', array_fill(0, count($params), '?')), $params);
}

/** @param list<scalar|null> $values */
function in(string|FragmentBuilder $expression, array $values): Fragment
{
    return [] === $values
        ? new Fragment('FALSE')
        : sql(
            '{expression} IN ({values})',
            expression: is_string($expression) ? sql($expression) : $expression,
            values: values($values),
        );
}

/** @param list<scalar|null> $values */
function not_in(string|FragmentBuilder $expression, array $values): Fragment
{
    return [] === $values
        ? new Fragment('TRUE')
        : sql(
            '{expression} NOT IN ({values})',
            expression: is_string($expression) ? sql($expression) : $expression,
            values: values($values),
        );
}

/** @param array<array-key, list<scalar|null>> $rows */
function rows(array $rows): Fragment
{
    $params = [];
    $width = null;
    foreach ($rows as $row) {
        $width ??= count($row);
        if (count($row) !== $width) {
            throw new InvalidArgumentException('All SQL rows must have the same number of columns.');
        }
        array_push($params, ...Bindings::copy($row));
    }
    if (null === $width) {
        throw new InvalidArgumentException('Expected at least one SQL row.');
    }

    $group = '(' . implode(', ', array_fill(0, $width, '?')) . ')';
    return new Fragment(implode(', ', array_fill(0, count($rows), $group)), $params);
}

/** @param array<string, scalar|null> $changes */
function assignments(array $changes): Fragment
{
    if ([] === $changes) {
        throw new InvalidArgumentException('Expected at least one SQL assignment.');
    }

    $parts = [];
    foreach ($changes as $column => $value) {
        $parts[] = identifier($column)->sql . ' = ?';
    }

    return new Fragment(implode(', ', $parts), Bindings::copy(array_values($changes)));
}

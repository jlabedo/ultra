<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests\Sequential;

/**
 * @phpstan-import-type Step from SequentialPostgres
 * @phpstan-import-type Row from SequentialPostgres
 * @phpstan-type Scenario array{list<Row>, list<Step>, mergeWrites?: false}
 */
final class Scenarios
{
    private const array KEY = ['one', 'a'];
    private const array ROW = ['owner' => 'one', 'id' => 'a'];
    private const array EXISTING = self::ROW + ['status' => 'old', 'note' => 'keep', 'units' => 3];

    /** @return iterable<string, Scenario> */
    public static function all(): iterable
    {
        yield from self::pairs();
        yield from self::sequences();
        yield from self::increments();
        yield from self::edges();
    }

    /** @return iterable<string, Scenario> */
    private static function pairs(): iterable
    {
        foreach (['absent' => [], 'present' => [self::EXISTING]] as $state => $initial) {
            foreach (self::writes(['status' => 'A']) as $first => $a) {
                foreach (self::writes(['note' => 'B']) as $second => $b) {
                    $scenario = [$initial, [$a, $b]];
                    if (
                        'present' === $state
                        && 'insert' === $first
                        && in_array($second, ['delete', 'deleteIfPresent'], true)
                    ) {
                        $scenario['mergeWrites'] = false;
                    }
                    yield "$state $first $second" => $scenario;
                }
            }
        }
    }

    /** @param Row $values @return iterable<string, Step> */
    private static function writes(array $values): iterable
    {
        foreach (['insert', 'insertIfAbsent', 'upsert', 'update', 'updateIfPresent'] as $op) {
            yield $op => [$op, self::KEY, $values];
        }
        yield 'delete' => ['delete', self::KEY];
        yield 'deleteIfPresent' => ['deleteIfPresent', self::KEY];
        yield 'clear' => ['reconcile', null, []];
        yield 'retain' => ['reconcile', null, [self::ROW + $values]];
    }

    /** @return iterable<string, Scenario> */
    private static function sequences(): iterable
    {
        $key = self::KEY;
        foreach (['absent' => [], 'present' => [self::EXISTING]] as $state => $initial) {
            yield "$state first defaults win" => [
                $initial,
                [
                    ['insertIfAbsent', $key, ['status' => 'first']],
                    ['insertIfAbsent', $key, ['status' => 'second']],
                ],
            ];
            yield "$state independent updates" => [
                $initial,
                [
                    ['updateIfPresent', $key, ['status' => 'active']],
                    ['update', $key, ['note' => 'Alice']],
                    ['upsert', $key, ['units' => 9]],
                ],
            ];
            yield "$state conditional edits" => [
                $initial,
                [
                    ['insertIfAbsent', $key, ['units' => 1, 'status' => 'new']],
                    ['increment', $key, 3, ['status', 'equals', 'new']],
                    ['update', $key, ['note' => 'changed'], ['units', 'atLeast', 4]],
                    ['increment', $key, -1, ['note', 'equals', 'changed']],
                    ['update', $key, ['status' => 'done']],
                ],
            ];
            yield "$state JSON list" => [
                $initial,
                [
                    ['upsert', $key, ['payload' => ['red', 'blue', 'red', null]]],
                    ['append', $key, ['x', 'y']],
                    ['add', $key, null],
                    ['add', $key, ['x', 'y']],
                    ['add', $key, 'green'],
                    ['remove', $key, 'red'],
                ],
            ];
            yield "$state JSON object" => [
                $initial,
                [
                    ['upsert', $key, ['payload' => ['a.b' => 2, 'n' => 0]]],
                    ['merge', $key, ['n' => 4, 'x' => null]],
                    ['incrementJsonKey', $key, 'a.b', -3],
                ],
            ];
        }
        $other = ['owner' => 'two', 'id' => 'a', 'status' => 'outside'];
        yield 'replace owner collection' => [
            [self::EXISTING, $other],
            [
                ['reconcile', 'one', [['owner' => 'one', 'id' => 'b', 'status' => 'new']]],
                ['reconcile', 'one', [self::ROW + ['note' => 'created']]],
            ],
        ];
        yield 'revisiting an owner removes rows added before another owner was reconciled' => [
            [self::EXISTING, $other],
            [
                ['reconcile', 'one', [self::ROW + ['status' => 'first'], ['owner' => 'one', 'id' => 'temporary']]],
                ['reconcile', 'two', [['owner' => 'two', 'id' => 'a', 'note' => 'second']]],
                ['reconcile', 'one', [self::ROW + ['note' => 'last']]],
            ],
        ];
        yield 'increments and cancellations span only unrelated owner cleanups' => [
            [self::EXISTING, $other],
            [
                ['increment', $key, 2],
                ['insert', ['one', 'b'], ['units' => 1]],
                ['reconcile', 'two', []],
                ['increment', $key, 3],
                ['delete', ['one', 'b']],
                ['insert', ['two', 'a'], ['units' => 7]],
                ['reconcile', 'two', [$other]],
                ['delete', ['two', 'a']],
            ],
        ];
        yield 'an update sharing an earlier shape still follows the insert of its key' => [
            [self::EXISTING],
            [
                ['update', $key, ['status' => 'seen']],
                ['insert', ['one', 'b'], ['status' => 'created']],
                ['upsert', ['two', 'a'], ['units' => 7]],
                ['update', ['one', 'b'], ['status' => 'published']],
            ],
        ];
        yield 'cancel a temporary row and reuse its key while another owner changes' => [
            [$other],
            [
                ['insert', $key, ['units' => 7]],
                ['increment', ['two', 'a'], 2],
                ['update', $key, ['status' => 'temporary'], ['units', 'atLeast', 5]],
                ['delete', $key],
                ['insert', $key, ['note' => 'fresh']],
                ['increment', ['two', 'a'], 3],
            ],
        ];
        yield 'late conflict rolls back other key' => [
            [self::EXISTING],
            [
                ['insert', ['one', 'b'], ['units' => 7]],
                ['insert', $key, ['units' => 8]],
                ['delete', $key],
            ],
            'mergeWrites' => false,
        ];
    }

    /** @return iterable<string, Scenario> */
    private static function increments(): iterable
    {
        $key = self::KEY;
        $other = ['two', 'a'];
        yield 'interleaved increments preserve complete keys and skip missing rows' => [
            [self::EXISTING, ['owner' => 'two', 'id' => 'a', 'units' => 10]],
            [
                ['increment', $key, 2],
                ['increment', $other, -3],
                ['increment', ['one', 'missing'], 4],
                ['increment', $key, 5],
                ['increment', $other, -1],
            ],
        ];
        yield 'condition reads an intermediate total' => [
            [self::EXISTING],
            [
                ['increment', $key, 2],
                ['increment', $key, 4],
                ['update', $key, ['note' => 'seen'], ['units', 'equals', 9]],
                ['increment', $key, -6],
            ],
        ];
        yield 'reconciliation resets the counter between increments' => [
            [self::EXISTING],
            [
                ['increment', $key, 3],
                ['reconcile', 'one', [self::ROW + ['units' => 12]]],
                ['increment', $key, 4],
            ],
        ];
        yield 'increments before deletion and during absence leave the new counter alone' => [
            [self::EXISTING],
            [
                ['increment', $key, 3],
                ['delete', $key],
                ['increment', $key, 5],
                ['insertIfAbsent', $key, ['units' => 10]],
                ['increment', $key, -2],
            ],
        ];
        foreach ([-1, 1] as $sign) {
            yield "valid result despite a wide delta sum ($sign)" => [
                [self::ROW + ['units' => -2 * $sign]],
                [
                    ['increment', $key, 2_147_483_647 * $sign],
                    ['increment', $key, 2 * $sign],
                ],
            ];
            yield "intermediate overflow before a compensating delta ($sign)" => [
                [self::ROW + ['units' => 2_147_483_645 * $sign]],
                [
                    ['increment', $key, 2 * $sign],
                    ['increment', $key, 2 * $sign],
                    ['increment', $key, -4 * $sign],
                ],
                'mergeWrites' => false,
            ];
            yield "final overflow after mixed increments ($sign)" => [
                [self::ROW + ['units' => 2_147_483_646 * $sign]],
                [
                    ['increment', $key, -$sign],
                    ['increment', $key, 4 * $sign],
                ],
            ];
        }
        yield 'a condition needs the overflowing intermediate value' => [
            [self::ROW + ['units' => 2_147_483_647]],
            [
                ['increment', $key, 1],
                ['update', $key, ['note' => 'seen'], ['units', 'atLeast', 0]],
                ['increment', $key, -1],
            ],
        ];
    }

    /** @return iterable<string, Scenario> */
    private static function edges(): iterable
    {
        $key = self::KEY;
        yield 'transient overflow' => [
            [self::ROW + ['units' => 2_147_483_647]],
            [
                ['increment', $key, 1],
                ['increment', $key, -1],
            ],
            'mergeWrites' => false,
        ];
        yield 'large delta with valid result' => [
            [self::ROW + ['units' => -1]],
            [
                ['increment', $key, 2_147_483_648],
            ],
        ];
        yield 'invalid candidate before conflict' => [
            [self::EXISTING],
            [
                ['insertIfAbsent', $key, ['units' => null]],
            ],
        ];
        yield 'condition sees database default' => [
            [],
            [
                ['insert', $key, ['note' => 'created']],
                ['update', $key, ['note' => 'zero'], ['units', 'equals', 0]],
            ],
        ];
        yield 'JSONB predicate before overwrite' => [
            [self::EXISTING + ['payload' => ['a' => 1, 'b' => 2]]],
            [
                ['increment', $key, 4, ['payload', 'equals', ['b' => 2, 'a' => 1.0]]],
                ['update', $key, ['payload' => null]],
            ],
        ];
        yield 'merge preserves SQL null' => [
            [self::EXISTING],
            [
                ['merge', $key, ['x' => 1]],
                ['update', $key, ['note' => 'unchanged'], ['payload', 'equals', null]],
            ],
        ];
        yield 'repeated bindings use the new parameters for every instruction' => [
            [],
            [
                ['upsert', $key, ['units' => 3]],
                ['upsert', $key, ['units' => 7]],
                ['increment', $key, -4],
                ['increment', $key, 2],
                ['append', $key, 'one'],
                ['append', $key, 'two'],
                ['append', $key, null],
            ],
        ];
        yield 'invalid JSON counter before overwrite' => [
            [self::EXISTING + ['payload' => ['count' => '1']]],
            [
                ['incrementJsonKey', $key, 'count', 1],
                ['update', $key, ['payload' => null]],
            ],
            'mergeWrites' => false,
        ];
        yield 'insert defaults then increment the new or existing row' => [
            [self::EXISTING],
            [
                ['insertIfAbsent', $key, ['units' => 100]],
                ['increment', $key, 3],
                ['insertIfAbsent', ['one', 'b'], ['units' => 100]],
                ['increment', ['one', 'b'], 3],
            ],
        ];
        yield 'an append after insertIfAbsent sees the stored list or implicit SQL null' => [
            [self::EXISTING + ['payload' => ['stored']]],
            [
                ['insertIfAbsent', $key, []],
                ['append', $key, 'new'],
                ['insertIfAbsent', ['one', 'b'], []],
                ['append', ['one', 'b'], 'new'],
                ['append', ['one', 'b'], null],
                ['update', ['one', 'b'], ['note' => 'matched'], ['payload', 'equals', ['new', null]]],
            ],
        ];
        yield 'a condition reads the merged JSON document before its replacement' => [
            [],
            [
                ['insertIfAbsent', $key, ['payload' => ['count' => 1]]],
                ['merge', $key, ['last' => 'a']],
                ['incrementJsonKey', $key, 'count', 2],
                ['merge', $key, ['last' => 'b']],
                ['increment', $key, 1, ['payload', 'equals', ['last' => 'b', 'count' => 3]]],
                ['update', $key, ['payload' => null]],
            ],
        ];
        yield 'JSON counter reduced before an assignment to another column' => [
            [self::EXISTING + ['payload' => ['count' => 1]]],
            [
                ['incrementJsonKey', $key, 'count', 2],
                ['incrementJsonKey', $key, 'count', 3],
                ['update', $key, ['status' => 'ready']],
            ],
        ];
        yield 'JSON object and list differ' => [
            [self::EXISTING + ['payload' => [[], (object) []]]],
            [
                ['remove', $key, []],
                ['add', $key, (object) []],
            ],
        ];
        yield 'JSON counter beyond int32' => [
            [self::EXISTING + ['payload' => ['count' => 2_147_483_647]]],
            [
                ['incrementJsonKey', $key, 'count', 1],
            ],
        ];
        yield 'JSON list preserves an adjacent integer beyond float precision' => [
            [self::EXISTING + ['payload' => [9_007_199_254_740_993]]],
            [
                ['add',    $key, 9_007_199_254_740_992.0],
                ['remove', $key, 9_007_199_254_740_992.0],
            ],
        ];
        yield 'decimal JSON counter' => [
            [self::EXISTING + ['payload' => ['count' => 1.0]]],
            [
                ['incrementJsonKey', $key, 'count', 1],
            ],
        ];
    }
}

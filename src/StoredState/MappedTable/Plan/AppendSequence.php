<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

/**
 * @internal Keep all leaves at the same depth so even PHP's recursive destruction uses logarithmic stack space.
 * @template T
 */
final readonly class AppendSequence
{
    public const int BLOCK_SIZE = 64;

    /** @param list<T>|list<self<T>> $items Elements at height zero, child nodes otherwise. */
    private function __construct(
        private array $items,
        private int $height = 0,
    ) {}

    /**
     * @template V
     * @param list<V> $list An existing list can stay in a single leaf, regardless of size.
     * @return self<V>
     */
    public static function fromList(array $list): self
    {
        return new self($list);
    }

    /**
     * Join two sequences, treating any other value (including an array) as one element.
     * @template V
     * @param self<V>|V $earlier
     * @param self<V>|V $later
     * @return self<V>
     */
    public static function join(mixed $earlier, mixed $later): self
    {
        $left = $earlier instanceof self ? $earlier : new self([$earlier]);
        $right = $later instanceof self ? $later : new self([$later]);

        if ($left->height === $right->height) {
            if ((count($left->items) + count($right->items)) <= self::BLOCK_SIZE) {
                return new self([...$left->items, ...$right->items], $left->height);
            }
            return new self([$left, $right], $left->height + 1);
        }

        // Copy only the edge of the taller tree. A split returns two children to its parent.
        $append = $left->height > $right->height;
        $taller = $append ? $left : $right;
        /** @var list<self<V>> $children */
        $children = $taller->items;
        $edge = $append ? count($children) - 1 : 0;
        $joined = $append ? self::join($children[$edge], $right) : self::join($left, $children[$edge]);
        if ($joined->height < $taller->height) {
            $children[$edge] = $joined;
        } else {
            array_splice($children, $edge, 1, $joined->items);
        }
        if (count($children) <= self::BLOCK_SIZE) {
            return new self($children, $taller->height);
        }

        $tail = array_splice($children, intdiv(self::BLOCK_SIZE, 2));
        return new self([new self($children, $taller->height), new self($tail, $taller->height)], $taller->height + 1);
    }

    /**
     * @param list<T> $list
     * @return list<T>
     */
    public function appendTo(array $list = []): array
    {
        $this->collect($list);
        return $list;
    }

    /** @param list<T> $list */
    private function collect(array &$list): void
    {
        if (0 === $this->height) {
            /** @var T $item */
            foreach ($this->items as $item) {
                $list[] = $item;
            }
            return;
        }
        /** @var self<T> $child */
        foreach ($this->items as $child) {
            $child->collect($list);
        }
    }
}

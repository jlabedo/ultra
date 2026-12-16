<?php

declare(strict_types=1);

namespace Ultra\EventStore;

/** A journal prefix. An absent xmax includes every transaction through the given sequence. */
final readonly class TransactionSnapshot implements \JsonSerializable
{
    /** @var list<int> */
    public array $inProgress;

    /** @param array<array-key, mixed> $inProgress */
    public function __construct(
        public int $through,
        public ?int $xmax = null,
        array $inProgress = [],
        public ?int $own = null,
    ) {
        if (
            $through < 1
            || null !== $xmax && $xmax < 1
            || null === $xmax && null !== $own
            || !array_is_list($inProgress)
            || null !== $own && $own < 1
        ) {
            throw new \InvalidArgumentException('Invalid transaction snapshot.');
        }
        $ids = [];
        foreach ($inProgress as $xid) {
            if (null === $xmax || !is_int($xid) || $xid < 1 || $xid >= $xmax) {
                throw new \InvalidArgumentException('Invalid in-progress transaction.');
            }
            $ids[] = $xid;
        }
        $this->inProgress = $ids;
    }

    /** @return array{through: int, xmax?: int, inProgress?: list<int>, own?: ?int} */
    public function jsonSerialize(): array
    {
        if (null === $this->xmax) {
            return ['through' => $this->through];
        }
        return [
            'through' => $this->through,
            'xmax' => $this->xmax,
            'inProgress' => $this->inProgress,
            'own' => $this->own,
        ];
    }

    public static function restore(mixed $value): self
    {
        if (!$value instanceof \stdClass || !is_int($value->through ?? null)) {
            throw new \InvalidArgumentException('Invalid persisted snapshot.');
        }
        if (1 === count((array) $value)) {
            return new self($value->through);
        }
        if (
            4 !== count((array) $value)
            || !is_int($value->xmax ?? null)
            || !is_array($value->inProgress ?? null)
            || !array_key_exists('own', (array) $value)
            || null !== $value->own && !is_int($value->own)
        ) {
            throw new \InvalidArgumentException('Invalid persisted transaction snapshot.');
        }
        return new self($value->through, $value->xmax, $value->inProgress, $value->own);
    }

    public function visible(int $xid): bool
    {
        return (
            null === $this->xmax
            || $this->own === $xid
            || $xid < $this->xmax
            && !in_array($xid, $this->inProgress, true)
        );
    }

    public function covers(self $other): bool
    {
        if ($this->through < $other->through) {
            return false;
        }
        if (null === $this->xmax) {
            return true;
        }
        if (
            null === $other->xmax
            || $this->xmax < $other->xmax
            || null !== $other->own && !$this->visible($other->own)
        ) {
            return false;
        }
        foreach ($this->inProgress as $xid) {
            if ($other->visible($xid) && $this->own !== $xid) {
                return false;
            }
        }
        return true;
    }
}

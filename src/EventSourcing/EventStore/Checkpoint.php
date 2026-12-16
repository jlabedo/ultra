<?php

declare(strict_types=1);

namespace Ultra\EventStore;

final readonly class Checkpoint
{
    /** @var list<TransactionSnapshot> */
    public array $snapshots;

    public function __construct(TransactionSnapshot ...$snapshots)
    {
        $prefixes = [];
        foreach ($snapshots as $candidate) {
            if (array_any($prefixes, static fn(TransactionSnapshot $s): bool => $s->covers($candidate))) {
                continue;
            }
            $prefixes = array_filter($prefixes, static fn(TransactionSnapshot $s): bool => !$candidate->covers($s));
            $prefixes[] = $candidate;
        }
        $this->snapshots = array_values($prefixes);
    }

    public static function beginning(): self
    {
        return new self();
    }

    public static function at(Sequence $sequence): self
    {
        return 0 === $sequence->value ? self::beginning() : new self(new TransactionSnapshot($sequence->value));
    }

    public function serialize(): string
    {
        return json_encode(['snapshots' => $this->snapshots], JSON_THROW_ON_ERROR);
    }

    public static function deserialize(string $serialized): self
    {
        $data = json_decode($serialized, false, 512, JSON_THROW_ON_ERROR);
        if (!$data instanceof \stdClass || 1 !== count((array) $data) || !is_array($data->snapshots ?? null)) {
            throw new \InvalidArgumentException('Invalid checkpoint payload.');
        }
        return new self(...array_map(TransactionSnapshot::restore(...), $data->snapshots));
    }

    public function contains(Sequence $sequence, ?int $xid = null): bool
    {
        if (0 === $sequence->value) {
            return true;
        }
        $requiresTransaction = false;
        foreach ($this->snapshots as $snapshot) {
            if ($sequence->value > $snapshot->through) {
                continue;
            }
            if (null === $snapshot->xmax || null !== $xid && $snapshot->visible($xid)) {
                return true;
            }
            $requiresTransaction = true;
        }
        if ($requiresTransaction && null === $xid) {
            throw new \LogicException('Snapshot membership requires the event transaction ID.');
        }
        return false;
    }

    /** A partial page of late commits can end before the previous prefix. */
    public function merge(self $other): self
    {
        return new self(...$this->snapshots, ...$other->snapshots);
    }

    public function covers(self $other): bool
    {
        return array_all($other->snapshots, fn(TransactionSnapshot $candidate): bool => array_any(
            $this->snapshots,
            static fn(TransactionSnapshot $s): bool => $s->covers($candidate),
        ));
    }

    /** Restrict a bounded replay to the portion already returned. */
    public function through(int $end): self
    {
        if (0 === $end) {
            return self::beginning();
        }
        return new self(...array_map(
            static fn(TransactionSnapshot $s): TransactionSnapshot => new TransactionSnapshot(
                min($end, $s->through),
                $s->xmax,
                $s->inProgress,
                $s->own,
            ),
            $this->snapshots,
        ));
    }
}

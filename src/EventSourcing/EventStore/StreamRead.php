<?php

declare(strict_types=1);

namespace Ultra\EventStore;

/** One independent catch-up read, starting after the supplied checkpoint. */
final readonly class StreamRead
{
    public function __construct(
        public StreamQuery $query,
        public ?Checkpoint $from = null,
    ) {}

    /** @internal Share the default page budget across active reads, with at least one event per stream. */
    public static function pageSize(int $count, ?int $batchSize, int $defaultBatchSize): int
    {
        if (null !== $batchSize && $batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }
        return $batchSize ?? max(1, intdiv($defaultBatchSize, max(1, $count)));
    }
}

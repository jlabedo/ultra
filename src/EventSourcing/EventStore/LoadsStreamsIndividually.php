<?php

declare(strict_types=1);

namespace Ultra\EventStore;

/** Default implementation for stores without a native multi-stream query. */
trait LoadsStreamsIndividually
{
    abstract public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult;

    /** @param array<array-key, StreamRead> $reads
     * @return array<array-key, LoadResult>
     */
    public function loadMany(array $reads, ?int $batchSize = null): array
    {
        $limit = StreamRead::pageSize(count($reads), $batchSize);
        return array_map(fn(StreamRead $read): LoadResult => $this->load(
            $read->query,
            $read->from,
            batchSize: $limit,
        ), $reads);
    }
}

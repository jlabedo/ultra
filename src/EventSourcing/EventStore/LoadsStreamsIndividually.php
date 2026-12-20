<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;

/** Default implementation for stores without a native multi-stream query. */
trait LoadsStreamsIndividually
{
    /** @return Future<LoadResult> */
    abstract public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future;

    /**
     * @template K of array-key
     * @param array<K, StreamRead> $reads
     * @return Future<array<K, LoadResult>>
     */
    public function loadMany(array $reads, ?int $batchSize = null): Future
    {
        $limit = StreamRead::pageSize(count($reads), $batchSize);
        return Futures::all(array_map(fn(StreamRead $read): Future => $this->load(
            $read->query,
            $read->from,
            batchSize: $limit,
        ), $reads));
    }
}

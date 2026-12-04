<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

/** @internal Maps Event::metadata to the PostgreSQL event columns. */
final class EventMetadataColumns
{
    private const array IDS = ['message_id', 'correlation_id', 'causation_id'];

    /**
     * @param array<array-key, mixed> $metadata
     * @return list<string|null> UUIDs in insert order, followed by the remaining JSON metadata.
     */
    public static function encode(array $metadata): array
    {
        $columns = [];
        foreach (self::IDS as $key) {
            $id = $metadata[$key] ?? null;
            if (null !== $id && !is_string($id)) {
                throw new \InvalidArgumentException(sprintf('Event metadata "%s" must be a UUID string.', $key));
            }
            $columns[] = $id;
            if (null !== $id) {
                unset($metadata[$key]);
            }
        }
        $columns[] = [] === $metadata ? null : json_encode($metadata, JSON_THROW_ON_ERROR);

        return $columns;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<array-key, mixed>
     */
    public static function decode(array $row): array
    {
        /** @var array<array-key, mixed> $metadata */
        $metadata = null === $row['metadata']
            ? []
            : json_decode((string) $row['metadata'], true, 512, JSON_THROW_ON_ERROR);
        foreach (self::IDS as $key) {
            if (null === $row[$key]) {
                continue;
            }
            $metadata[$key] = $row[$key];
        }

        return $metadata;
    }
}

<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;

/**
 * @phpstan-import-type StoredRecord from PersonalDataStorage
 * @phpstan-import-type Erasures from PersonalDataStorage
 */
final readonly class InMemoryPersonalDataStorage implements PersonalDataStorage
{
    /** @var InMemoryArray<array<string, StoredRecord|null>> */
    private InMemoryArray $records;

    /** @var InMemoryArray<Erasures> */
    private InMemoryArray $erased;

    public function __construct(InMemoryStorage $storage = new InMemoryStorage())
    {
        /** @var array<string, StoredRecord|null> $records */
        $records = [];
        /** @var Erasures $erased */
        $erased = [];
        $this->records = $storage->array(self::class . '.records', $records);
        $this->erased = $storage->array(self::class . '.erased', $erased);
    }

    public function load(array $ids): array
    {
        $records = [];
        foreach ($ids as $id) {
            if (!array_key_exists($id, $this->records->values)) {
                continue;
            }

            $records[$id] = $this->records->values[$id];
        }

        return $records;
    }

    public function apply(#[\SensitiveParameter] array $records, array $erasures): void
    {
        foreach ($records as $id => $record) {
            if (null !== $record && self::erased($this->erased->values, $record)) {
                throw new SubjectErased('Cannot record personal data after erasure.');
            }
            if (array_key_exists($id, $this->records->values)) {
                throw new \LogicException('Personal data reference already exists.');
            }
        }
        $this->records->values += $records;
        if ([] === $erasures) {
            return;
        }
        foreach ($erasures as $key => $categories) {
            $closed = $categories + ($this->erased->values[$key] ?? []);
            $this->erased->values[$key] = isset($closed['*']) ? ['*' => true] : $closed;
        }
        foreach ($this->records->values as $id => $record) {
            if (null === $record || !self::erased($erasures, $record)) {
                continue;
            }
            $this->records->values[$id] = null;
        }
    }

    /**
     * @param Erasures $erasures
     * @param StoredRecord $record
     */
    private static function erased(array $erasures, array $record): bool
    {
        $closed = $erasures[$record['subject']] ?? [];

        return isset($closed['*']) || isset($closed[$record['category']]);
    }
}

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

    /** @param list<CopyTable> $copies */
    public function __construct(
        private InMemoryStorage $storage = new InMemoryStorage(),
        private array $copies = [],
    ) {
        /** @var array<string, StoredRecord|null> $records */
        $records = [];
        /** @var Erasures $erased */
        $erased = [];
        $this->records = $storage->array(self::class . '.records', $records);
        $this->erased = $storage->array(self::class . '.erased', $erased);
    }

    public function load(array $ids, bool $forCopy = false): array
    {
        if ($forCopy && ([] === $this->copies || !$this->storage->transactions()->isActive())) {
            throw new \LogicException('Copying personal data requires declared copies and an active transaction.');
        }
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
        if ([] !== $this->copies && [] !== $erasures && !$this->storage->transactions()->isActive()) {
            throw new \LogicException('Erase copies inside the application transaction.');
        }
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
        $ids = [];
        foreach ($this->records->values as $id => $record) {
            if (null === $record || !self::erased($erasures, $record)) {
                continue;
            }
            $this->records->values[$id] = null;
            if ([] !== $this->copies) {
                $ids[$id] = true;
            }
        }
        if ([] === $ids) {
            return;
        }
        foreach ($this->copies as $copy) {
            /** @var InMemoryArray<array<array-key, array<string, mixed>>> $rows */
            $rows = $this->storage->array($copy->table, []);
            $clear = array_fill_keys($copy->clear, null);
            foreach ($rows->values as $key => $row) {
                foreach ($copy->references as $column) {
                    if (!array_key_exists($column, $row)) {
                        throw new \LogicException("Missing copy reference {$copy->table}.{$column}.");
                    }
                    if (!isset($ids[$row[$column] ?? ''])) {
                        continue;
                    }
                    if ([] === $clear) {
                        unset($rows->values[$key]);
                    } else {
                        $rows->values[$key] = array_replace($row, $clear);
                    }
                    break;
                }
            }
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

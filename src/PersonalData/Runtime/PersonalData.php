<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

use Ultra\UnitOfWork\UnitOfWorkParticipant;

/**
 * @phpstan-import-type Record from PersonalDataStorage
 * @phpstan-import-type Erasures from PersonalDataStorage
 */
final class PersonalData implements UnitOfWorkParticipant
{
    /** @var array<string, Record> */
    private array $records = [];

    /** @var Erasures */
    private array $erasures = [];

    public function __construct(
        private readonly PersonalDataStorage $storage,
    ) {}

    /** @param array<array-key, mixed> $value JSON document captured now, before flush. */
    public function record(Subject $subject, string $category, #[\SensitiveParameter] array $value): Reference
    {
        self::validateCategory($category);
        $key = $subject->key();
        if ($this->erased($key, $category)) {
            throw new SubjectErased('Cannot record personal data after erasure.');
        }
        $reference = new Reference('p_' . bin2hex(random_bytes(16)));
        $this->records[$reference->id] = [
            'subject' => $key,
            'category' => $category,
            'value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ];

        return $reference;
    }

    public function erase(Subject $subject, ?string $category = null): void
    {
        if (null !== $category) {
            self::validateCategory($category);
        }
        $this->erasures[$subject->key()][$category ?? '*'] = true;
    }

    private static function validateCategory(string $category): void
    {
        if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]*$/D', $category)) {
            throw new \InvalidArgumentException('Invalid personal data category.');
        }
    }

    private function erased(string $key, string $category): bool
    {
        return isset($this->erasures[$key]['*']) || isset($this->erasures[$key][$category]);
    }

    /** @return array<array-key, mixed>|null */
    public function resolve(Reference $reference): ?array
    {
        return $this->resolveMany([$reference])[0];
    }

    /**
     * @template K of array-key
     * @param array<K, Reference> $references
     * @return array<K, array<array-key, mixed>|null>
     */
    public function resolveMany(array $references): array
    {
        $ids = array_column($references, 'id');
        $missing = array_diff_key(array_fill_keys($ids, true), $this->records);
        $loaded = [] === $missing ? [] : $this->storage->load(array_keys($missing));
        $values = [];
        $result = [];
        foreach ($references as $key => $reference) {
            $id = $reference->id;
            if (!array_key_exists($id, $values)) {
                if (!isset($this->records[$id]) && !array_key_exists($id, $loaded)) {
                    throw new \UnexpectedValueException('Unknown personal data reference.');
                }
                $values[$id] = $this->decode($this->records[$id] ?? $loaded[$id]);
            }
            $result[$key] = $values[$id];
        }

        return $result;
    }

    /**
     * @param Record|null $record
     * @return array<array-key, mixed>|null
     */
    private function decode(#[\SensitiveParameter] ?array $record): ?array
    {
        if (null === $record || $this->erased($record['subject'], $record['category'])) {
            return null;
        }
        $value = json_decode($record['value'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new \UnexpectedValueException('Invalid personal data document.');
        }

        return $value;
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->records || [] !== $this->erasures;
    }

    public function flush(): void
    {
        if (!$this->hasPendingChanges()) {
            return;
        }

        // Preserve the reference without sending a discarded value to storage.
        $records = [] === $this->erasures
            ? $this->records
            : array_map(fn(array $record): ?array => $this->erased($record['subject'], $record['category'])
                ? null
                : $record, $this->records);
        $this->storage->apply($records, $this->erasures);
        $this->clear();
    }

    public function clear(): void
    {
        $this->records = [];
        $this->erasures = [];
    }
}

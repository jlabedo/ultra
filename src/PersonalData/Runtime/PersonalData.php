<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

use Ultra\Mapper\UltraNormalizer;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

/**
 * @phpstan-import-type StoredRecord from PersonalDataStorage
 * @phpstan-import-type Erasures from PersonalDataStorage
 */
final class PersonalData implements UnitOfWorkParticipant
{
    /** @var array<string, StoredRecord> */
    private array $records = [];

    /** @var Erasures */
    private array $erasures = [];

    /** @var array<class-string, string> */
    private array $aliases = [];

    /** @param array<array-key, class-string> $types Stable storage alias to exact Mapper type. */
    public function __construct(
        private readonly PersonalDataStorage $storage,
        private readonly ?UltraNormalizer $mapper = null,
        private readonly array $types = [],
    ) {
        foreach ($types as $alias => $class) {
            if (null === $mapper || !is_string($alias) || isset($this->aliases[$class])) {
                throw new \InvalidArgumentException(
                    'Mapped personal data needs a Mapper and one named alias per class.',
                );
            }
            self::validateName($alias);
            $this->aliases[$class] = $alias;
        }
    }

    /**
     * @template T of array|object
     * @param T $value Snapshot captured now, before flush.
     * @return Reference<T>
     */
    public function record(Subject $subject, string $category, #[\SensitiveParameter] array|object $value): Reference
    {
        /** @var Reference<T> $reference */
        $reference = Reference::generate();
        $this->buffer($reference, $subject, $category, $value);

        return $reference;
    }

    public function apply(Record|Erase $effect): void
    {
        if ($effect instanceof Erase) {
            $this->erase($effect->subject, $effect->category);
            return;
        }

        $this->buffer($effect->reference, $effect->subject, $effect->category, $effect->takeValue());
    }

    /** @param array<array-key, mixed>|object $value */
    private function buffer(
        Reference $reference,
        Subject $subject,
        string $category,
        #[\SensitiveParameter]
        array|object $value,
    ): void {
        self::validateName($category);
        $key = $subject->key();
        if ($this->erased($key, $category)) {
            throw new SubjectErased('Cannot record personal data after erasure.');
        }
        $type = null;
        if (is_object($value)) {
            if (null === $this->mapper || !isset($this->aliases[$value::class])) {
                throw new \InvalidArgumentException(
                    'Configure Mapper and a personal data alias for ' . $value::class . '.',
                );
            }
            $type = $this->aliases[$value::class];
            $value = $this->mapper->toScalar($value);
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        // Ignore escaped backslashes so a literal "\u0000" stays valid in keys and values.
        if (str_contains(str_replace('\\\\', '', $json), '\u0000')) {
            throw new \InvalidArgumentException('Personal data keys and strings cannot contain NUL.');
        }
        $this->records[$reference->id] = [
            'subject' => $key,
            'category' => $category,
            'type' => $type,
            'value' => $json,
        ];
    }

    public function erase(Subject $subject, ?string $category = null): void
    {
        if (null !== $category) {
            self::validateName($category);
        }
        $this->erasures[$subject->key()][$category ?? '*'] = true;
    }

    private static function validateName(string $name): void
    {
        if (1 !== preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]*$/D', $name)) {
            throw new \InvalidArgumentException('Invalid personal data category or type alias.');
        }
    }

    private function erased(string $key, string $category): bool
    {
        return isset($this->erasures[$key]['*']) || isset($this->erasures[$key][$category]);
    }

    /**
     * @template T of array|object
     * @param Reference<T> $reference
     * @return T|null
     */
    public function resolve(Reference $reference): array|object|null
    {
        return $this->resolveMany([$reference])[0];
    }

    /**
     * @template K of array-key
     * @template T of array|object
     * @param array<K, Reference<T>> $references
     * @return array<K, T|null>
     */
    public function resolveMany(array $references): array
    {
        return $this->resolveBatch($references, forCopy: false);
    }

    /**
     * @template T of array|object
     * @param Reference<T> $reference
     * @return T|null
     */
    public function resolveForCopy(Reference $reference): array|object|null
    {
        return $this->resolveManyForCopy([$reference])[0];
    }

    /**
     * Write the copies in the same transaction, before releasing the source locks.
     * @template K of array-key
     * @template T of array|object
     * @param array<K, Reference<T>> $references
     * @return array<K, T|null>
     */
    public function resolveManyForCopy(array $references): array
    {
        return $this->resolveBatch($references, forCopy: true);
    }

    /**
     * @template K of array-key
     * @template T of array|object
     * @param array<K, Reference<T>> $references
     * @return array<K, T|null>
     */
    private function resolveBatch(array $references, bool $forCopy): array
    {
        $ids = array_fill_keys(array_column($references, 'id'), true);
        $missing = [] === $this->records ? $ids : array_diff_key($ids, $this->records);
        if ($forCopy && count($ids) !== count($missing)) {
            throw new \LogicException('Flush new personal data before copying it.');
        }
        $loaded = [] === $missing ? [] : $this->storage->load(array_keys($missing), $forCopy);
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

        /** @var array<K, T|null> $result */
        return $result;
    }

    /**
     * @param StoredRecord|null $record
     * @return array<array-key, mixed>|object|null
     */
    private function decode(#[\SensitiveParameter] ?array $record): array|object|null
    {
        if (null === $record || $this->erased($record['subject'], $record['category'])) {
            return null;
        }
        /** @var array<array-key, mixed>|scalar|null $value */
        $value = json_decode($record['value'], true, flags: JSON_THROW_ON_ERROR);
        if (null !== $record['type']) {
            if (null === $this->mapper || !isset($this->types[$record['type']])) {
                throw new \UnexpectedValueException('Unknown personal data type or missing Mapper.');
            }

            return $this->mapper->fromScalar($value, $this->types[$record['type']]);
        }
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

<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

/**
 * @phpstan-type StoredRecord array{subject: string, category: string, type: ?string, value: string}
 * @phpstan-type Erasures array<string, array<string, true>>
 */
interface PersonalDataStorage
{
    /**
     * Omit unknown IDs. Only confirmed erasure returns null.
     * @param list<string> $ids
     * @return array<string, StoredRecord|null>
     */
    public function load(array $ids): array;

    /**
     * Apply in the caller's transaction. Serialize competing changes per subject.
     * @param array<string, StoredRecord|null> $records Indexed by reference ID. Null creates an already erased reference.
     * @param Erasures $erasures Categories by subject key. '*' covers every category.
     * @throws SubjectErased
     */
    public function apply(array $records, array $erasures): void;
}

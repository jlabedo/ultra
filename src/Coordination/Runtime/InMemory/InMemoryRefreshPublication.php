<?php

declare(strict_types=1);

namespace Ultra\Coordination\InMemory;

use Ultra\Coordination\Refresh\RefreshPublication;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;

/** Publication revisions for an in-process refresh worker. */
final class InMemoryRefreshPublication implements RefreshPublication
{
    /** @var InMemoryArray<array{revisions: array<array-key, int>, publishing: bool}> */
    private readonly InMemoryArray $state;

    public function __construct(?InMemoryStorage $storage = null)
    {
        /** @var array{revisions: array<array-key, int>, publishing: bool} $values */
        $values = ['revisions' => [], 'publishing' => false];
        $this->state = $storage?->array(self::class, $values) ?? new InMemoryArray($values);
    }

    public function revision(string $channel): int
    {
        if ($this->state->values['publishing']) {
            throw new \LogicException('Refresh publication owns its transaction.');
        }

        return $this->state->values['revisions'][$channel] ?? 0;
    }

    public function publish(string $channel, int $revision, \Closure $write): bool
    {
        if ($revision !== $this->revision($channel)) {
            return false;
        }

        $this->state->values['publishing'] = true;
        try {
            $write();
            $this->state->values['revisions'][$channel] = $revision + 1;
        } finally {
            $this->state->values['publishing'] = false;
        }

        return true;
    }
}

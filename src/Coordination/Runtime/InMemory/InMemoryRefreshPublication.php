<?php

declare(strict_types=1);

namespace Ultra\Coordination\InMemory;

use Ultra\Coordination\Refresh\RefreshPublication;

/** Publication revisions for an in-process refresh worker. */
final class InMemoryRefreshPublication implements RefreshPublication
{
    /** @var array<array-key, int> */
    private array $revisions = [];
    private bool $publishing = false;

    /** @return \Closure(): void */
    public function snapshot(): \Closure
    {
        $revisions = $this->revisions;

        return function () use ($revisions): void {
            $this->revisions = $revisions;
        };
    }

    public function revision(string $channel): int
    {
        if ($this->publishing) {
            throw new \LogicException('Refresh publication owns its transaction.');
        }

        return $this->revisions[$channel] ?? 0;
    }

    public function publish(string $channel, int $revision, \Closure $write): bool
    {
        if ($revision !== $this->revision($channel)) {
            return false;
        }

        $this->publishing = true;
        try {
            $write();
            $this->revisions[$channel] = $revision + 1;
        } finally {
            $this->publishing = false;
        }

        return true;
    }
}

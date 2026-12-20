<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\ProceedResult;
use Ultra\Postgres\Session;

/** @internal Inside the unit of work, outside state injection and the handler. */
final class SynchronizeSession
{
    private bool $active = false;

    public function __construct(
        private readonly Session $session,
    ) {}

    /** @param callable(): ProceedResult $proceed */
    #[Around(priority: -900)]
    public function around(callable $proceed): ProceedResult
    {
        if ($this->active) {
            return $proceed();
        }

        $this->active = true;
        try {
            $result = $proceed();
        } catch (\Throwable $failure) {
            try {
                $this->session->synchronize();
            } catch (\Throwable) {
                // Preserve the handler failure when draining also fails.
                throw $failure;
            }
            throw $failure;
        } finally {
            $this->active = false;
        }
        $this->session->synchronize();
        return $result;
    }
}

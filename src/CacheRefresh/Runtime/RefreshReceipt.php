<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class RefreshReceipt
{
    private function __construct(
        private string $encodedReceipt,
    ) {}

    /** @internal Issued by RefreshTracking. */
    public static function issue(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }

    public static function fromString(string $encodedReceipt): self
    {
        if (1 !== preg_match('/\A[0-9a-f]{32}\z/', $encodedReceipt)) {
            throw new \InvalidArgumentException('Invalid refresh receipt.');
        }

        return new self($encodedReceipt);
    }

    public function toString(): string
    {
        return $this->encodedReceipt;
    }
}

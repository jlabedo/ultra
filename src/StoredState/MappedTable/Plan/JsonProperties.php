<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\Increment;

/** @internal Group small JSONB patches eagerly. A large object shares its completed blocks until it is read. */
final readonly class JsonProperties
{
    /**
     * @param array<array-key, mixed> $latest
     * @param AppendSequence<array<array-key, mixed>>|null $earlier
     */
    public function __construct(
        private array $latest,
        private ?AppendSequence $earlier = null,
    ) {}

    public static function fromValue(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }
        if ($value instanceof \stdClass || is_array($value) && !array_is_list($value)) {
            return new self((array) $value);
        }
        return null;
    }

    /** Fold a counter only when an earlier patch supplies an exact integer. */
    public function increment(string $key, int $delta): ?self
    {
        $value = array_key_exists($key, $this->latest) ? $this->latest[$key] : $this->values()[$key] ?? null;
        $sum = is_int($value) ? Increment::combine($value, $delta) : null;
        return null === $sum ? null : $this->merge(new self([$key => $sum]));
    }

    public function merge(self $next): self
    {
        if (null === $next->earlier && count($this->latest) < AppendSequence::BLOCK_SIZE) {
            return new self(array_replace($this->latest, $next->latest), $this->earlier);
        }

        $blocks = null === $this->earlier
            ? AppendSequence::fromList([$this->latest])
            : AppendSequence::join($this->earlier, $this->latest);
        if (null !== $next->earlier) {
            $blocks = AppendSequence::join($blocks, $next->earlier);
        }
        return new self($next->latest, $blocks);
    }

    /** @return array<array-key, mixed> */
    public function values(): array
    {
        if (null === $this->earlier) {
            return $this->latest;
        }
        $blocks = $this->earlier->appendTo();
        $blocks[] = $this->latest;
        return array_replace(...$blocks);
    }
}

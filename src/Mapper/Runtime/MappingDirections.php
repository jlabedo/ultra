<?php

declare(strict_types=1);

namespace Ultra\Mapper;

use Ultra\Mapper\Attribute\Mappable;

/** @internal */
final class MappingDirections
{
    /** @var array<string, MappingDirection> */
    private array $directions = [];

    /** @param array<class-string, MappingDirection|string> $directions */
    public function __construct(array $directions = [])
    {
        foreach ($directions as $type => $direction) {
            $key = strtolower(ltrim($type, '\\'));
            $resolved = $direction instanceof MappingDirection ? $direction : MappingDirection::from($direction);
            if (isset($this->directions[$key]) && $this->directions[$key] !== $resolved) {
                throw new \InvalidArgumentException(sprintf('Conflicting mapping directions for "%s".', $type));
            }
            $this->directions[$key] = $resolved;
        }
    }

    /** @param class-string $type */
    public function forType(string $type): MappingDirection
    {
        $key = strtolower(ltrim($type, '\\'));
        if (isset($this->directions[$key])) {
            return $this->directions[$key];
        }
        if (!class_exists($type) && !interface_exists($type)) {
            return MappingDirection::Both;
        }

        $attribute = new \ReflectionClass($type)->getAttributes(Mappable::class)[0] ?? null;

        return $this->directions[$key] = $attribute?->newInstance()->direction ?? MappingDirection::Both;
    }
}

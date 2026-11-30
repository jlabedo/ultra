<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Ultra\Mapper\MappingDirection;

readonly class CodeGeneratorContext
{
    /** @param array<array-key, array<array-key, mixed>> $attributes */
    public function __construct(
        public bool $isRoot,
        public bool $inline,
        public bool $typeCheck,
        private array $attributes = [],
        public MappingDirection $direction = MappingDirection::Both,
        public ?string $path = null,
    ) {}

    public static function new(
        bool $inline = true,
        bool $typeCheck = true,
        MappingDirection $direction = MappingDirection::Both,
        ?string $path = null,
    ): self {
        return new self(isRoot: true, inline: $inline, typeCheck: $typeCheck, direction: $direction, path: $path);
    }

    public function with(
        ?bool $isRoot = null,
        ?bool $inline = null,
        ?array $runtimeNormalizers = null,
        ?string $path = null,
    ): self {
        return new self(
            isRoot: $isRoot ?? $this->isRoot,
            inline: $inline ?? $this->inline,
            typeCheck: $this->typeCheck,
            attributes: $this->attributes,
            direction: $this->direction,
            path: $path ?? $this->path,
        );
    }

    public function withPathSegment(string $segment): self
    {
        return $this->with(path: ($this->path ?? '') . '[' . $segment . ']');
    }

    public function withAttribute(string $namespace, string $name, mixed $value): self
    {
        $namespaceAttributes = $this->attributes[$namespace] ?? [];
        $namespaceAttributes[$name] = $value;

        return new self(
            isRoot: $this->isRoot,
            inline: $this->inline,
            typeCheck: $this->typeCheck,
            attributes: array_merge($this->attributes, [$namespace => $namespaceAttributes]),
            direction: $this->direction,
            path: $this->path,
        );
    }

    public function getAttribute(string $namespace, string $name): mixed
    {
        return $this->attributes[$namespace][$name] ?? null;
    }
}

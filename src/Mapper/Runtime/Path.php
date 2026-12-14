<?php

declare(strict_types=1);

namespace Ultra\Mapper;

readonly class Path
{
    /**
     * @param list<int|string|Variable|CollectionKey> $segments
     */
    private function __construct(
        private array $segments,
    ) {}

    public function __toString(): string
    {
        return $this->toPropertyPath();
    }

    public function toPropertyPath(string $prefix = ''): string
    {
        $path = $prefix;
        foreach ($this->segments as $segment) {
            if (is_string($segment)) {
                $path .= ('' === $path ? '' : '.') . $segment;
            } else {
                $path .= "[{$segment}]";
            }
        }

        return $path;
    }

    public static function new(): self
    {
        return new self([]);
    }

    public static function var(string $name): Variable
    {
        return new Variable($name);
    }

    public function add(int|string|Variable|CollectionKey ...$segments): self
    {
        return new self([...$this->segments, ...$segments]);
    }

    public function addVariable(string $segmentVariable): self
    {
        return new self([...$this->segments, new Variable($segmentVariable)]);
    }

    public function toArrayAccess(string $prefix = ''): string
    {
        if ([] === $this->segments) {
            return $prefix;
        }

        $path = $prefix . implode('][', $this->toCodeSegments());

        return "[{$path}]";
    }

    /**
     * @param string[] $rawSegments
     */
    public function toArrayString(array $rawSegments = []): string
    {
        return '[' . $this->toList($rawSegments) . ']';
    }

    /**
     * @param string[] $rawSegments
     */
    public function toList(array $rawSegments = []): string
    {
        return implode(', ', [...$this->toCodeSegments(), ...$rawSegments]);
    }

    /** @param string[] $rawSegments */
    public function generateRuntimeContextCall(array $rawSegments = []): string
    {
        $arguments = implode(', ', [...$this->toCodeSegments(runtimePath: true), ...$rawSegments]);

        return "\$context->path->add({$arguments})";
    }

    /**
     * @return list<int|string|Variable>
     */
    private function toCodeSegments(bool $runtimePath = false): array
    {
        return array_map(static function ($segment) use ($runtimePath) {
            if ($runtimePath && $segment instanceof Variable) {
                return 'new \\' . CollectionKey::class . "({$segment})";
            }
            if ($segment instanceof CollectionKey) {
                $segment = $segment->value;
            }

            return is_string($segment) ? var_export($segment, true) : $segment;
        }, $this->segments);
    }
}

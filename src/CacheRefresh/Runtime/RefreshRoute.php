<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal A compiled subscription with selectors or a batched route method. */
final readonly class RefreshRoute
{
    /**
     * @param \Closure(): (TargetedRefresh|Traversal) $handler
     * @param non-empty-list<string>|string|null $instanceBy
     * @param non-empty-list<string>|string|null $scopeBy
     */
    public function __construct(
        public string $family,
        public bool $synchronous,
        public \Closure $handler,
        public array|string|null $instanceBy,
        public array|string|null $scopeBy,
        public ?string $method,
        public bool $initialTraversal = false,
    ) {}

    /** @param non-empty-list<object> $inputs
     * @return iterable<RefreshTarget>
     */
    public function targets(array $inputs): iterable
    {
        assert(null !== $this->method, 'Only dynamic routes perform a lookup.');
        $handler = ($this->handler)();
        /** @var iterable<RefreshTarget> $targets */
        // @mago-expect analysis:string-member-selector
        $targets = $handler->{$this->method}($inputs);
        yield from $targets;
    }
}

<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal A compiled subscription. Only dynamic routes retain the immutable tag. */
final readonly class RefreshRoute
{
    public ?RefreshInstance $fixedInstance;

    /** @param \Closure(): (TargetedRefresh|Traversal) $handler */
    public function __construct(
        public string $family,
        public bool $synchronous,
        public \Closure $handler,
        public ?string $by,
        private ?string $method,
        public bool $initialTraversal = false,
        ?string $fixedKey = null,
    ) {
        $this->fixedInstance = null === $fixedKey ? null : new RefreshInstance($family, $fixedKey);
    }

    /** @param non-empty-list<string|object> $inputs
     * @return iterable<RefreshTarget>
     */
    public function targets(array $inputs): iterable
    {
        if (null !== $this->method) {
            $handler = ($this->handler)();
            /** @var iterable<RefreshTarget> $targets */
            // @mago-expect analysis:string-member-selector
            $targets = $handler->{$this->method}($inputs);
            yield from $targets;
            return;
        }
        foreach ($inputs as $id) {
            assert(is_string($id), 'Selectors capture only string identifiers.');
            yield RefreshTarget::scope([], $id);
        }
    }
}

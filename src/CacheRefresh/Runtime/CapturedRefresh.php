<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @template-covariant T */
final readonly class CapturedRefresh
{
    /** @param T $result */
    public function __construct(
        public mixed $result,
        public ?RefreshReceipt $receipt,
    ) {}
}

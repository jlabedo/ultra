<?php

declare(strict_types=1);

namespace Ultra\Mapper;

enum MappingDirection: string
{
    case Both = 'both';
    case NormalizeOnly = 'normalize_only';
    case DenormalizeOnly = 'denormalize_only';

    public function allowsNormalization(): bool
    {
        return self::DenormalizeOnly !== $this;
    }

    public function allowsDenormalization(): bool
    {
        return self::NormalizeOnly !== $this;
    }
}

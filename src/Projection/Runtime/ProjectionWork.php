<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\Checkpoint;

/** @internal One stable CacheRefresh work owns the projection's traversal. */
final readonly class ProjectionWork
{
    public const string KEY = 'all';
    public const string LEGACY_KEY = '0-255';

    public function __construct(
        public string $id,
        public bool $created,
    ) {}

    public static function assertKey(string $key): void
    {
        if (self::KEY !== $key && self::LEGACY_KEY !== $key) {
            throw new \LogicException('Rebuild segmented projections before using a single work.');
        }
    }

    public static function checkpoint(?string $cursor): Checkpoint
    {
        if (null === $cursor) {
            return Checkpoint::beginning();
        }
        if (str_starts_with($cursor, '[')) {
            throw new \LogicException('Rebuild projections with multiple range checkpoints before replay.');
        }
        return Checkpoint::deserialize($cursor);
    }
}

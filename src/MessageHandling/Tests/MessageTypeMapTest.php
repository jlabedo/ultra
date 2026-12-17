<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Ultra\Messages\MessageTypeMap;

#[CoversClass(MessageTypeMap::class)]
final class MessageTypeMapTest extends TestCase
{
    public function test_a_numeric_type_round_trips_as_a_string(): void
    {
        $map = new MessageTypeMap(['0' => \stdClass::class]);
        self::assertSame('0', $map->getName(\stdClass::class));
        self::assertSame(\stdClass::class, $map->getClass('0'));
    }

    public function test_a_manually_built_map_rejects_ambiguous_names(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MessageTypeMap(['first' => \stdClass::class, 'second' => \stdClass::class]);
    }

    public function test_a_manually_built_map_rejects_a_blank_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MessageTypeMap([' ' => \stdClass::class]);
    }
}

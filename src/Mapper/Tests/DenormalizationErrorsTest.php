<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Mapper\DenormalizationContext;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Path;
use Ultra\Mapper\Tests\Fixtures\Booking;
use Ultra\Mapper\Tests\Fixtures\CustomerWithRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\DeepNest;
use Ultra\Mapper\Tests\Fixtures\EmailList;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\MultiUnion;
use Ultra\Mapper\Tests\Fixtures\RuntimeEmailNormalizer;
use Ultra\Mapper\Tests\Fixtures\User;
use Ultra\Mapper\Tests\Support\MapperTestCase;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
final class DenormalizationErrorsTest extends MapperTestCase
{
    /** @param class-string $type */
    #[DataProvider('invalidRepresentations')]
    public function test_invalid_representations_report_the_type_and_path(
        string $type,
        array $data,
        string $reason,
        string $path,
        bool $withPrefix = false,
    ): void {
        $normalizer = $this->normalizer();
        $normalizer->registerRuntimeNormalizer(new RuntimeEmailNormalizer());
        $context = $withPrefix ? new DenormalizationContext(Path::new()->add('payload')) : null;

        try {
            $normalizer->fromScalar($data, $type, $context);
            static::fail('Expected invalid representation to be rejected.');
        } catch (DenormalizationException $exception) {
            static::assertStringContainsString($reason, $exception->getMessage());
            static::assertStringContainsString($path, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{class-string, array, string, string, bool?: bool}> */
    public static function invalidRepresentations(): iterable
    {
        yield 'scalar type' => [Foo::class, ['id' => '42', 'name' => 'bar'], 'expected int', '[id]'];
        yield 'duration must be integer microseconds' => [
            Booking::class,
            [
                'date' => '2026-03-28',
                'time' => '12:00:00',
                'duration' => '30 minutes',
                'createdAt' => '2026-03-01T10:00:00Z',
                'scheduledFor' => null,
            ],
            'expected int',
            '[duration]',
        ];
        yield 'required property' => [Foo::class, ['name' => 'bar'], 'Missing required property', '[id]'];
        yield 'collection element' => [EmailList::class, ['a@example.test', 123], 'expected string', '[1]'];
        yield 'nested object' => [
            User::class,
            [
                'username' => 'bob',
                'address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 75_000],
            ],
            'expected string',
            '[address][zip]',
        ];
        yield 'deep object' => [
            DeepNest::class,
            [
                'user' => ['username' => 'deep', 'address' => ['street' => 'Galaxy', 'city' => 'Cosmos', 'zip' => 42]],
                'emails' => ['deep@example.test'],
            ],
            'expected string',
            '[user][address][zip]',
        ];
        yield 'union with caller context' => [
            MultiUnion::class,
            ['value' => ['invalid']],
            'does not match any type',
            '[payload][value]',
            true,
        ];
        yield 'custom normalizer with caller context' => [
            CustomerWithRuntimeEmail::class,
            [
                'name' => 'Ada',
                'email' => 'invalid',
                'phone' => '123',
            ],
            'expected runtime email',
            '[payload][email]',
            true,
        ];
    }

    public function test_paths_keep_existing_segments_and_render_runtime_variables(): void
    {
        $root = Path::new();
        $path = $root->add('foo', 'bar', 42);

        static::assertSame('', (string) $root);
        static::assertSame('[foo][bar][42]', (string) $path);
        static::assertSame("['foo', 'bar', 42, \$k]", $path->toArrayString(['$k']));
        static::assertSame("'foo', 'bar', 42", $path->toList());
        static::assertSame("['foo']['bar'][42][\$k]", $path->addVariable('$k')->toArrayAccess());
        static::assertSame('$k', (string) Path::var('$k'));
        static::assertSame('$k', (string) Path::var('k'));
    }
}

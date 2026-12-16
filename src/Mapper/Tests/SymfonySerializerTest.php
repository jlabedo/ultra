<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Serializer\DependencyInjection\SerializerPass;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Ultra\Mapper\Attribute\CollectDenormalizationErrors;
use Ultra\Mapper\Tests\Fixtures\Address;
use Ultra\Mapper\Tests\Fixtures\Bookings;
use Ultra\Mapper\Tests\Fixtures\DerivedRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\Foo;
use Ultra\Mapper\Tests\Fixtures\MaybeAddressList;
use Ultra\Mapper\Tests\Fixtures\MultiTypeRuntimeEmailNormalizer;
use Ultra\Mapper\Tests\Fixtures\RuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\SecondaryRuntimeEmail;
use Ultra\Mapper\Tests\Fixtures\Status;
use Ultra\Mapper\Tests\Fixtures\TemporalValue;
use Ultra\Mapper\Tests\Support\MapperTestCase;
use Ultra\Mapper_Bundle\MapperExtension;
use Ultra\Mapper_Bundle\TagNames;

/** @internal */
#[CoversNamespace('Ultra\Mapper')]
#[CoversNamespace('Ultra\Mapper_Compiler')]
#[CoversNamespace('Ultra\Mapper_Bundle')]
final class SymfonySerializerTest extends MapperTestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        parent::setUp();
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory);
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', []);
        $container->register('serializer', Serializer::class)->setArguments([[], []])->setPublic(true);
        $container
            ->register(JsonEncoder::class, JsonEncoder::class)
            ->setArguments([null, null])
            ->addTag('serializer.encoder');
        $container->addCompilerPass(new SerializerPass());
        new MapperExtension($this->generationNamespace, allowRuntimeGeneration: false)->build($container);
        $container->register(Address::class, Address::class)->addResourceTag(TagNames::NORMALIZABLE);
        $container->register(Bookings::class, Bookings::class)->addResourceTag(TagNames::NORMALIZABLE);
        $container->register(TemporalValue::class, TemporalValue::class)->addResourceTag(TagNames::NORMALIZABLE);
        $container->register(MaybeAddressList::class, MaybeAddressList::class)->setAutoconfigured(true);
        $container->register(Search::class, Search::class)->setAutoconfigured(true);
        $container
            ->register(MultiTypeRuntimeEmailNormalizer::class, MultiTypeRuntimeEmailNormalizer::class)
            ->setAutoconfigured(true);
        $container->compile();
        $this->serializer = $container->get('serializer');
    }

    public function test_controller_maps_query_and_json_and_serializes_the_result(): void
    {
        $request = Request::create(
            '/?filter[page]=2&filter[active]=false&filter[code]=007&filter[price]=2.5&filter[ids][]=4&filter[status]=active',
        );
        $json = '{"page":2,"active":false,"code":"007","price":2.5,"ids":[4],"status":"active"}';
        static::assertJsonStringEqualsJsonString($json, $this->handle($request));
        static::assertJsonStringEqualsJsonString($json, $this->handle(self::jsonRequest($json)));
        static::assertSame('null', $this->handle(Request::create('/')));
    }

    public function test_json_integer_is_accepted_for_a_float_field(): void
    {
        $response = $this->handle(self::jsonRequest('{"page":1,"price":12}'));

        self::assertEquals(12, json_decode($response, true, flags: JSON_THROW_ON_ERROR)['price']);
    }

    #[DataProvider('invalidRequests')]
    public function test_controller_uses_the_attribute_status_for_mapping_errors(
        Request $request,
        int $status,
        string $path,
    ): void {
        try {
            $this->handle($request);
            self::fail('Expected a mapping error.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame($status, $error->getStatusCode());
            $failure = $error->getPrevious();
            self::assertInstanceOf(PartialDenormalizationException::class, $failure);
            self::assertSame($path, $failure->getNotNormalizableValueErrors()[0]->getPath());
        }
    }

    public static function invalidRequests(): iterable
    {
        yield 'integer' => [Request::create('/?filter[page]=2x'), 400, 'page'];
        yield 'overflow' => [Request::create('/?filter[page]=' . PHP_INT_MAX . '0'), 400, 'page'];
        yield 'boolean' => [Request::create('/?filter[page]=1&filter[active]=maybe'), 400, 'active'];
        yield 'invalid enum' => [Request::create('/?filter[page]=1&filter[status]=unknown'), 400, 'status'];
        yield 'list item' => [Request::create('/?filter[page]=1&filter[ids][]=x'), 400, 'ids[0]'];
        yield 'list shape' => [self::jsonRequest('{"page":1,"ids":42}'), 422, 'ids'];
        yield 'numeric string for float' => [self::jsonRequest('{"page":1,"price":"12"}'), 422, 'price'];
        yield 'float for integer' => [self::jsonRequest('{"page":1.5}'), 422, 'page'];
        yield 'strict JSON' => [self::jsonRequest('{"page":"2"}'), 422, 'page'];
        yield 'missing' => [self::jsonRequest('{}'), 422, 'page'];
        yield 'scalar body' => [self::jsonRequest('42'), 422, ''];
    }

    #[DataProvider('multipleErrors')]
    public function test_controller_collects_missing_fields_invalid_values_and_all_invalid_items(
        Request $request,
        int $status,
    ): void {
        try {
            $this->handle($request);
            self::fail('Expected mapping errors.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame($status, $error->getStatusCode());
            $failure = $error->getPrevious();
            self::assertInstanceOf(PartialDenormalizationException::class, $failure);
            self::assertNull($failure->getData());
            self::assertSame(
                ['page', 'active', 'price', 'ids[0]', 'ids[2]', 'status'],
                array_map(static fn($e) => $e->getPath(), $failure->getNotNormalizableValueErrors()),
            );
        }

        self::assertSame(1, json_decode($this->handle(self::jsonRequest('{"page":1}')), true)['page']);
    }

    public static function multipleErrors(): iterable
    {
        yield 'payload' => [
            self::jsonRequest('{"active":42,"price":"bad","ids":["x",2,false],"status":"unknown"}'),
            422,
        ];
        yield 'query' => [
            Request::create('/', 'GET', [
                'filter' => [
                    'active' => 'maybe',
                    'price' => 'bad',
                    'ids' => ['x', '2', 'y'],
                    'status' => 'unknown',
                ],
            ]),
            400,
        ];
    }

    public function test_unmarked_root_reports_only_one_error_even_when_symfony_requests_collection(): void
    {
        try {
            $this->serializer->denormalize(['street' => 1, 'city' => false, 'zip' => 42], Address::class, context: [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            self::fail('Expected a mapping error.');
        } catch (PartialDenormalizationException $error) {
            self::assertCount(1, $error->getNotNormalizableValueErrors());
            self::assertSame('street', $error->getNotNormalizableValueErrors()[0]->getPath());
        }
    }

    public function test_collection_is_opt_in_and_preserves_nested_paths(): void
    {
        $data = [
            'addresses' => [
                'work' => ['address' => ['street' => 1, 'city' => false, 'zip' => '75000']],
                'home' => ['address' => ['zip' => 42]],
            ],
        ];
        $context = ['deserialization_path' => 'contacts[0]'];
        try {
            $this->serializer->denormalize(
                $data,
                MaybeAddressList::class,
                context: $context + [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true],
            );
            self::fail('Expected mapping errors.');
        } catch (PartialDenormalizationException $error) {
            self::assertSame(
                [
                    'contacts[0].addresses[work].address.street',
                    'contacts[0].addresses[work].address.city',
                    'contacts[0].addresses[home].address.street',
                    'contacts[0].addresses[home].address.city',
                    'contacts[0].addresses[home].address.zip',
                ],
                array_map(static fn($e) => $e->getPath(), $error->getNotNormalizableValueErrors()),
            );
        }

        try {
            $this->serializer->denormalize($data, MaybeAddressList::class, context: $context);
            self::fail('Expected a single mapping error.');
        } catch (NotNormalizableValueException $error) {
            self::assertSame('contacts[0].addresses[work].address.street', $error->getPath());
        }
    }

    public function test_only_registered_types_are_claimed_including_each_runtime_type(): void
    {
        foreach ([RuntimeEmail::class, SecondaryRuntimeEmail::class] as $class) {
            $email = new $class('test@example.com');
            $json = '"runtime-email:test@example.com"';
            self::assertSame($json, $this->serializer->serialize($email, 'json'));
            self::assertEquals($email, $this->serializer->deserialize($json, $class, 'json'));
        }
        self::assertFalse($this->serializer->supportsNormalization(new DerivedRuntimeEmail('test@example.com')));
        self::assertFalse($this->serializer->supportsDenormalization([], Foo::class));
    }

    public function test_datetime_format_applies_to_instants_and_zoned_dates_in_nested_responses(): void
    {
        $booking = [
            'date' => '2026-10-25',
            'time' => '02:30:00',
            'duration' => 1_800_000_000,
            'createdAt' => '2026-06-15T12:30:00.123456Z',
            'scheduledFor' => '2026-10-25T02:30:00+01:00[Europe/Paris]',
        ];
        $canonical = ['bookings' => [$booking]];
        $value = $this->serializer->denormalize($canonical, Bookings::class);
        $booking['createdAt'] = '15/06/2026 12:30 +00:00';
        $booking['scheduledFor'] = '25/10/2026 02:30 +01:00';

        self::assertSame(
            ['bookings' => [$booking]],
            $this->serializer->normalize($value, context: ['datetime_format' => 'd/m/Y H:i P']),
        );
        self::assertSame($canonical, $this->serializer->normalize($value));
    }

    public function test_normalization_forwards_mapper_context_and_rejects_unsupported_groups(): void
    {
        $value = new TemporalValue(new \DateTimeImmutable('2026-04-15'));
        self::assertSame(['date' => '2026'], $this->serializer->normalize($value, context: ['datetime_format' => 'Y']));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('serialization groups');
        $this->serializer->normalize($value, context: ['groups' => ['public']]);
    }

    public function test_missing_artifacts_remain_server_errors(): void
    {
        foreach ($this->generatedFiles($this->directory . '/mapper') as $path => $_) {
            unlink($path);
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Runtime generation is disabled');
        $this->handle(Request::create('/?filter[page]=1'));
    }

    public function test_direct_errors_preserve_the_symfony_prefix_and_distinguish_keys_from_properties(): void
    {
        try {
            $this->serializer->denormalize(
                ['addresses' => ['home.office' => ['address' => ['street' => 'Main', 'city' => 'Paris', 'zip' => 42]]]],
                MaybeAddressList::class,
                context: ['deserialization_path' => 'contacts[0]'],
            );
            self::fail('Expected a mapping error.');
        } catch (NotNormalizableValueException $error) {
            self::assertSame('contacts[0].addresses[home.office].address.zip', $error->getPath());
        }
    }

    private function handle(Request $request): string
    {
        $resolver = new RequestPayloadValueResolver($this->serializer);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($resolver);
        $kernel = new HttpKernel(
            $dispatcher,
            new ControllerResolver(),
            argumentResolver: new ArgumentResolver(argumentValueResolvers: [$resolver]),
        );
        $request->attributes->set(
            '_controller',
            $request->isMethod('GET')
                ? fn(
                    #[MapQueryString(key: 'filter', validationFailedStatusCode: 400)]
                    ?Search $query = null,
                ) => new Response($this->serializer->serialize($query, 'json'))
                : fn(#[MapRequestPayload] Search $query) => new Response($this->serializer->serialize($query, 'json')),
        );

        return $kernel->handle($request)->getContent();
    }

    private static function jsonRequest(string $json): Request
    {
        return Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
    }
}

#[CollectDenormalizationErrors]
final readonly class Search
{
    /** @param list<int> $ids */
    public function __construct(
        public int $page,
        public ?bool $active = null,
        public string $code = '',
        public float $price = 0.0,
        public array $ids = [],
        public ?Status $status = null,
    ) {}
}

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
use Symfony\Component\Serializer\Serializer;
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
        $container->register(TemporalValue::class, TemporalValue::class)->addResourceTag(TagNames::NORMALIZABLE);
        $container->register(MaybeAddressList::class, MaybeAddressList::class)->addResourceTag(TagNames::NORMALIZABLE);
        $container->register(Search::class, Search::class)->addResourceTag(TagNames::NORMALIZABLE);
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

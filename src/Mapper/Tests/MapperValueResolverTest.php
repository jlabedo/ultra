<?php

declare(strict_types=1);

namespace Ultra\Mapper\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\DependencyInjection\ControllerArgumentValueResolverPass;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;
use Ultra\Mapper\Attribute\CollectDenormalizationErrors;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Tests\Fixtures\Address;
use Ultra\Mapper\Tests\Fixtures\MaybeAddressList;
use Ultra\Mapper\Tests\Support\MapperTestCase;
use Ultra\Mapper_Bundle\MapperExtension;
use Ultra\Mapper_Bundle\MapperValueResolver;
use Ultra\SymfonyBundle\UltraBundle;

/** @internal */
#[CoversNamespace('Ultra\Mapper_Bundle')]
final class MapperValueResolverTest extends MapperTestCase
{
    private function resolver(bool $validate = false, bool $serializer = false, ?bool $prefer = null): ArgumentResolver
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.build_dir', $this->directory);
        $container->setParameter('kernel.debug', false);
        $container->register('argument_resolver', ArgumentResolver::class)->setArguments([null, []])->setPublic(true);
        $container->addCompilerPass(new ControllerArgumentValueResolverPass());
        if ($validate) {
            $container->register('validator')->setSynthetic(true);
        }
        $native = $container->register(
            'argument_resolver.request_payload',
            RequestPayloadValueResolver::class,
        )->addTag('controller.targeted_value_resolver', ['name' => RequestPayloadValueResolver::class]);
        if ($serializer) {
            $native->setArguments([new Serializer()]);
        } else {
            $native->addError('Serializer disabled.')->addTag('container.error');
        }
        $bundle = new UltraBundle([new MapperExtension($this->generationNamespace, allowRuntimeGeneration: false)]);
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        $container->loadFromExtension(
            'ultra',
            null === $prefer ? [] : ['mapper' => ['prefer_value_resolver' => $prefer]],
        );
        $container->register(PageFilter::class, PageFilter::class)->setAutoconfigured(true);
        $container->register(MaybeAddressList::class, MaybeAddressList::class)->setAutoconfigured(true);
        $container->compile();
        if ($validate) {
            $container->set(
                'validator',
                Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            );
        }

        return $container->get('argument_resolver');
    }

    public function test_native_attributes_map_query_and_body_without_a_serializer_service(): void
    {
        $resolver = $this->resolver();
        $controller = static fn(
            #[MapQueryString(key: 'filter')]
            ?PageFilter $query,
            #[MapRequestPayload]
            PageFilter $body,
        ) => null;
        $request = Request::create(
            '/?filter[page]=2&filter[active]=false',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"page":3}',
        );
        static::assertEquals(
            [new PageFilter(2, false), new PageFilter(3)],
            $resolver->getArguments($request, $controller),
        );
        $form = Request::create('/', 'POST', ['page' => '4']);
        static::assertEquals([null, new PageFilter(4)], $resolver->getArguments($form, $controller));
    }

    public function test_enabled_serializer_keeps_the_native_resolver_unless_mapper_is_explicit(): void
    {
        $controller = static fn(
            #[MapQueryString]
            PageFilter $native,
            #[MapQueryString(resolver: MapperValueResolver::class)]
            PageFilter $direct,
        ) => null;
        [$native, $direct] = $this->resolver(serializer: true)->getArguments(Request::create('/?page=2'), $controller);
        // HttpKernel defers native mapping until the controller arguments event.
        static::assertInstanceOf(MapQueryString::class, $native);
        static::assertEquals(new PageFilter(2), $direct);
    }

    public function test_bundle_can_prefer_mapper_for_registered_types_and_keep_symfony_for_other_arguments(): void
    {
        $controller = static fn(
            #[MapQueryString]
            PageFilter $query,
            #[MapRequestPayload]
            PageFilter $body,
            #[MapQueryString]
            Address $other,
            #[MapUploadedFile]
            ?UploadedFile $upload,
        ) => null;
        $request = Request::create(
            '/?page=2',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"page":3}',
        );
        [$query, $body, $other, $upload] = $this->resolver(serializer: true, prefer: true)->getArguments(
            $request,
            $controller,
        );
        static::assertEquals(new PageFilter(2), $query);
        static::assertEquals(new PageFilter(3), $body);
        static::assertInstanceOf(MapQueryString::class, $other);
        static::assertInstanceOf(MapUploadedFile::class, $upload);
    }

    public function test_empty_query_can_use_dto_defaults(): void
    {
        $controller = static fn(
            #[MapQueryString(resolver: MapperValueResolver::class, mapWhenEmpty: true)]
            ?PageFilter $query,
        ) => null;
        static::assertEquals([new PageFilter()], $this->resolver()->getArguments(Request::create('/'), $controller));
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_body_status(string $content, string $mime, int $status): void
    {
        $controller = static fn(
            #[MapRequestPayload(acceptFormat: 'json', resolver: MapperValueResolver::class)]
            PageFilter $body,
        ) => null;
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => $mime], content: $content);
        try {
            $this->resolver()->getArguments($request, $controller);
            static::fail('Expected an invalid request.');
        } catch (HttpException $error) {
            static::assertSame($status, $error->getStatusCode());
            if (422 === $status) {
                $cause = $error->getPrevious();
                static::assertInstanceOf(DenormalizationException::class, $cause);
                static::assertCount(2, $cause->errors());
            }
        }
    }

    public static function invalidBodies(): iterable
    {
        yield 'malformed' => ['{', 'application/json', 400];
        yield 'unsupported' => ['<page/>', 'application/xml', 415];
        yield 'excluded form' => ['page=1', 'application/x-www-form-urlencoded', 415];
        yield 'strict scalars' => ['{"page":"2","active":"false"}', 'application/json', 422];
    }

    public function test_validator_reports_each_mapping_failure_at_its_property_path(): void
    {
        $controller = static fn(#[MapRequestPayload(validationFailedStatusCode: 400)] MaybeAddressList $body) => null;
        $request = Request::create(
            '/',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{"addresses":{"work":{"address":{"city":false,"zip":"75001"}}}}',
        );
        try {
            $this->resolver(validate: true)->getArguments($request, $controller);
            static::fail('Expected mapping violations.');
        } catch (HttpException $error) {
            static::assertSame(400, $error->getStatusCode());
            $cause = $error->getPrevious();
            static::assertInstanceOf(ValidationFailedException::class, $cause);
            static::assertNull($cause->getValue());
            $violations = $cause->getViolations();
            static::assertCount(2, $violations);
            static::assertSame('addresses[work].address.street', $violations->get(0)->getPropertyPath());
            static::assertSame('addresses[work].address.city', $violations->get(1)->getPropertyPath());
            static::assertSame('This value was of an unexpected type.', $violations->get(1)->getMessageTemplate());
        }
    }

    public function test_validation_uses_attribute_groups_and_status(): void
    {
        $controller = static fn(
            #[MapQueryString(
                validationGroups: ['search'],
                resolver: MapperValueResolver::class,
                validationFailedStatusCode: 400,
            )]
            PageFilter $query,
        ) => null;
        try {
            $this->resolver(true)->getArguments(Request::create('/?page=0'), $controller);
            static::fail('Expected a constraint violation.');
        } catch (HttpException $error) {
            static::assertSame(400, $error->getStatusCode());
            static::assertInstanceOf(ValidationFailedException::class, $error->getPrevious());
        }
    }

    public function test_unregistered_types_are_configuration_errors(): void
    {
        $this->expectException(\LogicException::class);
        $this->resolver()->getArguments(
            Request::create('/'),
            static fn(#[MapQueryString(resolver: MapperValueResolver::class)] Address $query) => null,
        );
    }
}

#[CollectDenormalizationErrors]
final readonly class PageFilter
{
    public function __construct(
        #[Positive(groups: ['search'])]
        public int $page = 1,
        public bool $active = true,
    ) {}
}

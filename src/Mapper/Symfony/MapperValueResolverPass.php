<?php

declare(strict_types=1);

namespace Ultra\Mapper_Bundle;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;

/** @internal */
final class MapperValueResolverPass implements CompilerPassInterface
{
    public const string PREFER_PARAMETER = 'ultra.mapper.prefer_value_resolver';

    public function process(ContainerBuilder $container): void
    {
        // FrameworkBundle leaves a throwing placeholder when Serializer is disabled.
        $id = 'argument_resolver.request_payload';
        if (!$container->hasDefinition($id)) {
            return;
        }

        $resolver = $container->getDefinition($id);
        if (RequestPayloadValueResolver::class !== $resolver->getClass()) {
            return;
        }

        $mapper = $container->getDefinition(MapperValueResolver::class);
        if (!$resolver->hasTag('container.error')) {
            if (
                !$container->hasParameter(self::PREFER_PARAMETER)
                || true !== $container->getParameter(self::PREFER_PARAMETER)
            ) {
                return;
            }
            $mapper->setArgument('$fallback', new Reference($id));
        }

        $resolver->clearTag('controller.targeted_value_resolver');
        $mapper->addTag('controller.targeted_value_resolver', [
            'name' => RequestPayloadValueResolver::class,
        ]);
    }
}

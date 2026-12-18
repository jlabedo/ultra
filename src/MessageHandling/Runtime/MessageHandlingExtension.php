<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\MessageHandling\Attribute\Advice;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling_Compiler\DefaultMessageDeclarations;
use Ultra\MessageHandling_Compiler\MessageRouterCompilerPass;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;

final class MessageHandlingExtension implements ContainerExtension
{
    public function build(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(Advice::class, static function (
            ChildDefinition $definition,
            Advice $attribute,
            \ReflectionMethod $reflector,
        ): void {
            $definition->addTag(TagNames::ASPECT);
        });

        foreach ([Command::class, Query::class] as $kind) {
            $container->registerAttributeForAutoconfiguration($kind, static function (
                ChildDefinition $definition,
                Command|Query $attribute,
                \ReflectionClass $class,
            ): void {
                $definition->addResourceTag(TagNames::MESSAGE);
            });
        }

        $container->registerAttributeForAutoconfiguration(Handles::class, static function (
            ChildDefinition $definition,
            Handles $attribute,
            \ReflectionMethod $reflector,
        ): void {
            $class = $reflector->getDeclaringClass();
            if (count($reflector->getAttributes(Handles::class, \ReflectionAttribute::IS_INSTANCEOF)) > 1) {
                throw new \LogicException(sprintf(
                    '%s::%s declares multiple handler attributes.',
                    $class->name,
                    $reflector->name,
                ));
            }
            $tag = ['method' => $reflector->getName()];
            if ([] !== $class->getAttributes(Command::class) || [] !== $class->getAttributes(Query::class)) {
                $definition->addResourceTag(TagNames::SELF_HANDLER, $tag);
            } else {
                $definition->addTag(TagNames::HANDLER, $tag);
            }
        });

        $this->ensureRouterDefinition($container, MediatorInterface::class);
        $this->ensureRouterDefinition($container, EventBusInterface::class);

        $buildDir = $container->getParameter('kernel.build_dir');
        assert(is_string($buildDir), 'The kernel build directory must be a string.');
        $routing = new MessageRouterCompilerPass($buildDir . '/message_handling');
        // Match advice after state bindings have been compiled and before message declarations.
        $container->addCompilerPass($routing, priority: -11);
        $container->addCompilerPass(new DefaultMessageDeclarations($routing), priority: -12);
    }

    /**
     * Ensure a router interface has a definition with the ROUTER tag.
     *
     * If the definition already exists (e.g. a synthetic test double), the ROUTER
     * tag is added to enable wrapper generation for that interface. If it doesn't
     * exist, a new abstract definition is created.
     */
    private function ensureRouterDefinition(ContainerBuilder $container, string $interfaceClass): void
    {
        if ($container->hasDefinition($interfaceClass)) {
            $definition = $container->getDefinition($interfaceClass);
            if (!$definition->hasTag(TagNames::ROUTER)) {
                $definition->addTag(TagNames::ROUTER, ['interface' => $interfaceClass]);
            }

            return;
        }

        $container
            ->register($interfaceClass)
            ->addTag(TagNames::ROUTER, ['interface' => $interfaceClass])
            ->setAbstract(true);
    }
}

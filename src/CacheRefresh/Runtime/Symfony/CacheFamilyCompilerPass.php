<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh\Symfony;

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\CacheRefresh\Attribute\CacheFamily;
use Ultra\CacheRefresh\Attribute\RefreshOn;
use Ultra\CacheRefresh\Attribute\Route;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\Invalidations;
use Ultra\CacheRefresh\RefreshRoute;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;

final class CacheFamilyCompilerPass implements CompilerPassInterface
{
    public const string PROJECTIONS = 'ultra.cache_refresh.projections';
    public const string DEPENDENCIES = 'ultra.cache_refresh.dependencies';
    public const string TAG = 'ultra.cache_refresh.work';
    public const string MODES = 'ultra.cache_refresh.modes';

    /** @return array<array-key, Reference> */
    public static function handlers(ContainerBuilder $container): array
    {
        $handlers = [];
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            foreach ($tags as $tag) {
                $family = $tag['family'] ?? null;
                if (!is_string($family) || '' === $family || isset($handlers[$family])) {
                    throw new \LogicException('Each cache refresh handler requires a unique family.');
                }
                $handlers[$family] = new Reference($id);
            }
        }
        return $handlers;
    }

    public function process(ContainerBuilder $container): void
    {
        $handlers = self::handlers($container);
        if (!$container->has(CacheRefresh::class)) {
            if ([] !== $handlers) {
                throw new \LogicException('Configure a CacheRefresh backend for cache families.');
            }
            return;
        }
        $modes = $container->hasParameter(self::MODES) ? $container->getParameter(self::MODES) : [];
        if (!is_array($modes)) {
            throw new \LogicException('Cache refresh modes must be indexed by family name.');
        }
        $projections = $container->hasParameter(self::PROJECTIONS) ? $container->getParameter(self::PROJECTIONS) : [];
        $sources = is_array($projections) ? $projections : [];
        $dependencies = [];
        $routes = [];
        $consumers = [];
        $emits = [];
        foreach ($handlers as $name => $service) {
            $class = $container->findDefinition((string) $service)->getClass();
            if (null === $class || !class_exists($class)) {
                throw new \LogicException('Declare the class of cache family ' . $name);
            }
            $type = new \ReflectionClass($class);
            if ($type->implementsInterface(Traversal::class)) {
                $sources[$name] = true;
            }
            $attribute = $type->getAttributes(CacheFamily::class)[0] ?? null;
            if (null === $attribute) {
                continue;
            }
            $family = $attribute->newInstance();
            if (!$type->implementsInterface(TargetedRefresh::class) && !$type->implementsInterface(Traversal::class)) {
                throw new \LogicException($class . ' must implement TargetedRefresh or Traversal.');
            }
            if ($family->name !== (string) $name) {
                throw new \LogicException('The cache family name must match its service tag.');
            }
            $synchronous = $family->synchronous;
            if (array_key_exists($name, $modes)) {
                $synchronous = match ($modes[$name]) {
                    'synchronous' => true,
                    'asynchronous' => false,
                    default => throw new \LogicException('Invalid refresh mode for ' . $name),
                };
                unset($modes[$name]);
            }
            if ($family->initialTraversal && ($synchronous || !$type->implementsInterface(Traversal::class))) {
                throw new \LogicException('An initial traversal requires an asynchronous Traversal handler.');
            }
            if ([] !== $family->dependsOn) {
                if ($synchronous) {
                    throw new \LogicException('Only asynchronous cache families can wait for dependencies: ' . $name);
                }
                $dependencies[$name] = self::dependencyNames($family->dependsOn);
            }
            $emits[$name] = $family->emits;
            $subscriptions = [];
            foreach ($type->getAttributes(RefreshOn::class) as $selector) {
                if (array_key_exists(1, $selector->getArguments())) {
                    throw new \LogicException(
                        $class
                        . ' must use named arguments for instanceBy and scopeBy in RefreshOn. '
                        . 'Use scopeBy for the former second argument.',
                    );
                }
                $on = $selector->newInstance();
                $tag = new \ReflectionClass($on->tag);
                $required = null === $on->scopeBy ? Traversal::class : TargetedRefresh::class;
                if (!$type->implementsInterface($required)) {
                    throw new \LogicException($class . ' must implement ' . $required . ' for this RefreshOn.');
                }
                self::validateSelector($tag, $on->instanceBy);
                self::validateSelector($tag, $on->scopeBy);
                $instanceBy = $on->instanceBy;
                if (is_array($instanceBy) && 1 === count($instanceBy)) {
                    $instanceBy = $instanceBy[0];
                }
                $subscriptions[] = [$on->tag, $instanceBy, $on->scopeBy, null];
            }
            foreach ($type->getMethods() as $method) {
                foreach ($method->getAttributes(Route::class) as $route) {
                    $tag = $route->newInstance()->tag;
                    self::validateRoute($method, new \ReflectionClass($tag));
                    $subscriptions[] = [$tag, null, null, $method->name];
                }
            }
            foreach ($subscriptions as [$tag, $instanceBy, $scopeBy, $method]) {
                $consumers[$tag][] = $family->name;
                $routes[$tag][] = new Definition(RefreshRoute::class, [
                    $family->name,
                    $synchronous,
                    new ServiceClosureArgument($service),
                    $instanceBy,
                    $scopeBy,
                    $method,
                    $family->initialTraversal,
                ]);
            }
        }
        if ([] !== $modes) {
            throw new \LogicException('Unknown cache family mode override: ' . array_key_first($modes));
        }
        foreach ($dependencies as $name => $required) {
            foreach ($required as $source) {
                if (!isset($sources[$source])) {
                    throw new \LogicException(
                        $name
                        . ' must depend on a registered projection or a cache family implementing Traversal: '
                        . $source,
                    );
                }
            }
        }
        self::checkCycles($dependencies);
        $container->setParameter(self::DEPENDENCIES, $dependencies);

        $emissions = [];
        foreach ($emits as $name => $tags) {
            foreach ($tags as $tag) {
                foreach ($consumers[$tag] ?? [] as $consumer) {
                    $emissions[$name][] = $consumer;
                }
            }
        }
        self::checkCycles($emissions);
        $container
            ->register(Invalidations::class, Invalidations::class)
            ->setArguments([new Reference(CacheRefresh::class), $routes, $emits]);
    }

    /**
     * @param \ReflectionClass<object> $tag
     * @param array<array-key, mixed>|string|null $selector
     */
    private static function validateSelector(\ReflectionClass $tag, array|string|null $selector): void
    {
        if (null === $selector) {
            return;
        }
        $names = (array) $selector;
        if ([] === $names || !array_is_list($names)) {
            throw new \LogicException('RefreshOn requires a non-empty list of property names.');
        }
        foreach ($names as $name) {
            if (!is_string($name) || '' === $name || !$tag->hasProperty($name)) {
                throw new \LogicException('RefreshOn requires an existing property on ' . $tag->name);
            }
            $property = $tag->getProperty($name);
            $identifier = $property->getType();
            if (
                !$property->isPublic()
                || $property->isStatic()
                || !$identifier instanceof \ReflectionNamedType
                || $identifier->allowsNull()
                || 'string' !== $identifier->getName() && !is_a($identifier->getName(), \Stringable::class, true)
            ) {
                throw new \LogicException('RefreshOn requires public string or Stringable identifiers.');
            }
        }
    }

    /** @param \ReflectionClass<object> $tag */
    private static function validateRoute(\ReflectionMethod $method, \ReflectionClass $tag): void
    {
        $parameter = $method->getParameters()[0] ?? null;
        if (
            !$method->isPublic()
            || $method->isStatic()
            || 1 !== $method->getNumberOfParameters()
            || null === $parameter
            || $parameter->isPassedByReference()
            || $parameter->isVariadic()
            || 'array' !== (string) $parameter->getType()
            || !in_array((string) $method->getReturnType(), ['iterable', 'array', \Generator::class], true)
        ) {
            throw new \LogicException(
                'A cache route must be a public instance method taking one array and returning iterable targets.',
            );
        }
        if (!$tag->isFinal() || !$tag->isReadOnly() || false !== $tag->getParentClass()) {
            throw new \LogicException('Batched route tags must be final readonly value objects without inheritance.');
        }
        foreach ($tag->getProperties() as $property) {
            if ('string' !== (string) $property->getType() || $property->isVirtual() || [] !== $property->getHooks()) {
                throw new \LogicException('Batched route identifiers must be immutable strings.');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $names
     * @return list<string>
     */
    private static function dependencyNames(array $names): array
    {
        if (
            !array_is_list($names)
            || !array_all($names, static fn(mixed $name): bool => is_string($name) && '' !== $name)
        ) {
            throw new \LogicException('CacheFamily dependsOn requires a list of non-empty family names.');
        }
        /** @var list<string> $names */
        return array_values(array_unique($names));
    }

    /** @param array<array-key, list<string>> $edges */
    private static function checkCycles(array $edges): void
    {
        $active = [];
        $done = [];
        $visit = static function (string $family) use (&$visit, &$active, &$done, $edges): void {
            if (isset($done[$family])) {
                return;
            }
            if (isset($active[$family])) {
                throw new \LogicException('Cyclic cache dependencies through ' . $family);
            }
            $active[$family] = true;
            foreach ($edges[$family] ?? [] as $next) {
                $visit($next);
            }
            unset($active[$family]);
            $done[$family] = true;
        };
        foreach (array_keys($edges) as $family) {
            $visit((string) $family);
        }
    }
}

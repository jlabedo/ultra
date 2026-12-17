<?php

declare(strict_types=1);

namespace Ultra\Events;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Ultra\Events\Attribute\DomainIdentifier;
use Ultra\Events\Attribute\OccurredAt;
use Ultra\Messages\MessageTypeMap;

class EventRegistryCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $eventMap = [];
        $names = [];
        $occurrenceTimes = [];
        $domainIdentifierMap = [];
        $domainIdentifierRequiresScope = [];
        foreach ($container->findTaggedResourceIds(EventsExtension::EVENT_TAG) as $serviceId => $tags) {
            $class = $container->getDefinition($serviceId)->getClass();
            if (null === $class || !class_exists($class)) {
                throw new \LogicException(sprintf('Event service "%s" must have an existing class.', $serviceId));
            }
            foreach ($tags as $tag) {
                $name = $tag['name'] ?? $class;
                if (!is_string($name)) {
                    throw new \LogicException(sprintf('Event service "%s" must have a string name.', $serviceId));
                }
                if (isset($eventMap[$name]) && $eventMap[$name] !== $class) {
                    throw new \LogicException(sprintf(
                        'Duplicate #[Event] name "%s": "%s" and "%s".',
                        $name,
                        $eventMap[$name],
                        $class,
                    ));
                }
                $eventMap[$name] = $class;
                $names[$class] ??= $name;
            }

            $occurrenceTime = $this->compileOccurrenceTime($class);
            if (null !== $occurrenceTime) {
                $occurrenceTimes[$class] = $occurrenceTime;
            }

            $compiledDomainIdentifiers = $this->compileDomainIdentifiers($class);
            if ([] !== $compiledDomainIdentifiers['identifiers']) {
                $domainIdentifierMap[$class] = $compiledDomainIdentifiers['identifiers'];
                $domainIdentifierRequiresScope[$class] = $compiledDomainIdentifiers['requiresScope'];
            }
        }

        $container->setDefinition(EventRegistryInterface::class, new Definition(CompiledEventRegistry::class, [
            new Definition(MessageTypeMap::class, [$eventMap, $names]),
            $domainIdentifierMap,
            $domainIdentifierRequiresScope,
            $occurrenceTimes,
        ]));
    }

    /**
     * @param class-string $eventClass
     * @return array{property: string, scope: class-string|null}|null
     */
    private function compileOccurrenceTime(string $eventClass): ?array
    {
        $occurrenceTime = null;
        $class = new \ReflectionClass($eventClass);
        $properties = $class->getProperties();
        while (false !== ($class = $class->getParentClass())) {
            array_push($properties, ...$class->getProperties(\ReflectionProperty::IS_PRIVATE));
        }
        foreach ($properties as $property) {
            $attributes = $property->getAttributes(OccurredAt::class);
            if ([] === $attributes) {
                continue;
            }
            if (null !== $occurrenceTime || count($attributes) > 1) {
                throw new \LogicException(sprintf(
                    'Event %s must have at most one #[OccurredAt] property.',
                    $eventClass,
                ));
            }
            $type = $property->getType();
            if (
                !$type instanceof \ReflectionNamedType
                || $property->isStatic()
                || $type->allowsNull()
                || !is_a($type->getName(), \DateTimeImmutable::class, true)
            ) {
                throw new \LogicException(sprintf(
                    '#[OccurredAt] property %s::$%s must be a non-nullable DateTimeImmutable instance property.',
                    $property->getDeclaringClass()->getName(),
                    $property->getName(),
                ));
            }
            $occurrenceTime = [
                'property' => $property->getName(),
                'scope' => $property->isPublic() ? null : $property->getDeclaringClass()->getName(),
            ];
        }

        return $occurrenceTime;
    }

    /**
     * @param class-string $eventClass
     * @return array{identifiers: array<string, string>, requiresScope: bool}
     */
    private function compileDomainIdentifiers(string $eventClass): array
    {
        $eventRef = new \ReflectionClass($eventClass);
        $domainIdentifiers = [];
        $requiresScope = false;

        foreach ($eventRef->getProperties() as $property) {
            foreach ($property->getAttributes(DomainIdentifier::class) as $attribute) {
                $domainIdentifiers[$attribute->newInstance()->name] = $property->getName();
                $requiresScope = $requiresScope || !$property->isPublic();
            }
        }

        return [
            'identifiers' => $domainIdentifiers,
            'requiresScope' => $requiresScope,
        ];
    }
}

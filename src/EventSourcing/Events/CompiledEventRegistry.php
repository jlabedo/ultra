<?php

declare(strict_types=1);

namespace Ultra\Events;

/**
 * @param array<array-key, class-string> $events event name => event class
 */
final readonly class CompiledEventRegistry implements EventRegistryInterface
{
    /** @var array<class-string, string> */
    private array $namesByClass;

    /**
     * @param array<array-key, class-string>                $events
     * @param array<class-string, array<string, string>> $domainIdentifiers
     * @param array<class-string, bool>                  $domainIdentifierRequiresScope
     * @param array<class-string, array{property: string, scope: class-string|null}> $occurrenceTimes
     * @param array<class-string, string>|null $namesByClass
     */
    public function __construct(
        private array $events,
        private array $domainIdentifiers = [],
        private array $domainIdentifierRequiresScope = [],
        ?array $namesByClass = null,
        private array $occurrenceTimes = [],
    ) {
        $this->namesByClass = $namesByClass ?? self::indexNamesByClass($events);
    }

    /**
     * @param array<array-key, class-string> $events
     * @return array<class-string, string>
     */
    public static function indexNamesByClass(array $events): array
    {
        $names = [];
        foreach ($events as $name => $class) {
            $names[$class] ??= (string) $name;
        }

        return $names;
    }

    public function getClass(string $eventName): ?string
    {
        return $this->events[$eventName] ?? null;
    }

    public function getName(string $eventClass): ?string
    {
        return $this->namesByClass[$eventClass] ?? null;
    }

    public function getOccurredAt(object $event): ?\DateTimeImmutable
    {
        $source = $this->occurrenceTimes[$event::class] ?? null;
        if (null === $source) {
            return null;
        }

        $property = $source['property'];
        // @mago-expect analysis:string-member-selector
        // @mago-expect analysis:ambiguous-object-property-access
        $read = static fn() => $event->{$property};
        /** @var \Closure(): \DateTimeImmutable $reader The compiler validates the declared property type. */
        $reader = null === $source['scope'] ? $read : \Closure::bind($read, null, $source['scope']);

        return $reader();
    }

    public function getDomainIdentifiers(object $event): array
    {
        $eventClassIdentifiers = $this->domainIdentifiers[$event::class] ?? [];
        if ([] === $eventClassIdentifiers) {
            return [];
        }

        if (!($this->domainIdentifierRequiresScope[$event::class] ?? false)) {
            $identifiers = [];
            foreach ($eventClassIdentifiers as $name => $propertyName) {
                // @mago-expect analysis:string-member-selector
                // @mago-expect analysis:ambiguous-object-property-access
                $identifiers[$name] = $event->{$propertyName};
            }
        } else {
            /** @var array<string, mixed> $identifiers */
            $identifiers = \Closure::bind(
                static function () use ($event, $eventClassIdentifiers): array {
                    $identifiers = [];
                    foreach ($eventClassIdentifiers as $name => $propertyName) {
                        // @mago-expect analysis:string-member-selector
                        // @mago-expect analysis:ambiguous-object-property-access
                        $identifiers[$name] = $event->{$propertyName};
                    }

                    return $identifiers;
                },
                null,
                $event::class,
            )();
        }

        $values = [];
        foreach ($eventClassIdentifiers as $name => $propertyName) {
            $value = $identifiers[$name];
            if (!is_string($value) && !$value instanceof \Stringable) {
                throw new \LogicException(sprintf(
                    'Domain identifier property %s::$%s must be string or Stringable, got %s.',
                    $event::class,
                    $propertyName,
                    get_debug_type($value),
                ));
            }
            $values[$name] = (string) $value;
        }

        return $values;
    }

    public function all(): array
    {
        return $this->events;
    }
}

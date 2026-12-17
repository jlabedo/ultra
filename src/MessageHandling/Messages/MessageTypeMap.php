<?php

declare(strict_types=1);

namespace Ultra\Messages;

final readonly class MessageTypeMap
{
    /** @var array<class-string, string> */
    private array $names;

    /**
     * @param array<array-key, class-string> $classes
     * @param array<class-string, string>|null $names Precompiled canonical names, when available.
     */
    public function __construct(
        public array $classes,
        ?array $names = null,
    ) {
        if (null === $names) {
            $names = [];
            foreach ($classes as $name => $class) {
                if ('' === trim((string) $name) || isset($names[$class])) {
                    throw new \InvalidArgumentException(sprintf(
                        'Expected one non-empty message type for "%s".',
                        $class,
                    ));
                }
                $names[$class] = (string) $name;
            }
        }
        $this->names = $names;
    }

    /** @return class-string|null */
    public function getClass(string $name): ?string
    {
        return $this->classes[$name] ?? null;
    }

    public function getName(string $class): ?string
    {
        return $this->names[$class] ?? null;
    }
}

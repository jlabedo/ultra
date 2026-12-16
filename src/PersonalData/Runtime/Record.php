<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

/** @template T of array|object = array|object */
final class Record
{
    /** @var Reference<T> */
    public readonly Reference $reference;

    private ?\SensitiveParameterValue $value;

    /** @param T $value */
    public function __construct(
        public readonly Subject $subject,
        public readonly string $category,
        #[\SensitiveParameter]
        array|object $value,
    ) {
        /** @var Reference<T> $reference */
        $reference = Reference::generate();
        $this->reference = $reference;
        $this->value = new \SensitiveParameterValue($value);
    }

    /**
     * @internal Release the value so the decision result retains only the reference and its scope.
     * @return T
     */
    public function takeValue(): array|object
    {
        $pending = $this->value ?? throw new \LogicException('A personal data record can only be applied once.');
        /** @var T $value */
        $value = $pending->getValue();
        $this->value = null;

        return $value;
    }
}

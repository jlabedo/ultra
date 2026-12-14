<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler;

use Symfony\Component\DependencyInjection\Reference;
use Ultra\MessageHandling_Compiler\Handler\HandlerDescriptor;

final class LocatorReferenceCollector
{
    /** @var array<string, true> */
    private array $serviceIds = [];

    /**
     * @param list<HandlerDependencyExpressionResolverInterface> $expressionResolvers
     */
    public function __construct(
        private readonly array $expressionResolvers = [],
    ) {}

    public function addHandlerDependencies(HandlerDescriptor $handler): void
    {
        if (HandlerDescriptor::SELF_SERVICE_ID !== $handler->serviceId) {
            $this->addService($handler->serviceId);
        }

        $claimedIndices = [];
        foreach ($handler->advices as $advice) {
            foreach ($advice->claimedDepIndices as $index) {
                $claimedIndices[$index] = true;
            }
            $this->addService($advice->serviceId);
        }

        foreach ($handler->depServiceIds as $index => $depId) {
            if (isset($claimedIndices[$index])) {
                continue;
            }

            foreach ($this->requiredServiceIds($depId) as $serviceId) {
                $this->addService($serviceId);
            }
        }
    }

    /** @return list<string> */
    private function requiredServiceIds(string $depId): array
    {
        foreach ($this->expressionResolvers as $resolver) {
            if (null !== $resolver->resolve($depId, '$c')) {
                return $resolver->requiredServiceIds($depId);
            }
        }

        return [$depId];
    }

    /**
     * @return array<string, Reference>
     */
    public function toLocatorReferences(): array
    {
        $references = [];
        foreach ($this->serviceIds as $serviceId => $_) {
            $references[$serviceId] = new Reference($serviceId);
        }

        return $references;
    }

    private function addService(string $serviceId): void
    {
        $this->serviceIds[$serviceId] = true;
    }
}

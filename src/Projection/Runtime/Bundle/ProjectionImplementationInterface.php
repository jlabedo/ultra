<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

use Symfony\Component\DependencyInjection\ContainerBuilder;

interface ProjectionImplementationInterface
{
    /** Register the refresh service and its work consumer for this backend. */
    public static function registerServices(ContainerBuilder $container): void;
}

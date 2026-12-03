<?php

declare(strict_types=1);

namespace Ultra\Coordination\Symfony;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\Coordination\Attribute\MaterializedView;
use Ultra\Coordination\TagNames;

final class CoordinationExtension implements ContainerExtension
{
    public function build(ContainerBuilder $container): void
    {
        $container->registerAttributeForAutoconfiguration(MaterializedView::class, static function (
            ChildDefinition $service,
            MaterializedView $view,
        ): void {
            $service->addTag(TagNames::MATERIALIZED_VIEW, ['id' => $view->id, 'worker' => $view->worker]);
        });
        $container->addCompilerPass(new ReadModelMaintenanceCompilerPass(), priority: 50);
    }
}

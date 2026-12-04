<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Ultra\EventStore\EventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Testing\UltraLightContainer;

final readonly class ProjectionTestContainer extends UltraLightContainer
{
    public function eventStore(): EventStore
    {
        return $this->get('test.event_store');
    }

    public function normalizer(): UltraNormalizer
    {
        return $this->get('test.normalizer');
    }

    public function projectionCatalog(): ProjectionCatalog
    {
        return $this->get('test.projection_catalog');
    }

    public function projectionRefresh(): ProjectionRefresh
    {
        return $this->get('test.projection_refresh');
    }
}

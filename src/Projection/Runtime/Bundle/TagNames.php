<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

final class TagNames
{
    /** On a service that must commit on the projection connection. */
    public const string CONNECTION_PROVIDER = 'ultra.projection.connection_provider';

    public const string UNIT_OF_WORK = 'ultra.projection.unit_of_work';

    public const string PROJECTION = 'ultra.projection';
}

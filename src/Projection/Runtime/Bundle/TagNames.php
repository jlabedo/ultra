<?php

declare(strict_types=1);

namespace Ultra\Projection\Bundle;

final class TagNames
{
    /** On a projection service, names an ordered UnitOfWork participant via the service attribute. */
    public const string PERSISTENCE = 'ultra.projection.persistence';

    /** On a DBAL-backed participant that must commit on the projection connection. */
    public const string CONNECTION_PROVIDER = 'ultra.projection.connection_provider';

    public const string PROJECTION = 'ultra.projection';
}

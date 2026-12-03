<?php

declare(strict_types=1);

namespace Ultra\Coordination;

final class TagNames
{
    /** Registers maintenance by ID with an optional priority. */
    public const string MAINTENANCE = 'ultra.read_model_maintenance';

    public const string MATERIALIZED_VIEW = 'ultra.materialized_view';
}

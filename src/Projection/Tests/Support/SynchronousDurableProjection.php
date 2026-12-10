<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Ultra\Projection\Attribute\Projection;

#[Projection(name: 'durable_projection', partitionBy: 'courseId', synchronous: true)]
final class SynchronousDurableProjection extends DurableProjection {}

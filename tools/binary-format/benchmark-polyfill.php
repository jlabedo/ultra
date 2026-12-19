<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

// Only the isolated PHPBench worker should route the driver's native calls through PHP.
if (\extension_loaded('binary_format')) {
    throw new \RuntimeException('Disable ext-binary_format for the polyfill benchmark.');
}

require __DIR__ . '/polyfill/bootstrap.php';
require dirname(__DIR__) . '/bootstrap/benchmarks.php';

function extension_loaded(string $extension): bool
{
    return 'binary_format' === $extension || \extension_loaded($extension);
}

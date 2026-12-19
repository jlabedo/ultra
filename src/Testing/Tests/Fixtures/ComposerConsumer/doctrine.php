<?php

declare(strict_types=1);

use Ultra\Dbal\Pipeline;
use Ultra\Dbal_Doctrine\Connection;
use Ultra\Postgres_DBAL\Pipeline as PostgresPipeline;
use Ultra\Testing\PostgresConnectionSupport;

require __DIR__ . '/vendor/autoload.php';

$dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
if (false === $dsn || '' === $dsn) {
    throw new LogicException('Set ULTRA_TEST_POSTGRES_DSN to exercise the Doctrine connection.');
}

$doctrine = PostgresConnectionSupport::connection((string) preg_replace('/^[^:]+:/', 'ultra-pgsql:', $dsn));
$db = new Connection($doctrine);
$native = new PostgresPipeline($doctrine)->connection();
$db->execute('CREATE TEMP TABLE documents (id integer PRIMARY KEY)');
$doctrine->beginTransaction();
try {
    $db->execute('INSERT INTO documents VALUES (?)', [1]);
    $native->pipeline(static function (Pipeline $pipe): void {
        $pipe->execute('INSERT INTO documents VALUES (?)', [2]);
    });
    if (2 !== $doctrine->fetchOne('SELECT count(*) FROM documents')) {
        throw new LogicException('Doctrine must see both writes on its own session.');
    }
} finally {
    $doctrine->rollBack();
}
if (0 !== $db->query('SELECT count(*) FROM documents')->fetchOne()) {
    throw new LogicException('Doctrine must roll back both writes.');
}

echo "Consumer smoke passed.\n";

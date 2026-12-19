<?php

declare(strict_types=1);

namespace IamExample\Infrastructure;

use IamExample\Infrastructure\Rows\IamSchema;
use Ultra\Dbal\Connection;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;

final class Schema
{
    public static function install(Connection $connection): void
    {
        $connection->atomic(static function () use ($connection): void {
            // The IAM tables are installed together, so the tenant table marks a completed installation.
            if ($connection->query("SELECT to_regclass(quote_ident(current_schema()) || '.' || quote_ident(?)) IS NOT NULL", [
                IamSchema::TENANTS,
            ])->await()->fetchOne()) {
                return;
            }

            $operations = new SchemaReconciler()->reconcile(new SchemaDefinition([]), IamSchema::definition());
            foreach (new PostgresSqlGenerator()->generate($operations) as $statement) {
                $connection->execute($statement)->await();
            }
        });
    }
}

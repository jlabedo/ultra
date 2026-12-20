<?php

declare(strict_types=1);

namespace App\Concert\Persistence;

use Doctrine\DBAL\Connection;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;
use Ultra\Schema\TableDefinition;

/**
 * One `concerts` row, mapped by two state classes (ConcertState and CapacityState).
 *
 * The invariant `seats_sold <= capacity` can also be declared as a CHECK constraint. It is optional
 * here so the tests can show the application both without it (the gap) and with it (the backstop).
 */
final readonly class ConcertSchema
{
    public const string TABLE = 'concerts';
    public const string NOT_OVERBOOKED = 'concerts_not_overbooked';

    public function __construct(
        private Connection $connection,
    ) {}

    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([self::table(withInvariantCheck: false)]);
    }

    public static function table(bool $withInvariantCheck): TableDefinition
    {
        return new TableDefinition(
            self::TABLE,
            columns: [
                new ColumnDefinition('concert_id', type: ColumnType::Text),
                new ColumnDefinition('name', type: ColumnType::Text),
                new ColumnDefinition('capacity', type: ColumnType::Int32),
                new ColumnDefinition('seats_sold', type: ColumnType::Int32),
            ],
            primaryKey: ['concert_id'],
            checks: $withInvariantCheck ? [self::NOT_OVERBOOKED => 'seats_sold <= capacity'] : [],
            attributes: [new OptimisticRowMapping()],
        );
    }

    /** Drops and recreates the table, with or without the CHECK constraint. */
    public function reset(bool $withInvariantCheck = false): void
    {
        $schema = new SchemaDefinition([self::table($withInvariantCheck)]);
        $statements = new PostgresSqlGenerator()->generate(new SchemaReconciler()->reconcile(
            new SchemaDefinition([]),
            $schema,
        ));

        $this->connection->transactional(static function (Connection $connection) use ($statements): void {
            $connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE . ' CASCADE');
            foreach ($statements as $statement) {
                $connection->executeStatement($statement);
            }
        });
    }
}

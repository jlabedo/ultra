<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Reminder;

use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

final class ReminderSchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'invoice_reminders',
                columns: [
                    new ColumnDefinition('invoice_id', type: ColumnType::Text),
                    new ColumnDefinition('generation', type: ColumnType::Int32),
                    new ColumnDefinition('enabled', type: ColumnType::Boolean),
                    new ColumnDefinition('reminders', type: ColumnType::Int32),
                ],
                primaryKey: ['invoice_id'],
                attributes: [new OptimisticRowMapping()],
            ),
        ]);
    }
}

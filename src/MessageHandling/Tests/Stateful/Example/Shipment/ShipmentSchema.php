<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Shipment;

use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

final class ShipmentSchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'shipment_progress',
                columns: [
                    new ColumnDefinition('order_id', type: ColumnType::Text),
                    new ColumnDefinition('paid', type: ColumnType::Boolean),
                    new ColumnDefinition('stock_reserved', type: ColumnType::Boolean),
                    new ColumnDefinition('expired', type: ColumnType::Boolean),
                ],
                primaryKey: ['order_id'],
                attributes: [new OptimisticRowMapping()],
            ),
        ]);
    }
}

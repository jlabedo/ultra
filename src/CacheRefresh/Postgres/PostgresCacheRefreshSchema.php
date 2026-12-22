<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\IndexDefinition;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;
use Ultra\Schema\TableDefinition;

final class PostgresCacheRefreshSchema
{
    public function definition(): SchemaDefinition
    {
        $id = new ColumnDefinition('id', type: ColumnType::Int64, constraints: ['GENERATED ALWAYS AS IDENTITY']);
        $work = new ColumnDefinition('work', type: ColumnType::Text);
        $reference = new ForeignKeyDefinition('cache_refresh_work', ['work' => 'id']);
        return new SchemaDefinition([
            new TableDefinition(
                'cache_refresh_work',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('family', type: ColumnType::Text),
                    new ColumnDefinition('work_key', type: ColumnType::Text),
                    new ColumnDefinition('initial_traversal', type: ColumnType::Text, defaultExpression: "'new'"),
                    new ColumnDefinition('cursor', type: 'bytea', nullable: true),
                ],
                primaryKey: ['id'],
                indexes: [
                    new IndexDefinition('cache_refresh_identity', columns: ['family', 'work_key'], unique: true),
                    new IndexDefinition(
                        'cache_refresh_unfinished',
                        columns: ['family'],
                        predicate: "initial_traversal <> 'done'",
                    ),
                ],
            ),
            new TableDefinition(
                'cache_refresh_tag_cursor',
                columns: [
                    $work,
                    new ColumnDefinition('tag', type: ColumnType::Text),
                    new ColumnDefinition('cursor', type: 'bytea'),
                ],
                primaryKey: ['work', 'tag'],
                foreignKeys: ['cache_refresh_cursor_work_fk' => $reference],
            ),
            new TableDefinition(
                'cache_refresh_receipt',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('families', type: 'jsonb'),
                    new ColumnDefinition(
                        'created_at',
                        type: ColumnType::TimestampWithTimeZone,
                        defaultExpression: 'now()',
                    ),
                ],
                primaryKey: ['id'],
            ),
            new TableDefinition(
                'cache_refresh_request',
                columns: [
                    $id,
                    $work,
                    new ColumnDefinition('receipts', type: 'jsonb', nullable: true),
                    new ColumnDefinition('tag', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('continuation', type: ColumnType::Boolean, defaultExpression: 'false'),
                    new ColumnDefinition('failures', type: ColumnType::Int32, defaultExpression: '0'),
                    new ColumnDefinition(
                        'retry_at',
                        type: ColumnType::TimestampWithTimeZone,
                        defaultExpression: "'-infinity'",
                    ),
                    new ColumnDefinition('last_error', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['id'],
                foreignKeys: ['cache_refresh_request_work_fk' => $reference],
                checks: ['cache_refresh_continuation_scope' => 'NOT continuation OR tag IS NULL'],
                indexes: [
                    new IndexDefinition(
                        'cache_refresh_pending_receipts',
                        columns: ['receipts'],
                        method: 'gin',
                        predicate: 'receipts IS NOT NULL',
                    ),
                    new IndexDefinition('cache_refresh_request_order', columns: ['work', 'id']),
                    new IndexDefinition(
                        'cache_refresh_continuation',
                        columns: ['work'],
                        unique: true,
                        predicate: 'continuation',
                    ),
                    new IndexDefinition('cache_refresh_failures', columns: ['work', 'tag'], predicate: 'failures > 0'),
                ],
            ),
        ]);
    }

    /** @return list<string> */
    public function createStatements(): array
    {
        return new PostgresSqlGenerator()->generate(new SchemaReconciler()->reconcile(
            new SchemaDefinition([]),
            $this->definition(),
        ));
    }
}

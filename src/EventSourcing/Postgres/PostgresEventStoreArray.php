<?php

declare(strict_types=1);

namespace Ultra\EventStore_Postgres;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\LockStrategy\BucketLockStrategy;
use Ultra\EventStore_Postgres\LockStrategy\LockStrategy;
use Ultra\Schema\Codec\ArrayCodec;

/** Store each identifier as a single GIN entry in a text array. */
final class PostgresEventStoreArray extends PostgresEventStore
{
    private const string SCOPE = '(CAST(? AS text) || CAST(? AS text)) = ANY(e.domain_ids)';

    private const string EVENT_TYPES = 'e.event_type = ANY(?::text[])';

    /** @param list<string> $scopeKeys Frequent identifiers to check outside GIN containment. */
    public function __construct(
        Connection $connection,
        string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
        LoggerInterface $logger = new NullLogger(),
        LockStrategy $lockStrategy = new BucketLockStrategy(),
        private readonly array $scopeKeys = [],
        int $defaultBatchSize = self::DEFAULT_BATCH_SIZE,
    ) {
        parent::__construct($connection, $tablePrefix, $logger, $lockStrategy, $defaultBatchSize);
    }

    protected function identifierFilters(IdentifierPartition $partition): ?array
    {
        if (in_array($partition->name, $this->scopeKeys, true)) {
            return null;
        }

        $sql = '';
        $params = [];
        if ([] !== $partition->eventTypes) {
            $sql .= ' AND ' . self::EVENT_TYPES;
            $params[] = new ArrayCodec()->encode($partition->eventTypes);
        }
        foreach ($partition->common as $key => $value) {
            if (!in_array((string) $key, $this->scopeKeys, true)) {
                return null;
            }
            $sql .= ' AND ' . self::SCOPE;
            $params[] = $this->identifierKey((string) $key);
            $params[] = $value;
        }

        return [$sql, $sql, $params];
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: list<ParameterType>}
     */
    protected function queryPredicate(StreamQuery $query): array
    {
        $clauses = [];
        $params = [];

        foreach ($query->branches as $branch) {
            $filters = [];
            if ([] !== $branch->eventTypes) {
                $filters[] = self::EVENT_TYPES;
                $params[] = new ArrayCodec()->encode($branch->eventTypes);
            }

            $identifiers = $branch->domainIdentifiers;
            foreach ($this->scopeKeys as $key) {
                if (!isset($identifiers[$key])) {
                    continue;
                }
                $filters[] = self::SCOPE;
                $params[] = $this->identifierKey($key);
                $params[] = $identifiers[$key];
                unset($identifiers[$key]);
            }
            if ([] !== $identifiers) {
                $filters[] = 'e.domain_ids @> ?::text[]';
                $params[] = $this->encodeDomainIds($identifiers);
            }
            $clauses[] = [] === $filters ? 'TRUE' : '(' . implode(' AND ', $filters) . ')';
        }

        return [implode(' OR ', $clauses), $params, array_fill(0, count($params), ParameterType::STRING)];
    }

    protected function identifierSource(string $name): array
    {
        return [
            $this->eventsTable() . ' e WHERE e.domain_ids @> ARRAY[CAST(? AS text) || r.identifier]',
            $this->identifierKey($name),
        ];
    }
}

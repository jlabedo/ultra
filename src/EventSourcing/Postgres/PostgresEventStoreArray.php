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
    protected const string DOMAIN_COLUMNS = 'array_to_json(e.domain_ids) AS domain_ids';
    protected const string IDENTIFIER_MATCH = '(CAST(? AS text) || r.identifier) = ANY(e.domain_ids)';
    private const string SCOPE = '(CAST(? AS text) || CAST(? AS text)) = ANY(e.domain_ids)';
    private const string PRESENCE = 'EXISTS (SELECT FROM unnest(e.domain_ids) AS id WHERE starts_with(id, ?))';

    private const string EVENT_TYPES = 'e.event_type = ANY(?::text[])';

    /** @param list<string> $scopeKeys Frequent identifiers to check outside GIN containment. */
    public function __construct(
        Connection $connection,
        string $tablePrefix = PostgresEventStoreSchema::DEFAULT_TABLE_PREFIX,
        LoggerInterface $logger = new NullLogger(),
        LockStrategy $lockStrategy = new BucketLockStrategy(),
        private readonly array $scopeKeys = [],
    ) {
        parent::__construct($connection, $tablePrefix, $logger, $lockStrategy);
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
                [$sql, $values] = $this->domainIdsExpression($identifiers);
                $filters[] = 'e.domain_ids @> ' . $sql;
                array_push($params, ...$values);
            }
            if (null !== $branch->requiredDimension) {
                $filters[] = self::PRESENCE;
                $params[] = $this->identifierKey($branch->requiredDimension);
            }
            $clauses[] = [] === $filters ? 'TRUE' : '(' . implode(' AND ', $filters) . ')';
        }

        return [implode(' OR ', $clauses), $params, array_fill(0, count($params), ParameterType::STRING)];
    }

    protected function identifierSource(): string
    {
        return $this->eventsTable() . ' e WHERE e.domain_ids @> ARRAY[CAST(? AS text) || r.identifier]';
    }

    protected function identifierKey(string $name): string
    {
        // Escape only the key. Everything after the first separator belongs to the value.
        return strtr($name, ['%' => '%25', '=' => '%3D']) . '=';
    }

    /** @param array<array-key, string> $values PHP converts numeric dimension names to integer keys. */
    protected function domainIdsExpression(array $values): array
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs[] = $this->identifierKey((string) $key) . $value;
        }

        return ['?::text[]', [new ArrayCodec()->encode($pairs)]];
    }

    protected function decodeDomainIds(array $stored): array
    {
        $ids = [];
        foreach ($stored as $pair) {
            [$key, $value] = explode('=', $pair, 2);
            $ids[strtr($key, ['%25' => '%', '%3D' => '='])] = $value;
        }

        return $ids;
    }
}

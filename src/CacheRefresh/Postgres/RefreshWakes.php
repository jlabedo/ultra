<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh\RefreshWake;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncHeaderNames;
use Ultra\MessageHandling\Async\AsyncHeaders;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\MessageContext;
use Ultra\Time\DatePoint;

/** @internal Transactional wake claims and their ordinary queue messages. */
final readonly class RefreshWakes
{
    /** candidates supplies (work, available_at); -infinity means immediate. */
    private const string CLAIM_WAKE = <<<'SQL'
        INSERT INTO cache_refresh_wake (work, available_at)
        SELECT c.work, c.available_at FROM candidates c
        WHERE NOT EXISTS (
            SELECT 1 FROM cache_refresh_wake w
            WHERE w.work = c.work AND w.available_at <= greatest(c.available_at, statement_timestamp())
            LIMIT 1 FOR SHARE SKIP LOCKED
        )
        RETURNING id, work, available_at
        SQL;

    public function __construct(
        private Connection $connection,
        private AsyncMessageSender $sender,
        private string $route,
    ) {}

    /** @param list<string> $parameters */
    public function enqueue(string $candidates, array $parameters, bool $checkPhase = false): void
    {
        $sql = $checkPhase
            ? $candidates
            . ', claimed AS ('
            . self::CLAIM_WAKE
            . ') SELECT * FROM claimed UNION ALL SELECT NULL, id, NULL FROM rejected'
            : $candidates . "\n" . self::CLAIM_WAKE;
        foreach ($this->connection->fetchAllAssociative($sql, $parameters) as $row) {
            if (null === $row['id']) {
                throw new \LogicException('A live work requires a synchronous source change.');
            }
            $at = (string) $row['available_at'];
            $this->sender->enqueue(
                new AsyncEnvelope(
                    new RefreshWake((string) $row['work'], (int) $row['id']),
                    MessageContext::empty(),
                    AsyncHeaders::empty()->with(AsyncHeaderNames::ROUTE, $this->route),
                ),
                '-infinity' === $at ? null : new AsyncEnqueueOptions(availableAt: new DatePoint($at)),
            );
        }
    }
}

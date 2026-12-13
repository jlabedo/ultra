<?php

declare(strict_types=1);

namespace ComplianceExample;

use ComplianceExample\Event\EvidenceProvided;
use ComplianceExample\Event\EvidenceWithdrawn;
use ComplianceExample\Event\QualificationDefined;
use ComplianceExample\Refresh\EligibilityRefresh;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSet;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\UnitOfWork\UnitOfWork;

#[Projection(name: self::NAME, partitionBy: 'account')]
final class SourceProjection implements UnitOfWork
{
    public const string NAME = 'compliance_sources';

    /** @var array<string, array<string, true>> */
    private array $subjects = [];

    /** @var list<array{string, string}> */
    private array $newQualifications = [];

    public function __construct(
        #[Autowire(service: ComplianceSchema::EVIDENCE)]
        private readonly MappedRowSet $evidence,
        #[Autowire(service: ComplianceSchema::QUALIFICATIONS)]
        private readonly MappedRowSet $qualifications,
        private readonly Connection $connection,
        private readonly CacheRefresh $cache,
    ) {}

    #[ProjectionHandler]
    public function provided(EvidenceProvided $event): void
    {
        $key = self::evidenceKey($event->account, $event->subject, $event->evidence);
        $this->evidence->withKey($key)->insert()->setColumn('document_type', $event->documentType);
        $this->subjects[$event->account][$event->subject] = true;
    }

    #[ProjectionHandler]
    public function withdrawn(EvidenceWithdrawn $event): void
    {
        $this->evidence->withKey(self::evidenceKey($event->account, $event->subject, $event->evidence))->delete();
        $this->subjects[$event->account][$event->subject] = true;
    }

    #[ProjectionHandler]
    public function qualificationDefined(QualificationDefined $event): void
    {
        $key = new MappedKey(['account_id' => $event->account, 'qualification_id' => $event->qualification]);
        $this->qualifications->withKey($key)->insert()->setColumn('requirements', $event->requirements);
        $this->newQualifications[] = [$event->account, $event->qualification];
    }

    public function hasPendingChanges(): bool
    {
        return [] !== $this->subjects || [] !== $this->newQualifications;
    }

    public function flush(): void
    {
        $qualifications = $this->newQualifications;
        $subjects = $this->subjects;
        $this->cache
            ->pending()
            ->afterWrites(function () use ($qualifications, $subjects): void {
                foreach ($qualifications as [$account, $qualification]) {
                    $key = EligibilityRefresh::key($account, $qualification);
                    $this->cache->activate(EligibilityRefresh::id($key), ComplianceSchema::ELIGIBILITY, $key);
                }
                if ([] === $subjects) {
                    return;
                }
                $rows = $this->connection->fetchAllAssociative(
                    'SELECT account_id, qualification_id FROM compliance_qualifications WHERE account_id IN (?)',
                    [array_keys($subjects)],
                    [ArrayParameterType::STRING],
                );
                foreach ($rows as $row) {
                    $key = EligibilityRefresh::key($row['account_id'], $row['qualification_id']);
                    $this->cache->pending()->enqueue(
                        EligibilityRefresh::id($key),
                        array_map(strval(...), array_keys($subjects[$row['account_id']])),
                    );
                }
            });
        $this->clear();
    }

    public function clear(): void
    {
        $this->newQualifications = [];
        $this->subjects = [];
    }

    private static function evidenceKey(string $account, string $subject, string $evidence): MappedKey
    {
        return new MappedKey(['account_id' => $account, 'subject_id' => $subject, 'evidence_id' => $evidence]);
    }
}

<?php

declare(strict_types=1);

namespace ComplianceExample;

use ComplianceExample\Event\EvidenceProvided;
use ComplianceExample\Event\EvidenceWithdrawn;
use ComplianceExample\Event\QualificationDefined;
use ComplianceExample\Refresh\QualificationRequirements;
use ComplianceExample\Refresh\SubjectEvidence;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Ultra\CacheRefresh\Invalidations;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\MappedKey;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;

#[Projection(name: self::NAME, partitionBy: 'account')]
final readonly class SourceProjection
{
    public const string NAME = 'compliance_sources';

    public function __construct(
        #[Autowire(service: ComplianceSchema::EVIDENCE)]
        private BatchedRowSet $evidence,
        #[Autowire(service: ComplianceSchema::QUALIFICATIONS)]
        private BatchedRowSet $qualifications,
        private Invalidations $tags,
    ) {}

    #[ProjectionHandler]
    public function provided(EvidenceProvided $event): void
    {
        $key = self::evidenceKey($event->account, $event->subject, $event->evidence);
        $this->evidence->withKey($key)->insert()->setColumn('document_type', $event->documentType);
        $this->tags->invalidate(new SubjectEvidence($event->account, $event->subject));
    }

    #[ProjectionHandler]
    public function withdrawn(EvidenceWithdrawn $event): void
    {
        $this->evidence->withKey(self::evidenceKey($event->account, $event->subject, $event->evidence))->delete();
        $this->tags->invalidate(new SubjectEvidence($event->account, $event->subject));
    }

    #[ProjectionHandler]
    public function qualificationDefined(QualificationDefined $event): void
    {
        $key = new MappedKey(['account_id' => $event->account, 'qualification_id' => $event->qualification]);
        $this->qualifications->withKey($key)->insert()->setColumn('requirements', $event->requirements);
        $this->tags->invalidate(new QualificationRequirements($event->account, $event->qualification));
    }

    private static function evidenceKey(string $account, string $subject, string $evidence): MappedKey
    {
        return new MappedKey(['account_id' => $account, 'subject_id' => $subject, 'evidence_id' => $evidence]);
    }
}

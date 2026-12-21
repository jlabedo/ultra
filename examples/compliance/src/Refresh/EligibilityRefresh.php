<?php

declare(strict_types=1);

namespace ComplianceExample\Refresh;

use ComplianceExample\ComplianceSchema;
use ComplianceExample\ReferenceQueries;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Ultra\CacheRefresh\Attribute\CacheFamily;
use Ultra\CacheRefresh\Attribute\Route;
use Ultra\CacheRefresh\RefreshTarget;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;
use Ultra\MappedTable\BatchedRowSet;

#[CacheFamily(ComplianceSchema::ELIGIBILITY)]
final readonly class EligibilityRefresh implements RefreshWork
{
    public function __construct(
        private Connection $connection,
        private ReferenceQueries $reference,
        #[Autowire(service: ComplianceSchema::ELIGIBILITY)]
        private BatchedRowSet $resultRows,
        private SubjectBatchSize $subjectBatchSize,
    ) {}

    /** @param non-empty-list<QualificationRequirements> $tags
     * @return iterable<RefreshTarget>
     */
    #[Route(QualificationRequirements::class)]
    public function requirements(array $tags): iterable
    {
        foreach ($tags as $tag) {
            yield RefreshTarget::traversal([$tag->account, $tag->qualification]);
        }
    }

    /** @param non-empty-list<SubjectEvidence> $tags
     * @return iterable<RefreshTarget>
     */
    #[Route(SubjectEvidence::class)]
    public function evidence(array $tags): iterable
    {
        $subjects = [];
        foreach ($tags as $tag) {
            $subjects[$tag->account][$tag->subject] = $tag->subject;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT account_id, qualification_id FROM compliance_qualifications WHERE account_id IN (?)',
            [array_map(strval(...), array_keys($subjects))],
            [ArrayParameterType::STRING],
        );
        foreach ($rows as $row) {
            foreach ($subjects[$row['account_id']] as $subject) {
                yield RefreshTarget::scope([$row['account_id'], $row['qualification_id']], $subject);
            }
        }
    }

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        [$account, $qualification] = json_decode($batch->key, true, flags: JSON_THROW_ON_ERROR);
        $this->apply(
            $account,
            $qualification,
            $this->reference->tagged($account, $qualification, $batch->identifiers()),
        );
        return new ScopeResult();
    }

    public function traverse(TraversalContext $pass): TraversalResult
    {
        [$account, $qualification] = json_decode($pass->key, true, flags: JSON_THROW_ON_ERROR);
        $page = $this->reference->page($account, $qualification, $pass->cursor, $this->subjectBatchSize->value + 1);
        $finished = count($page) <= $this->subjectBatchSize->value;
        if (!$finished) {
            array_pop($page);
        }
        if ([] !== $page) {
            // A synchronous correction may have changed these rows since candidate discovery.
            $pass->lockScopes($page);
            $this->apply($account, $qualification, $this->reference->tagged($account, $qualification, $page));
        }
        if ($finished) {
            $this->connection->executeStatement('UPDATE compliance_qualifications SET ready = true WHERE account_id = ? AND qualification_id = ? AND NOT ready', [
                $account,
                $qualification,
            ]);
            return new TraversalResult(null, false);
        }
        return new TraversalResult($page[array_key_last($page)], true);
    }

    /** @param list<array{subject_id: string, eligible: bool, materialized: bool}> $page */
    private function apply(string $account, string $qualification, array $page): void
    {
        foreach ($page as $candidate) {
            if ($candidate['eligible'] === $candidate['materialized']) {
                continue;
            }
            $row = $this->resultRows->withKey([
                'account_id' => $account,
                'subject_id' => $candidate['subject_id'],
                'qualification_id' => $qualification,
            ]);
            if ($candidate['eligible']) {
                $row->insert();
            } else {
                $row->delete();
            }
        }
    }
}

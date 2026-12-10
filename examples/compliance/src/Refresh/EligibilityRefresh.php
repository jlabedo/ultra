<?php

declare(strict_types=1);

namespace ComplianceExample\Refresh;

use ComplianceExample\ComplianceSchema;
use ComplianceExample\ReferenceQueries;
use Doctrine\DBAL\Connection;
use Ultra\CacheRefresh\RefreshProgress;
use Ultra\CacheRefresh\RefreshWork;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;

final readonly class EligibilityRefresh implements RefreshWork
{
    /** @var \Closure(): MappedRowSet */
    private \Closure $resultRows;

    public function __construct(
        private Connection $connection,
        private ReferenceQueries $reference,
        private MappedTableAdapter $adapter,
        private SubjectBatchSize $subjectBatchSize,
    ) {
        $this->resultRows = $adapter->compileRowSet(ComplianceSchema::definition()->table(
            ComplianceSchema::ELIGIBILITY,
        ));
    }

    public static function key(string $account, string $qualification): string
    {
        return json_encode([$account, $qualification], JSON_THROW_ON_ERROR);
    }

    public static function id(string $key): string
    {
        return ComplianceSchema::ELIGIBILITY . ':' . $key;
    }

    public function refreshTags(string $key, array $tags, ?string $cursor): bool
    {
        [$account, $qualification] = json_decode($key, true, flags: JSON_THROW_ON_ERROR);
        $this->apply($account, $qualification, $this->reference->tagged($account, $qualification, $tags));
        return false;
    }

    public function refresh(string $key, ?string $cursor): RefreshProgress
    {
        [$account, $qualification] = json_decode($key, true, flags: JSON_THROW_ON_ERROR);
        $page = $this->reference->page($account, $qualification, $cursor, $this->subjectBatchSize->value + 1);
        $finished = count($page) <= $this->subjectBatchSize->value;
        if (!$finished) {
            array_pop($page);
        }
        $this->apply($account, $qualification, $page);
        if ($finished) {
            $this->connection->executeStatement('UPDATE compliance_qualifications SET ready = true WHERE account_id = ? AND qualification_id = ? AND NOT ready', [
                $account,
                $qualification,
            ]);
            return new RefreshProgress(null, false);
        }
        return new RefreshProgress($page[array_key_last($page)]['subject_id'], true);
    }

    /** @param list<array{subject_id: string, eligible: bool, materialized: bool}> $page */
    private function apply(string $account, string $qualification, array $page): void
    {
        $rows = ($this->resultRows)();
        foreach ($page as $candidate) {
            if ($candidate['eligible'] === $candidate['materialized']) {
                continue;
            }
            $row = $rows->withKey([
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
        new MappedTableUnitOfWork([ComplianceSchema::ELIGIBILITY => $rows], $this->adapter)->flush();
    }
}

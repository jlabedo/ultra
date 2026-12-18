<?php

declare(strict_types=1);

namespace ComplianceExample\Write;

use ComplianceExample\Event\EvidenceProvided;
use ComplianceExample\State\EvidenceState;
use ComplianceExample\State\EvidenceStatus;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

#[Command]
final readonly class ProvideEvidence
{
    public function __construct(
        public string $account,
        public string $subject,
        public string $evidence,
        public string $documentType,
    ) {
        CommandInput::requireValues($account, $subject, $evidence, $documentType);
    }

    #[Decision]
    public function decide(EvidenceState $state): EvidenceProvided
    {
        if (EvidenceStatus::Unused !== $state->status) {
            throw new \DomainException('This subject has already used the evidence identifier.');
        }

        return new EvidenceProvided($this->account, $this->subject, $this->evidence, $this->documentType);
    }
}

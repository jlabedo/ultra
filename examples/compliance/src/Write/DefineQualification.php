<?php

declare(strict_types=1);

namespace ComplianceExample\Write;

use ComplianceExample\Event\QualificationDefined;
use ComplianceExample\Requirements;
use ComplianceExample\State\QualificationState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

#[Command]
final readonly class DefineQualification
{
    public function __construct(
        public string $account,
        public string $qualification,
        public Requirements $requirements,
    ) {
        CommandInput::requireValues($account, $qualification);
    }

    #[Decision]
    public function decide(QualificationState $state): QualificationDefined
    {
        if ($state->defined) {
            throw new \DomainException('Use a new identifier to define another version of this qualification.');
        }

        return new QualificationDefined($this->account, $this->qualification, $this->requirements->groups);
    }
}

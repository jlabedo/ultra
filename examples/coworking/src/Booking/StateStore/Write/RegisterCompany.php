<?php

declare(strict_types=1);

namespace App\Booking\StateStore\Write;

use App\Booking\Domain\Violations;
use App\Booking\StateStore\State\CompanyState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Violation;

#[Command]
final readonly class RegisterCompany
{
    public function __construct(
        public string $companyId,
        public string $name,
        public int $monthlyMinutes,
    ) {}

    #[Decision]
    public function decide(?CompanyState $company): CompanyState
    {
        Violations::throwIfAny([
            null !== $company ? new Violation('company.already_registered', 'Company already exists.') : null,
        ]);

        return new CompanyState($this->companyId, $this->name, $this->monthlyMinutes);
    }
}

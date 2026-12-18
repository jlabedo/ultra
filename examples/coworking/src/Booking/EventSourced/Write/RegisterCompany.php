<?php

declare(strict_types=1);

namespace App\Booking\EventSourced\Write;

use App\Booking\Domain\Violations;
use App\Booking\EventSourced\Event\CompanyRegistered;
use App\Booking\EventSourced\State\CompanyState;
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
    public function decide(CompanyState $company): CompanyRegistered
    {
        Violations::throwIfAny([
            $company->exists ? new Violation('company.already_registered', 'Company already exists.') : null,
        ]);

        return new CompanyRegistered($this->companyId, $this->name, $this->monthlyMinutes);
    }
}

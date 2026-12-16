<?php

declare(strict_types=1);

namespace App\Booking\EventSourced\Write;

use App\Booking\Domain\BookingPolicy;
use App\Booking\Domain\Violations;
use App\Booking\EventSourced\Event\MemberRegistered;
use App\Booking\EventSourced\State\CompanyState;
use App\Booking\EventSourced\State\EmailRegistrationState;
use App\Booking\EventSourced\State\MemberState;
use Ultra\MessageHandling\Attribute\SelfHandler;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;
use Ultra\StatefulMessageHandling\Violation;

final readonly class RegisterMember
{
    public function __construct(
        public string $memberId,
        public string $companyId,
        public string $email,
    ) {}

    public function normalizedEmail(): string
    {
        return BookingPolicy::normalizeEmail($this->email);
    }

    /** @return array{EmailRegistrationState, MemberRegistered} */
    #[SelfHandler]
    #[DecisionHandler]
    public function decide(
        MemberState $member,
        CompanyState $company,
        #[BindTo(method: 'normalizedEmail')]
        ?EmailRegistrationState $email,
    ): array {
        Violations::throwIfAny([
            $member->exists ? new Violation('member.already_registered', 'Member already exists.') : null,
            !$company->exists ? new Violation('company.not_found', 'Company does not exist.') : null,
            null !== $email ? new Violation('member.email_taken', 'Email is already used by another member.') : null,
        ]);

        return [
            new EmailRegistrationState($this->normalizedEmail(), $this->memberId),
            new MemberRegistered($this->memberId, $this->companyId),
        ];
    }
}

<?php

declare(strict_types=1);

namespace ComplianceExample\Refresh;

final class Scope
{
    public const string SUBJECT = 'subject:';
    public const string QUALIFICATION = 'qualification:';
    private const string CHANNEL = 'compliance:';

    public static function channel(string $account): string
    {
        return self::CHANNEL . $account;
    }

    public static function account(string $channel): string
    {
        if (!str_starts_with($channel, self::CHANNEL)) {
            throw new \LogicException('Unknown eligibility refresh channel.');
        }

        return substr($channel, strlen(self::CHANNEL));
    }

    public static function subject(string $subject): string
    {
        return self::SUBJECT . $subject;
    }

    public static function qualification(string $qualification): string
    {
        return self::QUALIFICATION . $qualification;
    }
}

<?php

declare(strict_types=1);

namespace App\Faculty;

use Ultra\Mapper\Attribute\Normalizable;

#[Normalizable]
final readonly class StudentIdentity
{
    public string $firstName;
    public string $lastName;

    public function __construct(string $firstName, string $lastName)
    {
        $this->firstName = trim($firstName);
        $this->lastName = trim($lastName);
        if ('' === $this->firstName || '' === $this->lastName) {
            throw new \InvalidArgumentException('Student first and last name are required.');
        }
    }
}

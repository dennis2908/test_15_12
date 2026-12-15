<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

use DateTimeImmutable;

final readonly class EnrolmentRecord
{
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $displayName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAtUtc,
        public DateTimeImmutable $endsAtUtc,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAtUtc,
        /** @var array<string, string> */
        public array $rawRow,
    ) {
    }
}

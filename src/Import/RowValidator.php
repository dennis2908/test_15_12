<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\EnrolmentRecord;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\RowClassification;

final class RowValidator
{
    private const REQUIRED_FIELDS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    private const ALLOWED_ROLES = ['student', 'teacher', 'assistant'];
    private const ALLOWED_STATUSES = ['active', 'suspended'];

    public function __construct(private readonly Normalizer $normalizer)
    {
    }

    /**
     * @param array<string, string> $rawRow
     */
    public function validate(int $line, array $rawRow): RowClassification
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (!isset($rawRow[$field]) || trim($rawRow[$field]) === '') {
                return new RowClassification(
                    line: $line,
                    action: Action::SKIP,
                    reason: Reason::MISSING_FIELD,
                    detail: sprintf('Missing required field: %s', $field),
                    rawRow: $rawRow,
                );
            }
        }

        $email = $this->normalizer->normalizeEmail($rawRow['email']);
        if (!$this->isValidEmail($email)) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::INVALID_EMAIL,
                detail: sprintf('Invalid email address: %s', $rawRow['email']),
                rawRow: $rawRow,
            );
        }

        $role = $this->normalizer->normalizeEnum($rawRow['role']);
        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::MISSING_FIELD,
                detail: sprintf('Invalid role "%s"; expected student, teacher, or assistant', $rawRow['role']),
                rawRow: $rawRow,
            );
        }

        $status = $this->normalizer->normalizeEnum($rawRow['status']);
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::MISSING_FIELD,
                detail: sprintf('Invalid status "%s"; expected active or suspended', $rawRow['status']),
                rawRow: $rawRow,
            );
        }

        $startsAtUtc = $this->normalizer->parseInstitutionTimestampToUtc($rawRow['starts_at']);
        if ($startsAtUtc === null) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::BAD_DATE,
                detail: sprintf('Invalid starts_at timestamp: %s', $rawRow['starts_at']),
                rawRow: $rawRow,
            );
        }

        $endsAtUtc = $this->normalizer->parseInstitutionTimestampToUtc($rawRow['ends_at']);
        if ($endsAtUtc === null) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::BAD_DATE,
                detail: sprintf('Invalid ends_at timestamp: %s', $rawRow['ends_at']),
                rawRow: $rawRow,
            );
        }

        $sourceUpdatedAtUtc = $this->normalizer->parseInstitutionTimestampToUtc($rawRow['source_updated_at']);
        if ($sourceUpdatedAtUtc === null) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::BAD_DATE,
                detail: sprintf('Invalid source_updated_at timestamp: %s', $rawRow['source_updated_at']),
                rawRow: $rawRow,
            );
        }

        if ($endsAtUtc < $startsAtUtc) {
            return new RowClassification(
                line: $line,
                action: Action::SKIP,
                reason: Reason::ENDS_BEFORE_START,
                detail: sprintf('ends_at (%s) is before starts_at (%s)', $rawRow['ends_at'], $rawRow['starts_at']),
                rawRow: $rawRow,
            );
        }

        $firstName = $this->normalizer->normalizeNamePart($rawRow['first_name']);
        $lastName = $this->normalizer->normalizeNamePart($rawRow['last_name']);
        $displayName = $this->normalizer->buildDisplayName($firstName, $lastName);
        $courseCode = $this->normalizer->normalizeCourseCode($rawRow['course_code']);

        $record = new EnrolmentRecord(
            line: $line,
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            displayName: $displayName,
            courseCode: $courseCode,
            role: $role,
            startsAtUtc: $startsAtUtc,
            endsAtUtc: $endsAtUtc,
            status: $status,
            sourceUpdatedAtUtc: $sourceUpdatedAtUtc,
            rawRow: $rawRow,
        );

        return new RowClassification(
            line: $line,
            action: Action::CREATE,
            reason: Reason::OK,
            record: $record,
            rawRow: $rawRow,
        );
    }

    private function isValidEmail(string $email): bool
    {
        if (strlen($email) > 320 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return false;
        }
        return str_contains($parts[1], '.');
    }
}

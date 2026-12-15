<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Normalizer
{
    private readonly DateTimeZone $institutionTz;
    private readonly DateTimeZone $utcTz;

    public function __construct(string $institutionTimezone = 'Pacific/Auckland')
    {
        $this->institutionTz = new DateTimeZone($institutionTimezone);
        $this->utcTz = new DateTimeZone('UTC');
    }

    public function normalizeEmail(string $raw): string
    {
        return mb_strtolower(trim($raw), 'UTF-8');
    }

    public function normalizeNamePart(string $raw): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw)) ?? trim($raw);
        if ($collapsed === '') {
            return '';
        }

        // Preserve intentional mixed case (e.g., McDonald, O'Brien) while fixing all-caps/all-lower
        $isAllLower = mb_strtolower($collapsed, 'UTF-8') === $collapsed;
        $isAllUpper = mb_strtoupper($collapsed, 'UTF-8') === $collapsed;

        if (!$isAllLower && !$isAllUpper) {
            return $collapsed;
        }

        // Title-case segments separated by whitespace, hyphen, or apostrophe
        return (string) preg_replace_callback(
            '~(^|[\s\-\'])([\p{L}])~u',
            static fn (array $m): string => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
            mb_strtolower($collapsed, 'UTF-8')
        );
    }

    public function buildDisplayName(string $firstName, string $lastName): string
    {
        return trim($firstName . ' ' . $lastName);
    }

    public function normalizeCourseCode(string $raw): string
    {
        return mb_strtoupper(trim($raw), 'UTF-8');
    }

    public function normalizeEnum(string $raw): string
    {
        return mb_strtolower(trim($raw), 'UTF-8');
    }

    /**
     * Parses strict ISO-8601 local timestamps (without offset) in Pacific/Auckland
     * and converts to UTC. Rejects malformed strings, impossible calendar dates
     * (e.g. Feb 30), or embedded timezone offsets when local time is expected.
     */
    public function parseInstitutionTimestampToUtc(string $raw): ?DateTimeImmutable
    {
        $value = trim($raw);
        if ($value === '') {
            return null;
        }

        // Require ISO-8601 date-time structure YYYY-MM-DDTHH:MM(:SS(.ffffff)) without explicit offset
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?$/', $value, $matches)) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = isset($matches[6]) && $matches[6] !== '' ? (int) $matches[6] : 0;

        if (!checkdate($month, $day, $year)) {
            return null;
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $normalizedIso = sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d%s',
            $year,
            $month,
            $day,
            $hour,
            $minute,
            $second,
            isset($matches[7]) && $matches[7] !== '' ? '.' . $matches[7] : ''
        );

        try {
            $localDt = new DateTimeImmutable($normalizedIso, $this->institutionTz);
            return $localDt->setTimezone($this->utcTz);
        } catch (Throwable) {
            return null;
        }
    }
}
    
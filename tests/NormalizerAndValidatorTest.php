<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Import\Normalizer;
use EnrolmentSync\Import\RowValidator;
use PHPUnit\Framework\TestCase;

final class NormalizerAndValidatorTest extends TestCase
{
    public function testNormalizesEmailsNamesAndCourseCodes(): void
    {
        $normalizer = new Normalizer('Pacific/Auckland');

        $this->assertSame('alice@example.com', $normalizer->normalizeEmail('  Alice@Example.COM '));
        $this->assertSame("O'Brien", $normalizer->normalizeNamePart("o'brien"));
        $this->assertSame('Mary-Jane', $normalizer->normalizeNamePart('MARY-JANE'));
        $this->assertSame('McDonald', $normalizer->normalizeNamePart('McDonald'));
        $this->assertSame(
            "O'Brien Mary-Jane",
            $normalizer->buildDisplayName(
                $normalizer->normalizeNamePart("o'brien"),
                $normalizer->normalizeNamePart('MARY-JANE')
            )
        );
        $this->assertSame('CS101', $normalizer->normalizeCourseCode(' cs101 '));
    }

    public function testConvertsInstitutionTimestampsToUtcAcrossDst(): void
    {
        $normalizer = new Normalizer('Pacific/Auckland');

        // NZDT is UTC+13 (e.g., March)
        $summerUtc = $normalizer->parseInstitutionTimestampToUtc('2026-03-11T09:00:00');
        $this->assertNotNull($summerUtc);
        $this->assertSame('UTC', $summerUtc->getTimezone()->getName());
        $this->assertSame('2026-03-10T20:00:00+00:00', $summerUtc->format(DATE_ATOM));

        // NZST is UTC+12 (e.g., July)
        $winterUtc = $normalizer->parseInstitutionTimestampToUtc('2026-07-11T09:00:00');
        $this->assertNotNull($winterUtc);
        $this->assertSame('UTC', $winterUtc->getTimezone()->getName());
        $this->assertSame('2026-07-10T21:00:00+00:00', $winterUtc->format(DATE_ATOM));
    }

    public function testValidatesRowAndRejectsBadDatesOrOrder(): void
    {
        $validator = new RowValidator(new Normalizer('Pacific/Auckland'));

        $valid = $validator->validate(2, [
            'email' => 'student@example.com',
            'first_name' => 'jane',
            'last_name' => 'doe',
            'course_code' => 'cs101',
            'role' => 'student',
            'starts_at' => '2026-03-01T08:00:00',
            'ends_at' => '2026-06-01T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-01T10:00:00',
        ]);
        $this->assertSame(Action::CREATE, $valid->action);
        $this->assertSame(Reason::OK, $valid->reason);

        $badOrder = $validator->validate(3, [
            'email' => 'student@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-06-01T17:00:00',
            'ends_at' => '2026-03-01T08:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-01T10:00:00',
        ]);
        $this->assertSame(Action::SKIP, $badOrder->action);
        $this->assertSame(Reason::ENDS_BEFORE_START, $badOrder->reason);
    }
}
<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Import\CsvStreamReader;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\Normalizer;
use EnrolmentSync\Import\PreviewTokenService;
use EnrolmentSync\Import\RowValidator;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportEngineTest extends TestCase
{
    private PDO $pdo;
    private ImportEngine $engine;

    protected function setUp(): void
    {
        $config = DatabaseConfig::fromEnvironment();
        $this->pdo = ConnectionFactory::create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments, users, courses RESTART IDENTITY CASCADE');

        $this->engine = new ImportEngine(
            $this->pdo,
            new CsvStreamReader(),
            new RowValidator(new Normalizer('Pacific/Auckland'))
        );
    }

    public function testSampleCsvDryRunClassifiesInvalidAndRoleConflictRows(): void
    {
        $samplePath = dirname(__DIR__) . '/sample/enrolments_sample.csv';
        $result = $this->engine->run($samplePath, dryRun: true, collectDetailed: true);

        $byLine = [];
        foreach ($result->previewRows as $row) {
            $byLine[$row['line']] = $row;
        }

        self::assertSame(Action::SKIP->value, $byLine[5]['action']);
        self::assertSame(Reason::INVALID_EMAIL->value, $byLine[5]['reason']);

        self::assertSame(Action::SKIP->value, $byLine[10]['action']);
        self::assertSame(Reason::MISSING_FIELD->value, $byLine[10]['reason']);

        self::assertSame(Action::CONFLICT->value, $byLine[15]['action']);
        self::assertSame(Reason::ROLE_CONFLICT_IN_FILE->value, $byLine[15]['reason']);
        self::assertSame(Action::CONFLICT->value, $byLine[16]['action']);
        self::assertSame(Reason::ROLE_CONFLICT_IN_FILE->value, $byLine[16]['reason']);

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(0, $count);
    }

    public function testIdempotencyStaleProtectionAndSourceOfTruthDeletion(): void
    {
        $tmp1 = tempnam(sys_get_temp_dir(), 'csv1_');
        file_put_contents($tmp1, implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,Ng,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-15T10:00:00',
            'b@example.com,Bob,Lee,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-15T10:00:00',
        ]));

        $first = $this->engine->run($tmp1, dryRun: false);
        self::assertSame(2, $first->counts[Action::CREATE->value]);

        $second = $this->engine->run($tmp1, dryRun: false);
        self::assertSame(2, $second->counts[Action::UNCHANGED->value]);
        self::assertSame(0, $second->deletedStaleEnrolments);

        $tmp2 = tempnam(sys_get_temp_dir(), 'csv2_');
        file_put_contents($tmp2, implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,Ng,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-01T10:00:00',
        ]));

        $third = $this->engine->run($tmp2, dryRun: false);
        self::assertSame(1, $third->counts[Action::SKIP->value]);
        self::assertSame(1, $third->deletedStaleEnrolments);

        $status = (string) $this->pdo->query("SELECT e.status FROM enrolments e JOIN users u ON e.user_id = u.id WHERE u.email = 'a@example.com'")->fetchColumn();
        self::assertSame('active', $status);

        @unlink($tmp1);
        @unlink($tmp2);
    }

    public function testPreviewTokenServiceRejectsTamperedOrWrongFile(): void
    {
        $f1 = tempnam(sys_get_temp_dir(), 'tok1_');
        $f2 = tempnam(sys_get_temp_dir(), 'tok2_');
        file_put_contents($f1, "header\nrow1\n");
        file_put_contents($f2, "header\nrow2\n");

        $svc = new PreviewTokenService('test-secret');
        $token = $svc->issueToken($f1);

        self::assertTrue($svc->verifyToken($token, $f1));
        self::assertFalse($svc->verifyToken($token, $f2));
        self::assertFalse($svc->verifyToken('invalid-token', $f1));

        @unlink($f1);
        @unlink($f2);
    }
}

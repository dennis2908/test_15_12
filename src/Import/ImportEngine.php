<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\EnrolmentRecord;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\RowClassification;
use PDO;
use RuntimeException;

/**
 * Memory-bounded streaming import engine.
 *
 * Uses a two-pass algorithm so 200,000+ rows run comfortably under 128 MB RAM:
 * - Pass 1 (O(unique_pairs) compact index): scans valid rows, detects intra-file
 *   role conflicts across the whole file, and tracks the winning timestamp per
 *   (email, course_code) key.
 * - Pass 2 (O(batch_size) streaming): streams rows in chunks of 1,000, classifies
 *   each row against Pass 1 state and existing DB records, and executes batched
 *   upserts inside a single PostgreSQL transaction protected by an advisory lock.
 */
final class ImportEngine
{
    private const ADVISORY_LOCK_KEY = 749201843;
    private const CHUNK_SIZE = 1000;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvStreamReader $reader,
        private readonly RowValidator $validator,
        private readonly ?ImportLogger $logger = null,
    ) {
    }

    /**
     * @param callable(RowClassification): void|null $onRow
     */
    public function run(
        string $filePath,
        bool $dryRun = true,
        bool $collectDetailed = false,
        int $maxDetailedRows = 50000,
        ?callable $onRow = null,
    ): ImportResult {
        $result = new ImportResult();

        // Pass 1: Build compact in-memory index of valid (email|course) keys
        // Value format: [int $firstLine, string $role, int $bestSourceTs, bool $hasRoleConflict]
        /** @var array<string, array{int, string, int, bool}> $pairIndex */
        $pairIndex = [];

        foreach ($this->reader->read($filePath) as [$line, $rawRow]) {
            $validation = $this->validator->validate($line, $rawRow);
            if ($validation->record === null) {
                continue;
            }

            $rec = $validation->record;
            $key = $rec->email . "\0" . $rec->courseCode;
            $ts = $rec->sourceUpdatedAtUtc->getTimestamp();

            if (!isset($pairIndex[$key])) {
                $pairIndex[$key] = [$line, $rec->role, $ts, false];
            } else {
                [$firstLine, $existingRole, $bestTs, $hasConflict] = $pairIndex[$key];
                if ($hasConflict || $existingRole !== $rec->role) {
                    $pairIndex[$key] = [$firstLine, $existingRole, $bestTs, true];
                } elseif ($ts > $bestTs) {
                    // Newer occurrence of same (email, course, role) becomes authoritative winner
                    $pairIndex[$key] = [$line, $existingRole, $ts, false];
                }
            }
        }

        // Acquire PostgreSQL session-level advisory lock for write runs to serialize concurrent imports
        $lockAcquired = false;
        if (!$dryRun) {
            $this->acquireAdvisoryLock();
            $lockAcquired = true;
        }

        try {
            if (!$dryRun) {
                $this->pdo->beginTransaction();
                $this->pdo->exec("CREATE TEMP TABLE _seen_enrolments (email VARCHAR(320) NOT NULL, course_code VARCHAR(128) NOT NULL, PRIMARY KEY (email, course_code)) ON COMMIT DROP");
            }

            /** @var array<string, bool> $seenKeys */
            $seenKeys = [];
            /** @var array<int, array{int, array<string, string>}> $batch */
            $batch = [];

            foreach ($this->reader->read($filePath) as $item) {
                $batch[] = $item;
                if (count($batch) >= self::CHUNK_SIZE) {
                    $this->processChunk($batch, $pairIndex, $seenKeys, $dryRun, $collectDetailed, $maxDetailedRows, $result, $onRow);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $this->processChunk($batch, $pairIndex, $seenKeys, $dryRun, $collectDetailed, $maxDetailedRows, $result, $onRow);
            }

            // Reconcile source-of-truth: delete DB enrolments absent from the incoming file
            if (!$dryRun) {
                $deleteStmt = $this->pdo->prepare(<<<'SQL'
DELETE FROM enrolments e
USING users u, courses c
WHERE e.user_id = u.id
  AND e.course_id = c.id
  AND NOT EXISTS (
      SELECT 1 FROM _seen_enrolments s
      WHERE s.email = u.email AND s.course_code = c.code
  )
SQL
                );
                $deleteStmt->execute();
                $result->deletedStaleEnrolments = $deleteStmt->rowCount();
                $this->pdo->commit();
            }

            $this->logger?->log($dryRun ? 'import_preview' : 'import_applied', [
                'file' => basename($filePath),
                'dry_run' => $dryRun,
                'total_rows' => $result->totalRows,
                'counts' => $result->counts,
                'deleted_stale_enrolments' => $result->deletedStaleEnrolments,
            ]);
        } catch (\Throwable $e) {
            if (!$dryRun && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logger?->log('import_error', [
                'file' => basename($filePath),
                'dry_run' => $dryRun,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        } finally {
            if ($lockAcquired) {
                $this->releaseAdvisoryLock();
            }
        }

        return $result;
    }

    /**
     * @param array<int, array{int, array<string, string>}> $batch
     * @param array<string, array{int, string, int, bool}> $pairIndex
     * @param array<string, bool> $seenKeys
     * @param callable(RowClassification): void|null $onRow
     */
    private function processChunk(
        array $batch,
        array $pairIndex,
        array &$seenKeys,
        bool $dryRun,
        bool $collectDetailed,
        int $maxDetailedRows,
        ImportResult $result,
        ?callable $onRow,
    ): void {
        /** @var array<int, RowClassification> $preClassified */
        $preClassified = [];
        /** @var array<string, true> $emailsToFetch */
        $emailsToFetch = [];
        /** @var array<string, true> $coursesToFetch */
        $coursesToFetch = [];

        foreach ($batch as [$line, $rawRow]) {
            $classification = $this->validator->validate($line, $rawRow);
            if ($classification->record === null) {
                $preClassified[$line] = $classification;
                continue;
            }

            $rec = $classification->record;
            $key = $rec->email . "\0" . $rec->courseCode;
            [$winnerLine, , , $hasConflict] = $pairIndex[$key];

            if ($hasConflict) {
                $preClassified[$line] = new RowClassification(
                    line: $line,
                    action: Action::CONFLICT,
                    reason: Reason::ROLE_CONFLICT_IN_FILE,
                    detail: sprintf('Conflicting roles in file for %s in %s', $rec->email, $rec->courseCode),
                    record: $rec,
                    rawRow: $rawRow,
                );
                continue;
            }

            $ts = $rec->sourceUpdatedAtUtc->getTimestamp();
            if ($line !== $winnerLine) {
                // Determine whether this non-winning duplicate had an older timestamp or equal/earlier position
                [, , $bestTs, ] = $pairIndex[$key];
                $reason = ($ts < $bestTs) ? Reason::STALE_SOURCE : Reason::DUPLICATE_IN_FILE;
                $detail = ($reason === Reason::STALE_SOURCE)
                    ? sprintf('Older source_updated_at than winning row on line %d', $winnerLine)
                    : sprintf('Duplicate enrolment in file (first/winning occurrence on line %d)', $winnerLine);

                $preClassified[$line] = new RowClassification(
                    line: $line,
                    action: Action::SKIP,
                    reason: $reason,
                    detail: $detail,
                    record: $rec,
                    rawRow: $rawRow,
                );
                continue;
            }

            // Winning occurrence in file: mark key as seen and queue for DB comparison
            $seenKeys[$key] = true;
            $emailsToFetch[$rec->email] = true;
            $coursesToFetch[$rec->courseCode] = true;
            $preClassified[$line] = $classification;
        }

        // Batch-fetch existing DB users and enrolments for candidates in this chunk
        $existingUsers = $this->fetchExistingUsers(array_keys($emailsToFetch));
        $existingEnrolments = $this->fetchExistingEnrolments(array_keys($emailsToFetch), array_keys($coursesToFetch));

        /** @var array<int, EnrolmentRecord> $recordsToPersist */
        $recordsToPersist = [];

        foreach ($batch as [$line, ]) {
            $item = $preClassified[$line];
            if ($item->action !== Action::CREATE || $item->record === null) {
                $result->record($item, $collectDetailed, $maxDetailedRows);
                if ($onRow !== null) {
                    $onRow($item);
                }
                continue;
            }

            $rec = $item->record;
            $dbKey = $rec->email . "\0" . $rec->courseCode;
            $existing = $existingEnrolments[$dbKey] ?? null;
            $existingUser = $existingUsers[$rec->email] ?? null;

            $finalClassification = $this->classifyAgainstDatabase($rec, $existingUser, $existing);

            if (!$dryRun) {
                $recordsToPersist[] = $rec;
            }

            $result->record($finalClassification, $collectDetailed, $maxDetailedRows);
            if ($onRow !== null) {
                $onRow($finalClassification);
            }
        }

        if (!$dryRun && $recordsToPersist !== []) {
            $this->persistBatch($recordsToPersist, $existingUsers, $existingEnrolments);
        }
    }

    /**
     * @param array<string, mixed>|null $existingUser
     * @param array<string, mixed>|null $existingEnrolment
     */
    private function classifyAgainstDatabase(
        EnrolmentRecord $rec,
        ?array $existingUser,
        ?array $existingEnrolment,
    ): RowClassification {
        $utc = new DateTimeZone('UTC');

        if ($existingEnrolment === null) {
            return new RowClassification(
                line: $rec->line,
                action: Action::CREATE,
                reason: Reason::OK,
                detail: 'New enrolment to be created',
                record: $rec,
                rawRow: $rec->rawRow,
            );
        }

        $storedSourceTs = (new DateTimeImmutable((string) $existingEnrolment['source_updated_at'], $utc))->getTimestamp();
        $incomingSourceTs = $rec->sourceUpdatedAtUtc->getTimestamp();

        // Never overwrite stored data with older data
        if ($incomingSourceTs < $storedSourceTs) {
            return new RowClassification(
                line: $rec->line,
                action: Action::SKIP,
                reason: Reason::STALE_SOURCE,
                detail: sprintf(
                    'Incoming source_updated_at (%s) is older than stored (%s)',
                    $rec->sourceUpdatedAtUtc->format('Y-m-d\TH:i:s\Z'),
                    (new DateTimeImmutable((string) $existingEnrolment['source_updated_at'], $utc))->format('Y-m-d\TH:i:s\Z')
                ),
                record: $rec,
                rawRow: $rec->rawRow,
            );
        }

        $storedStartsTs = (new DateTimeImmutable((string) $existingEnrolment['starts_at'], $utc))->getTimestamp();
        $storedEndsTs = (new DateTimeImmutable((string) $existingEnrolment['ends_at'], $utc))->getTimestamp();

        $changes = [];
        if ((string) $existingEnrolment['role'] !== $rec->role) {
            $changes['role'] = ['from' => $existingEnrolment['role'], 'to' => $rec->role];
        }
        if ((string) $existingEnrolment['status'] !== $rec->status) {
            $changes['status'] = ['from' => $existingEnrolment['status'], 'to' => $rec->status];
        }
        if ($storedStartsTs !== $rec->startsAtUtc->getTimestamp()) {
            $changes['starts_at'] = [
                'from' => (new DateTimeImmutable((string) $existingEnrolment['starts_at'], $utc))->format('Y-m-d\TH:i:s\Z'),
                'to' => $rec->startsAtUtc->format('Y-m-d\TH:i:s\Z'),
            ];
        }
        if ($storedEndsTs !== $rec->endsAtUtc->getTimestamp()) {
            $changes['ends_at'] = [
                'from' => (new DateTimeImmutable((string) $existingEnrolment['ends_at'], $utc))->format('Y-m-d\TH:i:s\Z'),
                'to' => $rec->endsAtUtc->format('Y-m-d\TH:i:s\Z'),
            ];
        }

        if ($existingUser !== null) {
            $userSourceTs = (new DateTimeImmutable((string) $existingUser['source_updated_at'], $utc))->getTimestamp();
            if ($incomingSourceTs >= $userSourceTs && (string) $existingUser['display_name'] !== $rec->displayName) {
                $changes['display_name'] = ['from' => $existingUser['display_name'], 'to' => $rec->displayName];
            }
        }

        if ($changes === []) {
            return new RowClassification(
                line: $rec->line,
                action: Action::UNCHANGED,
                reason: Reason::OK,
                detail: 'Matches stored record',
                record: $rec,
                rawRow: $rec->rawRow,
            );
        }

        return new RowClassification(
            line: $rec->line,
            action: Action::UPDATE,
            reason: Reason::OK,
            detail: 'Updates fields: ' . implode(', ', array_keys($changes)),
            record: $rec,
            rawRow: $rec->rawRow,
            changes: $changes,
        );
    }

    /**
     * @param array<int, string> $emails
     * @return array<string, array<string, mixed>>
     */
    private function fetchExistingUsers(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($emails), '?'));
        $stmt = $this->pdo->prepare("SELECT id, email, first_name, last_name, display_name, source_updated_at FROM users WHERE email IN ($placeholders)");
        $stmt->execute(array_values($emails));
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(string) $row['email']] = $row;
        }
        return $map;
    }

    /**
     * @param array<int, string> $emails
     * @param array<int, string> $courseCodes
     * @return array<string, array<string, mixed>>
     */
    private function fetchExistingEnrolments(array $emails, array $courseCodes): array
    {
        if ($emails === [] || $courseCodes === []) {
            return [];
        }
        $emailPh = implode(',', array_fill(0, count($emails), '?'));
        $coursePh = implode(',', array_fill(0, count($courseCodes), '?'));
        $sql = <<<SQL
SELECT u.email, c.code AS course_code, e.id, e.role, e.starts_at, e.ends_at, e.status, e.source_updated_at
FROM enrolments e
JOIN users u ON e.user_id = u.id
JOIN courses c ON e.course_id = c.id
WHERE u.email IN ($emailPh) AND c.code IN ($coursePh)
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge(array_values($emails), array_values($courseCodes)));
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $key = $row['email'] . "\0" . $row['course_code'];
            $map[$key] = $row;
        }
        return $map;
    }

    /**
     * @param array<int, EnrolmentRecord> $records
     * @param array<string, array<string, mixed>> $existingUsers
     * @param array<string, array<string, mixed>> $existingEnrolments
     */
    private function persistBatch(array $records, array $existingUsers, array $existingEnrolments): void
    {
        $upsertUser = $this->pdo->prepare(<<<'SQL'
INSERT INTO users (email, first_name, last_name, display_name, source_updated_at, updated_at)
VALUES (:email, :first_name, :last_name, :display_name, :source_updated_at, NOW())
ON CONFLICT (email) DO UPDATE SET
    first_name = EXCLUDED.first_name,
    last_name = EXCLUDED.last_name,
    display_name = EXCLUDED.display_name,
    source_updated_at = EXCLUDED.source_updated_at,
    updated_at = NOW()
WHERE EXCLUDED.source_updated_at >= users.source_updated_at
RETURNING id
SQL
        );

        $selectUserId = $this->pdo->prepare('SELECT id FROM users WHERE email = :email');

        $upsertCourse = $this->pdo->prepare(<<<'SQL'
INSERT INTO courses (code, updated_at)
VALUES (:code, NOW())
ON CONFLICT (code) DO UPDATE SET code = EXCLUDED.code
RETURNING id
SQL
        );

        $upsertEnrolment = $this->pdo->prepare(<<<'SQL'
INSERT INTO enrolments (user_id, course_id, role, starts_at, ends_at, status, source_updated_at, updated_at)
VALUES (:user_id, :course_id, :role, :starts_at, :ends_at, :status, :source_updated_at, NOW())
ON CONFLICT (user_id, course_id) DO UPDATE SET
    role = EXCLUDED.role,
    starts_at = EXCLUDED.starts_at,
    ends_at = EXCLUDED.ends_at,
    status = EXCLUDED.status,
    source_updated_at = EXCLUDED.source_updated_at,
    updated_at = NOW()
WHERE EXCLUDED.source_updated_at >= enrolments.source_updated_at
SQL
        );

        $insertSeen = $this->pdo->prepare(
            'INSERT INTO _seen_enrolments (email, course_code) VALUES (:email, :course_code) ON CONFLICT DO NOTHING'
        );

        foreach ($records as $rec) {
            $sourceIso = $rec->sourceUpdatedAtUtc->format('Y-m-d H:i:sP');

            $upsertUser->execute([
                ':email' => $rec->email,
                ':first_name' => $rec->firstName,
                ':last_name' => $rec->lastName,
                ':display_name' => $rec->displayName,
                ':source_updated_at' => $sourceIso,
            ]);
            $userId = $upsertUser->fetchColumn();
            if ($userId === false) {
                $selectUserId->execute([':email' => $rec->email]);
                $userId = $selectUserId->fetchColumn();
            }

            $upsertCourse->execute([':code' => $rec->courseCode]);
            $courseId = $upsertCourse->fetchColumn();

            $upsertEnrolment->execute([
                ':user_id' => $userId,
                ':course_id' => $courseId,
                ':role' => $rec->role,
                ':starts_at' => $rec->startsAtUtc->format('Y-m-d H:i:sP'),
                ':ends_at' => $rec->endsAtUtc->format('Y-m-d H:i:sP'),
                ':status' => $rec->status,
                ':source_updated_at' => $sourceIso,
            ]);

            $insertSeen->execute([
                ':email' => $rec->email,
                ':course_code' => $rec->courseCode,
            ]);
        }
    }

    private function acquireAdvisoryLock(): void
    {
        $stmt = $this->pdo->prepare('SELECT pg_try_advisory_lock(:key)');
        $stmt->execute([':key' => self::ADVISORY_LOCK_KEY]);
        $acquired = (bool) $stmt->fetchColumn();
        if (!$acquired) {
            throw new RuntimeException('Another enrolment import is currently in progress. Please retry once it completes.');
        }
    }

    private function releaseAdvisoryLock(): void
    {
        $stmt = $this->pdo->prepare('SELECT pg_advisory_unlock(:key)');
        $stmt->execute([':key' => self::ADVISORY_LOCK_KEY]);
    }
}

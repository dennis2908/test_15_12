# Architectural & Domain Decisions

1. **Two-Pass Streaming Architecture (`memory_limit=128M`)**:
   - Intra-file role conflicts (`role_conflict_in_file`) and duplicate ordering (`duplicate_in_file` / `stale_source`) require global awareness across the file before writing.
   - Pass 1 streams the CSV via `SplFileObject` and records only a compact `[firstLine, role, bestTimestamp, hasConflict]` tuple per `(email, course_code)` key (~120 bytes per unique pair, ~24 MB for 200k unique pairs).
   - Pass 2 streams the file in 1,000-row chunks, queries existing DB records in batches, classifies rows, and performs batched upserts.

2. **Intra-File Duplicate Precedence (`duplicate_in_file` vs `stale_source`)**:
   - When multiple rows share `(email, course_code, role)`:
     - If timestamps are equal, the **first occurrence wins** and subsequent rows are skipped with `duplicate_in_file`.
     - If a later row has an **older** `source_updated_at`, it is skipped with `stale_source`.
     - If a later row has a **newer** `source_updated_at`, it becomes the winning row for that key and the earlier stale row is skipped with `stale_source`.

3. **Intra-File Role Conflicts (`role_conflict_in_file`)**:
   - Any `(email, course_code)` pair appearing with more than one distinct valid role in the same file marks **all** rows for that pair as `conflict` (`role_conflict_in_file`) and writes none of them, preventing non-deterministic role flips.

4. **Source-of-Truth Reconciliation & Stale-Source Protection**:
   - Within a single transaction, valid incoming records upsert `users`, `courses`, and `enrolments` guarded by `WHERE EXCLUDED.source_updated_at >= enrolments.source_updated_at`. Enrolments present in PostgreSQL whose `(email, course_code)` key does not appear in the incoming file are deleted at the end of the transaction.

5. **Concurrency Safety**:
   - Write imports acquire a PostgreSQL session advisory lock (`pg_try_advisory_lock`) and run inside an explicit transaction with a `TEMP TABLE _seen_enrolments ON COMMIT DROP`. Concurrent imports fail fast with a clear conflict error instead of interleaving partial writes.

6. **Display Name & Timestamp Normalization**:
   - Emails are trimmed and lowercased; course codes are trimmed and uppercased.
   - All-uppercase or all-lowercase names (`JANE`, `o'brien`) are title-cased across spaces, hyphens, and apostrophes while preserving intentional mixed case (`McDonald`).
   - Timestamps without offsets are parsed in `Pacific/Auckland` (handling NZDT UTC+13 and NZST UTC+12 automatically) and stored as `TIMESTAMPTZ` in UTC.

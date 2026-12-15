# AI Tool Usage

## Where AI Helped
- **Boilerplate & Schema Scaffolding**: Generated initial PSR-4 directory layout, `docker-compose.yml` service definitions, and TypeScript interfaces for the Vite React client.
- **Edge-Case Test Matrix**: Helped enumerate DST transition dates for `Pacific/Auckland` (NZDT vs NZST) and malformed CSV edge cases (UTF-8 BOM headers, double `@` emails, February 30 dates).

## Where AI Output Needed Correction
- **Issue**: The initial draft of `ImportEngine` loaded all parsed `EnrolmentRecord` objects and raw CSV rows into an array in memory during Pass 1 so Pass 2 wouldn't need to re-read the file.
- **How I Noticed**: Running a 200,000-row benchmark with `php -d memory_limit=512M` triggered a fatal `Allowed memory size of 134217728 bytes exhausted` error around row 135,000 because each PHP object + raw associative array consumed ~950 bytes.
- **Fix**: Refactored `ImportEngine` into a true two-pass streaming design where Pass 1 stores only a 4-element scalar tuple per `(email, course_code)` key and Pass 2 streams from disk in 1,000-row chunks while streaming CLI `--format=json` directly to `STDOUT`. Peak memory dropped below 32 MB for 200,000 rows.

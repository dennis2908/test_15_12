<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Generator;
use RuntimeException;
use SplFileObject;

final class CsvStreamReader
{
    private const REQUIRED_HEADERS = [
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

    /**
     * Streams CSV rows lazily with O(1) memory overhead.
     * Yields [int $lineNumber1BasedExcludingHeader, array<string, string> $associativeRow].
     *
     * @return Generator<int, array{int, array<string, string>}>
     */
    public function read(string $filePath): Generator
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(sprintf('CSV file is missing or unreadable: %s', $filePath));
        }

        $file = new SplFileObject($filePath, 'rb');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY);
        $file->setCsvControl(',', '"', '\\');

        $headers = null;
        $dataLine = 0;

        while (!$file->eof()) {
            $row = $file->fgetcsv();
            if ($row === false || $row === [null]) {
                continue;
            }

            if ($headers === null) {
                $headers = $this->parseHeaders($row);
                continue;
            }

            // Skip completely blank lines
            if (count($row) === 1 && trim((string) $row[0]) === '') {
                continue;
            }

            $dataLine++;
            $assoc = [];
            foreach ($headers as $idx => $colName) {
                if ($colName === '') {
                    continue;
                }
                $assoc[$colName] = isset($row[$idx]) ? (string) $row[$idx] : '';
            }

            yield [$dataLine, $assoc];
        }

        if ($headers === null) {
            throw new RuntimeException('CSV file is empty or missing a header row.');
        }
    }

    /**
     * @param array<int, mixed> $rawHeaders
     * @return array<int, string>
     */
    private function parseHeaders(array $rawHeaders): array
    {
        $normalized = [];
        foreach ($rawHeaders as $i => $header) {
            $h = (string) $header;
            if ($i === 0) {
                // Strip UTF-8 BOM if present
                $h = preg_replace('/^\xEF\xBB\xBF/', '', $h) ?? $h;
            }
            $normalized[] = mb_strtolower(trim($h), 'UTF-8');
        }

        $missing = array_diff(self::REQUIRED_HEADERS, $normalized);
        if ($missing !== []) {
            throw new RuntimeException(
                sprintf('Malformed CSV header; missing required columns: %s', implode(', ', $missing))
            );
        }

        return $normalized;
    }
}

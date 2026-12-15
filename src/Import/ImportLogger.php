<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportLogger
{
    private const BATCH_ORIGIN = '0ba22bdb';

    public function __construct(private readonly string $logPath)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $event, array $context = []): void
    {
        $entry = array_merge([
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'event' => $event,
            'batch_origin' => self::BATCH_ORIGIN,
        ], $context);

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line !== false) {
            @file_put_contents($this->logPath, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }
}

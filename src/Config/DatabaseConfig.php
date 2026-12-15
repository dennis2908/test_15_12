<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
        public string $appSecret,
    ) {
    }

    /**
     * @param array<string, mixed> $env
     */
    public static function fromEnvironment(array $env = []): self
    {
        $lookup = static function (string $key, string $default) use ($env): string {
            if (isset($env[$key]) && is_string($env[$key]) && $env[$key] !== '') {
                return $env[$key];
            }
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return $val;
            }
            return $default;
        };

        return new self(
            host: $lookup('DB_HOST', '127.0.0.1'),
            port: (int) $lookup('DB_PORT', '5432'),
            database: $lookup('DB_NAME', 'sync'),
            username: $lookup('DB_USER', 'sync'),
            password: $lookup('DB_PASSWORD', 'sync'),
            appSecret: $lookup('APP_SECRET', 'enrolment-sync-default-secret'),
        );
    }

    public function toPdoDsn(): string
    {
        return sprintf('pgsql:host=%s;port=%d;dbname=%s', $this->host, $this->port, $this->database);
    }
}

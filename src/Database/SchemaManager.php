<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class SchemaManager
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    email VARCHAR(320) NOT NULL UNIQUE,
    first_name VARCHAR(255) NOT NULL,
    last_name VARCHAR(255) NOT NULL,
    display_name VARCHAR(512) NOT NULL,
    source_updated_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS courses (
    id BIGSERIAL PRIMARY KEY,
    code VARCHAR(128) NOT NULL UNIQUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS enrolments (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    course_id BIGINT NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
    role VARCHAR(32) NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status VARCHAR(32) NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT enrolments_user_course_unique UNIQUE (user_id, course_id),
    CONSTRAINT enrolments_valid_window CHECK (ends_at >= starts_at)
);
SQL
        );

        $colCheck = $this->pdo->query(
            "SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'enrolments' AND column_name = 'course_id'"
        );
        if ($colCheck !== false && $colCheck->fetchColumn() === false) {
            $this->pdo->exec(
                "ALTER TABLE enrolments ADD COLUMN course_id BIGINT REFERENCES courses(id) ON DELETE CASCADE"
            );
        }

        $this->pdo->exec(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_enrolments_course_id ON enrolments(course_id);
CREATE INDEX IF NOT EXISTS idx_enrolments_status ON enrolments(status);
SQL
        );
    }
}
<?php

declare(strict_types=1);

namespace App\Schema;

use PDO;
use Throwable;

final class SchemaManager
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function createSchema(): void
    {
        $statements = [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                id BIGSERIAL PRIMARY KEY,
                email TEXT NOT NULL UNIQUE,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                source_updated_at TIMESTAMPTZ NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS courses (
                id BIGSERIAL PRIMARY KEY,
                code TEXT NOT NULL UNIQUE,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
                role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL CHECK (ends_at >= starts_at),
                status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at TIMESTAMPTZ NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                UNIQUE (user_id, course_id)
            )
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_enrolments_course_id
                ON enrolments (course_id)
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS import_batches (
                id UUID PRIMARY KEY,
                filename TEXT NOT NULL,
                file_sha256 TEXT NOT NULL,
                preview_token TEXT NOT NULL,
                headers JSONB NOT NULL DEFAULT '[]'::jsonb,
                status TEXT NOT NULL CHECK (status IN ('previewed', 'applied', 'failed')),
                total_rows INTEGER NOT NULL DEFAULT 0,
                created_count INTEGER NOT NULL DEFAULT 0,
                updated_count INTEGER NOT NULL DEFAULT 0,
                unchanged_count INTEGER NOT NULL DEFAULT 0,
                skipped_count INTEGER NOT NULL DEFAULT 0,
                conflict_count INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                applied_at TIMESTAMPTZ NULL
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS import_staging_rows (
                batch_id UUID NOT NULL REFERENCES import_batches(id) ON DELETE CASCADE,
                line_number INTEGER NOT NULL,
                raw_row JSONB NOT NULL,
                email_norm TEXT NULL,
                first_name_norm TEXT NULL,
                last_name_norm TEXT NULL,
                course_code_norm TEXT NULL,
                role_norm TEXT NULL,
                starts_at_utc TIMESTAMPTZ NULL,
                ends_at_utc TIMESTAMPTZ NULL,
                status_norm TEXT NULL,
                source_updated_at_utc TIMESTAMPTZ NULL,
                action TEXT NULL CHECK (action IN ('create', 'update', 'unchanged', 'skip', 'conflict')),
                reason TEXT NULL CHECK (reason IN (
                    'ok',
                    'invalid_email',
                    'missing_field',
                    'bad_date',
                    'ends_before_start',
                    'role_conflict_in_file',
                    'stale_source',
                    'duplicate_in_file'
                )),
                detail TEXT NULL,
                previous_state JSONB NULL,
                PRIMARY KEY (batch_id, line_number)
            )
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_staging_batch_action_reason
                ON import_staging_rows (batch_id, action, reason, line_number)
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_staging_batch_email_course
                ON import_staging_rows (batch_id, email_norm, course_code_norm)
                WHERE action IS NULL
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS idx_import_batches_preview_token
                ON import_batches (preview_token)
            SQL,
        ];

        $this->pdo->beginTransaction();

        try {
            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}

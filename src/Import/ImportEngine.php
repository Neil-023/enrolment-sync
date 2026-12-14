<?php

declare(strict_types=1);

namespace App\Import;

use PDO;
use Throwable;

final class ImportEngine
{
    private const int ADVISORY_LOCK_KEY = 7302027;
    private const int INSERT_CHUNK_SIZE = 1000;
    private const int STREAM_READ_CHUNK_SIZE = 2000;
    private const string PERSISTENT_STAGING_TABLE = 'import_staging_rows';
    private const string TEMP_STAGING_TABLE = 'pg_temp.cli_import_staging';

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvRowParser $parser,
        private readonly RowValidator $validator,
    ) {
    }

    /**
     * Runs a CLI import using a session-scoped TEMP TABLE (ON COMMIT PRESERVE ROWS,
     * explicitly dropped in finally). Dry runs always roll back so the persistent
     * database is never modified.
     *
     * @param callable(list<array{line_number:int,action:string,reason:string,detail:?string}>): void|null $onRowChunk
     */
    public function runCliImport(
        string $filePath,
        bool $dryRun,
        ?callable $onRowChunk = null,
    ): ImportSummary {
        $stream = $this->parser->open($filePath);
        $batchId = $this->generateUuidV4();

        $this->pdo->beginTransaction();
        $tempCreated = false;

        try {
            if (!$dryRun) {
                $this->acquireAdvisoryLock();
            }

            $this->createTempStagingTable();
            $tempCreated = true;
            $this->streamIntoStaging($stream, self::TEMP_STAGING_TABLE, $batchId, storeRawRow: false);
            $this->createTempStagingIndexes();

            $this->classifyIntraFile(self::TEMP_STAGING_TABLE, $batchId);
            $this->classifyAgainstDatabase(self::TEMP_STAGING_TABLE, $batchId);

            if (!$dryRun) {
                $this->applyFromStaging(self::TEMP_STAGING_TABLE, $batchId);
            }

            $summary = $this->summarizeStaging(
                self::TEMP_STAGING_TABLE,
                $batchId,
                dryRun: $dryRun,
                status: $dryRun ? 'previewed' : 'applied',
            );

            if ($dryRun) {
                if ($onRowChunk !== null) {
                    $this->streamClassifiedRows(self::TEMP_STAGING_TABLE, $batchId, $onRowChunk);
                }
                $this->pdo->rollBack();
                $tempCreated = false;
            } else {
                $this->pdo->commit();
                if ($onRowChunk !== null) {
                    $this->streamClassifiedRows(self::TEMP_STAGING_TABLE, $batchId, $onRowChunk);
                }
            }

            return $summary;
        } catch (Throwable $e) {
            $stream->close();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
                $tempCreated = false;
            }

            throw $e;
        } finally {
            if ($tempCreated && !$this->pdo->inTransaction()) {
                $this->pdo->exec('DROP TABLE IF EXISTS pg_temp.cli_import_staging');
            }
        }
    }

    /**
     * Persists a preview batch for HTTP API / Web UI / MCP workflows.
     */
    public function previewPersistent(string $filePath, string $originalFilename): ImportSummary
    {
        $stream = $this->parser->open($filePath);
        $fileHash = hash_file('sha256', $filePath);
        if ($fileHash === false) {
            $stream->close();
            throw new ImportException(sprintf('Unable to hash file "%s".', $filePath));
        }

        $batchId = $this->generateUuidV4();
        $previewToken = bin2hex(random_bytes(24));
        $headersJson = json_encode($stream->originalHeaders(), JSON_THROW_ON_ERROR);

        $this->pdo->beginTransaction();

        try {
            $insertBatch = $this->pdo->prepare(
                'INSERT INTO import_batches (id, filename, file_sha256, preview_token, headers, status)
                 VALUES (:id, :filename, :sha256, :token, :headers::jsonb, :status)'
            );
            $insertBatch->execute([
                ':id' => $batchId,
                ':filename' => $originalFilename,
                ':sha256' => $fileHash,
                ':token' => $previewToken,
                ':headers' => $headersJson,
                ':status' => 'previewed',
            ]);

            $this->streamIntoStaging($stream, self::PERSISTENT_STAGING_TABLE, $batchId, storeRawRow: true);
            $this->classifyIntraFile(self::PERSISTENT_STAGING_TABLE, $batchId);
            $this->classifyAgainstDatabase(self::PERSISTENT_STAGING_TABLE, $batchId);

            $summary = $this->summarizeStaging(
                self::PERSISTENT_STAGING_TABLE,
                $batchId,
                dryRun: true,
                batchIdOut: $batchId,
                previewToken: $previewToken,
                status: 'previewed',
            );

            $this->persistBatchCounts($batchId, $summary, 'previewed', markApplied: false);
            $this->pdo->commit();

            return $summary;
        } catch (Throwable $e) {
            $stream->close();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Applies a previously previewed batch under an advisory lock, re-evaluating
     * against current database state to prevent concurrent stale overwrites.
     */
    public function applyPersistent(string $batchId, ?string $requiredPreviewToken = null): ImportSummary
    {
        $this->pdo->beginTransaction();

        try {
            $this->acquireAdvisoryLock();

            $stmt = $this->pdo->prepare(
                'SELECT id, status, preview_token, total_rows, created_count, updated_count,
                        unchanged_count, skipped_count, conflict_count
                 FROM import_batches
                 WHERE id = :id
                 FOR UPDATE'
            );
            $stmt->execute([':id' => $batchId]);
            $batch = $stmt->fetch();

            if (!is_array($batch)) {
                throw new ImportException(sprintf('Import batch "%s" not found.', $batchId));
            }

            if ($requiredPreviewToken !== null && !hash_equals((string) $batch['preview_token'], $requiredPreviewToken)) {
                throw new ImportException('Invalid or mismatched preview token for this import batch.');
            }

            if ($batch['status'] === 'applied') {
                $this->pdo->commit();

                return new ImportSummary(
                    totalRows: (int) $batch['total_rows'],
                    created: (int) $batch['created_count'],
                    updated: (int) $batch['updated_count'],
                    unchanged: (int) $batch['unchanged_count'],
                    skipped: (int) $batch['skipped_count'],
                    conflicts: (int) $batch['conflict_count'],
                    dryRun: false,
                    batchId: (string) $batch['id'],
                    previewToken: (string) $batch['preview_token'],
                    status: 'applied',
                );
            }

            // Re-classify all valid rows against the latest committed database state inside the lock.
            $reset = $this->pdo->prepare(
                "UPDATE import_staging_rows
                 SET action = NULL, reason = NULL, detail = NULL, previous_state = NULL
                 WHERE batch_id = :batch_id
                   AND (
                       reason IS NULL
                       OR reason NOT IN ('missing_field', 'invalid_email', 'bad_date', 'ends_before_start')
                   )"
            );
            $reset->execute([':batch_id' => $batchId]);

            $this->classifyIntraFile(self::PERSISTENT_STAGING_TABLE, $batchId);
            $this->classifyAgainstDatabase(self::PERSISTENT_STAGING_TABLE, $batchId);
            $this->applyFromStaging(self::PERSISTENT_STAGING_TABLE, $batchId);

            $summary = $this->summarizeStaging(
                self::PERSISTENT_STAGING_TABLE,
                $batchId,
                dryRun: false,
                batchIdOut: $batchId,
                previewToken: (string) $batch['preview_token'],
                status: 'applied',
            );

            $this->persistBatchCounts($batchId, $summary, 'applied', markApplied: true);
            $this->pdo->commit();

            return $summary;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Verifies that a preview token was issued for the exact current contents of $filePath
     * before applying the corresponding batch.
     */
    public function applyByPreviewToken(string $filePath, string $previewToken): ImportSummary
    {
        $token = trim($previewToken);
        if ($token === '') {
            throw new ImportException(
                'Refused: preview_token is required. Run preview_import on this file first.'
            );
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ImportException(
                sprintf('Refused: file does not exist or is not readable: "%s".', $filePath)
            );
        }

        $currentHash = hash_file('sha256', $filePath);
        if ($currentHash === false) {
            throw new ImportException(sprintf('Refused: unable to hash file "%s".', $filePath));
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, file_sha256 FROM import_batches WHERE preview_token = :token'
        );
        $stmt->execute([':token' => $token]);
        $batch = $stmt->fetch();

        if (!is_array($batch)) {
            throw new ImportException(
                'Refused: unknown preview_token. Run preview_import on this file first.'
            );
        }

        if (!hash_equals((string) $batch['file_sha256'], $currentHash)) {
            throw new ImportException(
                'Refused: preview_token was not issued for this file (file differs or changed since preview). Run preview_import again.'
            );
        }

        return $this->applyPersistent((string) $batch['id'], $token);
    }

    private function acquireAdvisoryLock(): void
    {
        $stmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(:key)');
        $stmt->execute([':key' => self::ADVISORY_LOCK_KEY]);
    }

    private function createTempStagingTable(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS pg_temp.cli_import_staging');
        $this->pdo->exec(
            <<<'SQL'
            CREATE TEMP TABLE cli_import_staging (
                batch_id UUID NOT NULL,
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
                action TEXT NULL,
                reason TEXT NULL,
                detail TEXT NULL,
                previous_state JSONB NULL
            ) ON COMMIT PRESERVE ROWS
            SQL
        );
    }

    private function createTempStagingIndexes(): void
    {
        $this->pdo->exec(
            'CREATE INDEX idx_cli_tmp_line ON pg_temp.cli_import_staging (batch_id, line_number)'
        );
        $this->pdo->exec(
            'CREATE INDEX idx_cli_tmp_email_course ON pg_temp.cli_import_staging (batch_id, email_norm, course_code_norm) WHERE action IS NULL'
        );
    }

    private function streamIntoStaging(
        CsvStream $stream,
        string $table,
        string $batchId,
        bool $storeRawRow,
    ): void {
        $this->assertStagingTable($table);
        $buffer = [];

        foreach ($stream->rows() as $parsedRow) {
            $buffer[] = $this->validator->validate($parsedRow);

            if (count($buffer) >= self::INSERT_CHUNK_SIZE) {
                $this->flushStagingChunk($table, $batchId, $buffer, $storeRawRow);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $this->flushStagingChunk($table, $batchId, $buffer, $storeRawRow);
        }
    }

    /**
     * @param list<ValidatedRow> $rows
     */
    private function flushStagingChunk(
        string $table,
        string $batchId,
        array $rows,
        bool $storeRawRow,
    ): void {
        $placeholders = [];
        $params = [];

        foreach ($rows as $row) {
            $placeholders[] = '(?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $rawJson = $storeRawRow
                ? json_encode($row->rawRow, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
                : '{}';

            array_push(
                $params,
                $batchId,
                $row->lineNumber,
                $rawJson,
                $row->emailNorm,
                $row->firstNameNorm,
                $row->lastNameNorm,
                $row->courseCodeNorm,
                $row->roleNorm,
                $row->startsAtUtc,
                $row->endsAtUtc,
                $row->statusNorm,
                $row->sourceUpdatedAtUtc,
                $row->action?->value,
                $row->reason?->value,
                $row->detail,
            );
        }

        $sql = sprintf(
            'INSERT INTO %s (
                batch_id, line_number, raw_row, email_norm, first_name_norm, last_name_norm,
                course_code_norm, role_norm, starts_at_utc, ends_at_utc, status_norm,
                source_updated_at_utc, action, reason, detail
            ) VALUES %s',
            $table,
            implode(', ', $placeholders),
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function classifyIntraFile(string $table, string $batchId): void
    {
        $this->assertStagingTable($table);

        // Step 1: Role conflicts across valid rows sharing (email, course_code).
        $roleConflictSql = <<<SQL
            WITH conflicting_keys AS (
                SELECT email_norm, course_code_norm
                FROM {$table}
                WHERE batch_id = :batch_id_cte
                  AND action IS NULL
                GROUP BY email_norm, course_code_norm
                HAVING COUNT(DISTINCT role_norm) > 1
            )
            UPDATE {$table} AS s
            SET action = 'conflict',
                reason = 'role_conflict_in_file',
                detail = 'Conflicting roles in file for ' || s.email_norm || ' in ' || s.course_code_norm
            FROM conflicting_keys AS c
            WHERE s.batch_id = :batch_id_upd
              AND s.action IS NULL
              AND s.email_norm = c.email_norm
              AND s.course_code_norm = c.course_code_norm
            SQL;

        $stmt = $this->pdo->prepare($roleConflictSql);
        $stmt->execute([
            ':batch_id_cte' => $batchId,
            ':batch_id_upd' => $batchId,
        ]);

        // Step 2: Duplicate rows (same email, course, role). First valid row wins.
        $duplicateSql = <<<SQL
            WITH ranked AS (
                SELECT
                    line_number,
                    source_updated_at_utc,
                    ROW_NUMBER() OVER (
                        PARTITION BY email_norm, course_code_norm
                        ORDER BY line_number ASC
                    ) AS rn,
                    FIRST_VALUE(line_number) OVER (
                        PARTITION BY email_norm, course_code_norm
                        ORDER BY line_number ASC
                    ) AS first_line,
                    FIRST_VALUE(source_updated_at_utc) OVER (
                        PARTITION BY email_norm, course_code_norm
                        ORDER BY line_number ASC
                    ) AS first_updated_at
                FROM {$table}
                WHERE batch_id = :batch_id_cte
                  AND action IS NULL
            )
            UPDATE {$table} AS s
            SET action = 'skip',
                reason = CASE
                    WHEN r.source_updated_at_utc < r.first_updated_at THEN 'stale_source'
                    ELSE 'duplicate_in_file'
                END,
                detail = CASE
                    WHEN r.source_updated_at_utc < r.first_updated_at
                        THEN 'Older source_updated_at than first occurrence on line ' || r.first_line
                    ELSE 'Duplicate enrolment of line ' || r.first_line
                END
            FROM ranked AS r
            WHERE s.batch_id = :batch_id_upd
              AND s.line_number = r.line_number
              AND r.rn > 1
            SQL;

        $stmt = $this->pdo->prepare($duplicateSql);
        $stmt->execute([
            ':batch_id_cte' => $batchId,
            ':batch_id_upd' => $batchId,
        ]);
    }

    private function classifyAgainstDatabase(string $table, string $batchId): void
    {
        $this->assertStagingTable($table);

        $diffSql = <<<SQL
            WITH base AS (
                SELECT
                    s.line_number,
                    s.email_norm,
                    s.first_name_norm,
                    s.last_name_norm,
                    s.course_code_norm,
                    s.role_norm,
                    s.starts_at_utc,
                    s.ends_at_utc,
                    s.status_norm,
                    s.source_updated_at_utc,
                    u.first_name AS db_first_name,
                    u.last_name AS db_last_name,
                    u.source_updated_at AS db_user_updated_at,
                    e.id AS enrolment_id,
                    e.role AS db_role,
                    e.starts_at AS db_starts_at,
                    e.ends_at AS db_ends_at,
                    e.status AS db_status,
                    e.source_updated_at AS db_enrolment_updated_at,
                    COALESCE(e.id IS NOT NULL AND s.source_updated_at_utc < e.source_updated_at, FALSE) AS is_db_stale
                FROM {$table} AS s
                LEFT JOIN users AS u ON u.email = s.email_norm
                LEFT JOIN courses AS crs ON crs.code = s.course_code_norm
                LEFT JOIN enrolments AS e ON e.user_id = u.id AND e.course_id = crs.id
                WHERE s.batch_id = :batch_id_cte
                  AND s.action IS NULL
            ),
            candidates AS (
                SELECT
                    b.*,
                    CASE
                        WHEN b.is_db_stale THEN NULL
                        ELSE ROW_NUMBER() OVER (
                            PARTITION BY b.email_norm, b.is_db_stale
                            ORDER BY b.source_updated_at_utc DESC, b.line_number ASC
                        )
                    END AS user_rank
                FROM base AS b
            ),
            evaluated AS (
                SELECT
                    c.line_number,
                    CASE
                        WHEN c.enrolment_id IS NULL THEN 'create'
                        WHEN c.is_db_stale THEN 'skip'
                        WHEN (
                            c.db_role IS DISTINCT FROM c.role_norm
                            OR c.db_starts_at IS DISTINCT FROM c.starts_at_utc
                            OR c.db_ends_at IS DISTINCT FROM c.ends_at_utc
                            OR c.db_status IS DISTINCT FROM c.status_norm
                            OR (
                                c.user_rank = 1
                                AND c.source_updated_at_utc >= c.db_user_updated_at
                                AND (
                                    c.db_first_name IS DISTINCT FROM c.first_name_norm
                                    OR c.db_last_name IS DISTINCT FROM c.last_name_norm
                                )
                            )
                        ) THEN 'update'
                        ELSE 'unchanged'
                    END AS computed_action,
                    CASE
                        WHEN c.is_db_stale THEN 'stale_source'
                        ELSE 'ok'
                    END AS computed_reason,
                    CASE
                        WHEN c.enrolment_id IS NULL THEN 'New enrolment'
                        WHEN c.is_db_stale THEN
                            'Stored enrolment is newer ('
                            || to_char(c.db_enrolment_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                            || ')'
                        WHEN (
                            c.db_role IS DISTINCT FROM c.role_norm
                            OR c.db_starts_at IS DISTINCT FROM c.starts_at_utc
                            OR c.db_ends_at IS DISTINCT FROM c.ends_at_utc
                            OR c.db_status IS DISTINCT FROM c.status_norm
                            OR (
                                c.user_rank = 1
                                AND c.source_updated_at_utc >= c.db_user_updated_at
                                AND (
                                    c.db_first_name IS DISTINCT FROM c.first_name_norm
                                    OR c.db_last_name IS DISTINCT FROM c.last_name_norm
                                )
                            )
                        ) THEN concat_ws(
                            '; ',
                            CASE WHEN c.user_rank = 1 AND c.source_updated_at_utc >= c.db_user_updated_at
                                      AND c.db_first_name IS DISTINCT FROM c.first_name_norm
                                THEN 'first_name: ' || c.db_first_name || ' -> ' || c.first_name_norm END,
                            CASE WHEN c.user_rank = 1 AND c.source_updated_at_utc >= c.db_user_updated_at
                                      AND c.db_last_name IS DISTINCT FROM c.last_name_norm
                                THEN 'last_name: ' || c.db_last_name || ' -> ' || c.last_name_norm END,
                            CASE WHEN c.db_role IS DISTINCT FROM c.role_norm
                                THEN 'role: ' || c.db_role || ' -> ' || c.role_norm END,
                            CASE WHEN c.db_starts_at IS DISTINCT FROM c.starts_at_utc
                                THEN 'starts_at changed' END,
                            CASE WHEN c.db_ends_at IS DISTINCT FROM c.ends_at_utc
                                THEN 'ends_at changed' END,
                            CASE WHEN c.db_status IS DISTINCT FROM c.status_norm
                                THEN 'status: ' || c.db_status || ' -> ' || c.status_norm END
                        )
                        ELSE 'No changes'
                    END AS computed_detail,
                    CASE
                        WHEN c.enrolment_id IS NOT NULL THEN jsonb_build_object(
                            'first_name', c.db_first_name,
                            'last_name', c.db_last_name,
                            'applies_user_name', COALESCE(
                                c.user_rank = 1 AND c.source_updated_at_utc >= c.db_user_updated_at,
                                FALSE
                            ),
                            'role', c.db_role,
                            'starts_at', to_char(c.db_starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                            'ends_at', to_char(c.db_ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
                            'status', c.db_status,
                            'source_updated_at', to_char(c.db_enrolment_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                        )
                        ELSE NULL
                    END AS prev_state
                FROM candidates AS c
            )
            UPDATE {$table} AS s
            SET action = ev.computed_action,
                reason = ev.computed_reason,
                detail = ev.computed_detail,
                previous_state = ev.prev_state
            FROM evaluated AS ev
            WHERE s.batch_id = :batch_id_upd
              AND s.line_number = ev.line_number
            SQL;

        $stmt = $this->pdo->prepare($diffSql);
        $stmt->execute([
            ':batch_id_cte' => $batchId,
            ':batch_id_upd' => $batchId,
        ]);
    }

    private function applyFromStaging(string $table, string $batchId): void
    {
        $this->assertStagingTable($table);

        // 1. Insert missing courses.
        $coursesSql = <<<SQL
            INSERT INTO courses (code)
            SELECT DISTINCT s.course_code_norm
            FROM {$table} AS s
            WHERE s.batch_id = :batch_id
              AND s.action IN ('create', 'update')
            ON CONFLICT (code) DO NOTHING
            SQL;
        $this->pdo->prepare($coursesSql)->execute([':batch_id' => $batchId]);

        // 2. Upsert users (rank across create/update/unchanged, then only write create/update winners).
        $usersSql = <<<SQL
            WITH user_winners AS (
                SELECT DISTINCT ON (s.email_norm)
                    s.email_norm,
                    s.first_name_norm,
                    s.last_name_norm,
                    s.source_updated_at_utc,
                    s.action
                FROM {$table} AS s
                WHERE s.batch_id = :batch_id
                  AND s.action IN ('create', 'update', 'unchanged')
                ORDER BY s.email_norm, s.source_updated_at_utc DESC, s.line_number ASC
            )
            INSERT INTO users (email, first_name, last_name, source_updated_at)
            SELECT
                w.email_norm,
                w.first_name_norm,
                w.last_name_norm,
                w.source_updated_at_utc
            FROM user_winners AS w
            WHERE w.action IN ('create', 'update')
            ON CONFLICT (email) DO UPDATE
            SET first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = NOW()
            WHERE EXCLUDED.source_updated_at >= users.source_updated_at
              AND (
                  users.first_name IS DISTINCT FROM EXCLUDED.first_name
                  OR users.last_name IS DISTINCT FROM EXCLUDED.last_name
                  OR EXCLUDED.source_updated_at > users.source_updated_at
              )
            SQL;
        $this->pdo->prepare($usersSql)->execute([':batch_id' => $batchId]);
       
        // 3. Upsert enrolments guarded by source_updated_at.
        $enrolmentsSql = <<<SQL
            INSERT INTO enrolments (
                user_id, course_id, role, starts_at, ends_at, status, source_updated_at
            )
            SELECT
                u.id,
                c.id,
                s.role_norm,
                s.starts_at_utc,
                s.ends_at_utc,
                s.status_norm,
                s.source_updated_at_utc
            FROM {$table} AS s
            INNER JOIN users AS u ON u.email = s.email_norm
            INNER JOIN courses AS c ON c.code = s.course_code_norm
            WHERE s.batch_id = :batch_id
              AND s.action IN ('create', 'update')
            ON CONFLICT (user_id, course_id) DO UPDATE
            SET role = EXCLUDED.role,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = NOW()
            WHERE EXCLUDED.source_updated_at >= enrolments.source_updated_at
              AND (
                  enrolments.role IS DISTINCT FROM EXCLUDED.role
                  OR enrolments.starts_at IS DISTINCT FROM EXCLUDED.starts_at
                  OR enrolments.ends_at IS DISTINCT FROM EXCLUDED.ends_at
                  OR enrolments.status IS DISTINCT FROM EXCLUDED.status
                  OR EXCLUDED.source_updated_at > enrolments.source_updated_at
              )
            SQL;
        $this->pdo->prepare($enrolmentsSql)->execute([':batch_id' => $batchId]);
    }

    private function summarizeStaging(
        string $table,
        string $batchId,
        bool $dryRun,
        ?string $batchIdOut = null,
        ?string $previewToken = null,
        ?string $status = null,
    ): ImportSummary {
        $this->assertStagingTable($table);

        $sql = <<<SQL
            SELECT
                COUNT(*) AS total_rows,
                COUNT(*) FILTER (WHERE action = 'create') AS created_count,
                COUNT(*) FILTER (WHERE action = 'update') AS updated_count,
                COUNT(*) FILTER (WHERE action = 'unchanged') AS unchanged_count,
                COUNT(*) FILTER (WHERE action = 'skip') AS skipped_count,
                COUNT(*) FILTER (WHERE action = 'conflict') AS conflict_count
            FROM {$table}
            WHERE batch_id = :batch_id
            SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':batch_id' => $batchId]);
        $row = $stmt->fetch();

        return new ImportSummary(
            totalRows: (int) ($row['total_rows'] ?? 0),
            created: (int) ($row['created_count'] ?? 0),
            updated: (int) ($row['updated_count'] ?? 0),
            unchanged: (int) ($row['unchanged_count'] ?? 0),
            skipped: (int) ($row['skipped_count'] ?? 0),
            conflicts: (int) ($row['conflict_count'] ?? 0),
            dryRun: $dryRun,
            batchId: $batchIdOut,
            previewToken: $previewToken,
            status: $status,
        );
    }

    private function persistBatchCounts(
        string $batchId,
        ImportSummary $summary,
        string $status,
        bool $markApplied,
    ): void {
        $appliedExpr = $markApplied ? 'NOW()' : 'applied_at';
        $sql = <<<SQL
            UPDATE import_batches
            SET status = :status,
                total_rows = :total_rows,
                created_count = :created_count,
                updated_count = :updated_count,
                unchanged_count = :unchanged_count,
                skipped_count = :skipped_count,
                conflict_count = :conflict_count,
                applied_at = {$appliedExpr}
            WHERE id = :id
            SQL;

        $this->pdo->prepare($sql)->execute([
            ':status' => $status,
            ':total_rows' => $summary->totalRows,
            ':created_count' => $summary->created,
            ':updated_count' => $summary->updated,
            ':unchanged_count' => $summary->unchanged,
            ':skipped_count' => $summary->skipped,
            ':conflict_count' => $summary->conflicts,
            ':id' => $batchId,
        ]);
    }

    /**
     * @param callable(list<array{line_number:int,action:string,reason:string,detail:?string}>): void $onRowChunk
     */
    private function streamClassifiedRows(string $table, string $batchId, callable $onRowChunk): void
    {
        $this->assertStagingTable($table);

        $stmt = $this->pdo->prepare(
            "SELECT line_number, action, reason, detail
             FROM {$table}
             WHERE batch_id = :batch_id
               AND line_number > :last_line
             ORDER BY line_number ASC
             LIMIT :chunk_size"
        );

        $lastLine = 0;

        while (true) {
            $stmt->bindValue(':batch_id', $batchId, PDO::PARAM_STR);
            $stmt->bindValue(':last_line', $lastLine, PDO::PARAM_INT);
            $stmt->bindValue(':chunk_size', self::STREAM_READ_CHUNK_SIZE, PDO::PARAM_INT);
            $stmt->execute();

            $chunk = $stmt->fetchAll();
            if ($chunk === []) {
                break;
            }

            $normalized = [];
            foreach ($chunk as $item) {
                $line = (int) $item['line_number'];
                $normalized[] = [
                    'line_number' => $line,
                    'action' => (string) $item['action'],
                    'reason' => (string) $item['reason'],
                    'detail' => $item['detail'] !== null ? (string) $item['detail'] : null,
                ];
                $lastLine = $line;
            }

            $onRowChunk($normalized);
        }
    }

    private function assertStagingTable(string $table): void
    {
        if ($table !== self::PERSISTENT_STAGING_TABLE && $table !== self::TEMP_STAGING_TABLE) {
            throw new ImportException('Invalid staging table reference.');
        }
    }

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

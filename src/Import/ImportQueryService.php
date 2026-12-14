<?php

declare(strict_types=1);

namespace App\Import;

use PDO;

final class ImportQueryService
{
    private const int REJECTS_CHUNK_SIZE = 2000;

    public function __construct(
        private readonly PDO $pdo,
    ) {
        
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getBatchSummary(string $batchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, filename, file_sha256, preview_token, status, total_rows,
                    created_count, updated_count, unchanged_count, skipped_count,
                    conflict_count,
                    to_char(created_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS created_at,
                    to_char(applied_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS applied_at
             FROM import_batches
             WHERE id = :id'
        );
        $stmt->execute([':id' => $batchId]);
        $batch = $stmt->fetch();

        if (!is_array($batch)) {
            return null;
        }

        $reasonStmt = $this->pdo->prepare(
            'SELECT action, reason, COUNT(*) AS row_count
             FROM import_staging_rows
             WHERE batch_id = :batch_id
             GROUP BY action, reason
             ORDER BY action ASC, reason ASC'
        );
        $reasonStmt->execute([':batch_id' => $batchId]);
        $reasonBreakdown = [];

        foreach ($reasonStmt->fetchAll() as $row) {
            $reasonBreakdown[] = [
                'action' => (string) $row['action'],
                'reason' => (string) $row['reason'],
                'count' => (int) $row['row_count'],
            ];
        }

        return [
            'batch_id' => (string) $batch['id'],
            'filename' => (string) $batch['filename'],
            'file_sha256' => (string) $batch['file_sha256'],
            'preview_token' => (string) $batch['preview_token'],
            'status' => (string) $batch['status'],
            'total_rows' => (int) $batch['total_rows'],
            'counts' => [
                'create' => (int) $batch['created_count'],
                'update' => (int) $batch['updated_count'],
                'unchanged' => (int) $batch['unchanged_count'],
                'skip' => (int) $batch['skipped_count'],
                'conflict' => (int) $batch['conflict_count'],
            ],
            'reason_breakdown' => $reasonBreakdown,
            'created_at' => (string) $batch['created_at'],
            'applied_at' => $batch['applied_at'] !== null ? (string) $batch['applied_at'] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPreviewRows(
        string $batchId,
        ?string $action = null,
        ?string $reason = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 50,
    ): ?array {
        if (!$this->batchExists($batchId)) {
            return null;
        }

        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = ['batch_id = :batch_id'];
        $params = [':batch_id' => $batchId];

        if ($action !== null && $action !== '') {
            $where[] = 'action = :action';
            $params[':action'] = $action;
        }

        if ($reason !== null && $reason !== '') {
            $where[] = 'reason = :reason';
            $params[':reason'] = $reason;
        }

        if ($search !== null && trim($search) !== '') {
            $where[] = '(email_norm ILIKE :search_email OR course_code_norm ILIKE :search_course OR raw_row::text ILIKE :search_raw)';
            $like = '%' . trim($search) . '%';
            $params[':search_email'] = $like;
            $params[':search_course'] = $like;
            $params[':search_raw'] = $like;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM import_staging_rows WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $rowsSql = <<<SQL
            SELECT
                line_number,
                raw_row,
                email_norm,
                first_name_norm,
                last_name_norm,
                course_code_norm,
                role_norm,
                to_char(starts_at_utc AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS starts_at_utc,
                to_char(ends_at_utc AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS ends_at_utc,
                status_norm,
                to_char(source_updated_at_utc AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS source_updated_at_utc,
                action,
                reason,
                detail,
                previous_state
            FROM import_staging_rows
            WHERE {$whereSql}
            ORDER BY line_number ASC
            LIMIT :limit OFFSET :offset
            SQL;

        $rowsStmt = $this->pdo->prepare($rowsSql);
        foreach ($params as $key => $value) {
            $rowsStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $rowsStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $rowsStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $rowsStmt->execute();

        $items = [];
        foreach ($rowsStmt->fetchAll() as $row) {
            $rawRow = json_decode((string) $row['raw_row'], true, 512, JSON_THROW_ON_ERROR);
            $prevState = $row['previous_state'] !== null
                ? json_decode((string) $row['previous_state'], true, 512, JSON_THROW_ON_ERROR)
                : null;

            $items[] = [
                'line' => (int) $row['line_number'],
                'action' => (string) $row['action'],
                'reason' => (string) $row['reason'],
                'detail' => $row['detail'] !== null ? (string) $row['detail'] : null,
                'raw' => is_array($rawRow) ? $rawRow : [],
                'normalized' => [
                    'email' => $row['email_norm'],
                    'first_name' => $row['first_name_norm'],
                    'last_name' => $row['last_name_norm'],
                    'course_code' => $row['course_code_norm'],
                    'role' => $row['role_norm'],
                    'starts_at_utc' => $row['starts_at_utc'],
                    'ends_at_utc' => $row['ends_at_utc'],
                    'status' => $row['status_norm'],
                    'source_updated_at_utc' => $row['source_updated_at_utc'],
                ],
                'previous_state' => is_array($prevState) ? $prevState : null,
            ];
        }

        return [
            'batch_id' => $batchId,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 0,
            'items' => $items,
        ];
    }

    /**
     * Streams rejected rows (skip + conflict) as CSV to the given stream resource.
     *
     * @param resource $output
     */
    public function writeRejectsCsv(string $batchId, mixed $output): bool
    {
        $batchStmt = $this->pdo->prepare('SELECT headers FROM import_batches WHERE id = :id');
        $batchStmt->execute([':id' => $batchId]);
        $headersJson = $batchStmt->fetchColumn();

        if ($headersJson === false) {
            return false;
        }

        /** @var list<string> $originalHeaders */
        $originalHeaders = json_decode((string) $headersJson, true, 512, JSON_THROW_ON_ERROR);
        $csvHeader = array_merge($originalHeaders, ['line_number', 'action', 'reason', 'detail']);
        fputcsv($output, $csvHeader, ',', '"', '');

        $stmt = $this->pdo->prepare(
            "SELECT line_number, raw_row, action, reason, detail
             FROM import_staging_rows
             WHERE batch_id = :batch_id
               AND action IN ('skip', 'conflict')
               AND line_number > :last_line
             ORDER BY line_number ASC
             LIMIT :chunk_size"
        );

        $lastLine = 0;

        while (true) {
            $stmt->bindValue(':batch_id', $batchId, PDO::PARAM_STR);
            $stmt->bindValue(':last_line', $lastLine, PDO::PARAM_INT);
            $stmt->bindValue(':chunk_size', self::REJECTS_CHUNK_SIZE, PDO::PARAM_INT);
            $stmt->execute();

            $chunk = $stmt->fetchAll();
            if ($chunk === []) {
                break;
            }

            foreach ($chunk as $row) {
                $line = (int) $row['line_number'];
                $decoded = json_decode((string) $row['raw_row'], true, 512, JSON_THROW_ON_ERROR);
                $rawMap = is_array($decoded) ? $decoded : [];

                $lineValues = [];
                foreach ($originalHeaders as $header) {
                    $lineValues[] = isset($rawMap[$header]) ? (string) $rawMap[$header] : '';
                }

                $lineValues[] = (string) $line;
                $lineValues[] = (string) $row['action'];
                $lineValues[] = (string) $row['reason'];
                $lineValues[] = $row['detail'] !== null ? (string) $row['detail'] : '';

                fputcsv($output, $lineValues, ',', '"', '');
                $lastLine = $line;
            }
        }

        return true;
    }

    public function batchExists(string $batchId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM import_batches WHERE id = :id');
        $stmt->execute([':id' => $batchId]);

        return $stmt->fetchColumn() !== false;
    }
}

<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\Action;
use App\Import\CsvParseException;
use App\Import\ImportEngine;
use App\Import\ImportException;
use App\Import\ImportQueryService;
use App\Import\Reason;
use PDOException;
use Throwable;

final class ImportController
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly ImportEngine $engine,
        private readonly ImportQueryService $queryService,
    ) {
        
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path, '/') ?: '/';

        if ($method === 'OPTIONS') {
            return HttpResponse::noContent();
        }

        if ($method === 'GET' && $path === '/api/health') {
            return HttpResponse::json(200, ['status' => 'ok']);
        }

        if ($method === 'POST' && $path === '/api/imports') {
            return $this->handleUploadPreview($request);
        }

        if (preg_match('#^/api/imports/([^/]+)$#', $path, $m) === 1 && $method === 'GET') {
            return $this->handleGetBatch($m[1]);
        }

        if (preg_match('#^/api/imports/([^/]+)/rows$#', $path, $m) === 1 && $method === 'GET') {
            return $this->handleGetRows($m[1], $request->query);
        }

        if (preg_match('#^/api/imports/([^/]+)/apply$#', $path, $m) === 1 && $method === 'POST') {
            return $this->handleApply($m[1], $request->rawBody);
        }

        if (preg_match('#^/api/imports/([^/]+)/rejects\.csv$#', $path, $m) === 1 && $method === 'GET') {
            return $this->handleRejectsCsv($m[1]);
        }

        return HttpResponse::json(404, ['error' => 'Endpoint not found.']);
    }

    private function handleUploadPreview(HttpRequest $request): HttpResponse
    {
        $file = $request->uploadedFile;
        if ($file === null) {
            return HttpResponse::json(400, ['error' => 'Missing uploaded CSV file in form field "file".']);
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return HttpResponse::json(400, ['error' => $this->uploadErrorMessage($file['error'])]);
        }

        $originalName = basename($file['name'] !== '' ? $file['name'] : 'upload.csv');

        try {
            $summary = $this->engine->previewPersistent($file['tmp_name'], $originalName);
            $fullSummary = $this->queryService->getBatchSummary((string) $summary->batchId);

            return HttpResponse::json(201, $fullSummary ?? $summary->toArray());
        } catch (CsvParseException $e) {
            return HttpResponse::json(422, ['error' => $e->getMessage()]);
        } catch (PDOException) {
            return HttpResponse::json(500, ['error' => 'Database error while processing import preview.']);
        } catch (Throwable) {
            return HttpResponse::json(500, ['error' => 'Unexpected error while processing import preview.']);
        }
    }

    private function handleGetBatch(string $batchId): HttpResponse
    {
        if (!$this->isValidUuid($batchId)) {
            return HttpResponse::json(400, ['error' => 'Invalid batch ID format.']);
        }

        try {
            $summary = $this->queryService->getBatchSummary($batchId);
        } catch (PDOException) {
            return HttpResponse::json(500, ['error' => 'Database error while fetching import batch.']);
        }

        if ($summary === null) {
            return HttpResponse::json(404, ['error' => 'Import batch not found.']);
        }

        return HttpResponse::json(200, $summary);
    }

    /**
     * @param array<string, string> $query
     */
    private function handleGetRows(string $batchId, array $query): HttpResponse
    {
        if (!$this->isValidUuid($batchId)) {
            return HttpResponse::json(400, ['error' => 'Invalid batch ID format.']);
        }

        $action = isset($query['action']) && $query['action'] !== '' ? $query['action'] : null;
        if ($action !== null && Action::tryFrom($action) === null) {
            return HttpResponse::json(400, ['error' => sprintf('Invalid action filter "%s".', $action)]);
        }

        $reason = isset($query['reason']) && $query['reason'] !== '' ? $query['reason'] : null;
        if ($reason !== null && Reason::tryFrom($reason) === null) {
            return HttpResponse::json(400, ['error' => sprintf('Invalid reason filter "%s".', $reason)]);
        }

        $search = $query['search'] ?? null;
        $page = isset($query['page']) && ctype_digit($query['page']) ? (int) $query['page'] : 1;
        $perPage = isset($query['per_page']) && ctype_digit($query['per_page']) ? (int) $query['per_page'] : 50;

        try {
            $result = $this->queryService->getPreviewRows(
                batchId: $batchId,
                action: $action,
                reason: $reason,
                search: $search,
                page: $page,
                perPage: $perPage,
            );
        } catch (PDOException) {
            return HttpResponse::json(500, ['error' => 'Database error while fetching preview rows.']);
        }

        if ($result === null) {
            return HttpResponse::json(404, ['error' => 'Import batch not found.']);
        }

        return HttpResponse::json(200, $result);
    }

    private function handleApply(string $batchId, string $rawBody): HttpResponse
    {
        if (!$this->isValidUuid($batchId)) {
            return HttpResponse::json(400, ['error' => 'Invalid batch ID format.']);
        }

        $previewToken = null;
        if (trim($rawBody) !== '') {
            try {
                $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return HttpResponse::json(400, ['error' => 'Request body must be valid JSON.']);
            }

            if (is_array($decoded) && array_key_exists('preview_token', $decoded)) {
                if (!is_string($decoded['preview_token'])) {
                    return HttpResponse::json(400, ['error' => 'Field "preview_token" must be a string.']);
                }
                $previewToken = $decoded['preview_token'];
            }
        }

        try {
            $this->engine->applyPersistent($batchId, $previewToken);
            $summary = $this->queryService->getBatchSummary($batchId);

            return HttpResponse::json(200, $summary ?? ['batch_id' => $batchId, 'status' => 'applied']);
        } catch (ImportException $e) {
            $code = str_contains(strtolower($e->getMessage()), 'not found') ? 404 : 400;
            return HttpResponse::json($code, ['error' => $e->getMessage()]);
        } catch (PDOException) {
            return HttpResponse::json(500, ['error' => 'Database error while applying import.']);
        } catch (Throwable) {
            return HttpResponse::json(500, ['error' => 'Unexpected error while applying import.']);
        }
    }

    private function handleRejectsCsv(string $batchId): HttpResponse
    {
        if (!$this->isValidUuid($batchId)) {
            return HttpResponse::json(400, ['error' => 'Invalid batch ID format.']);
        }

        try {
            $exists = $this->queryService->batchExists($batchId);
        } catch (PDOException) {
            return HttpResponse::json(500, ['error' => 'Database error while preparing rejects export.']);
        }

        if (!$exists) {
            return HttpResponse::json(404, ['error' => 'Import batch not found.']);
        }

        $queryService = $this->queryService;

        return HttpResponse::csvStream('rejects.csv', static function ($output) use ($queryService, $batchId): void {
            $queryService->writeRejectsCsv($batchId, $output);
        });
    }

    private function isValidUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, $value) === 1;
    }

    private function uploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds the maximum allowed size (64 MB).',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            default => sprintf('File upload failed with error code %d.', $errorCode),
        };
    }
}

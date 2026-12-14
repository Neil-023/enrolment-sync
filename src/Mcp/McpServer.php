<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Import\CsvParseException;
use App\Import\ImportEngine;
use App\Import\ImportException;
use App\Import\ImportQueryService;
use Throwable;

final class McpServer
{
    private const string PROTOCOL_VERSION = '2024-11-05';
    private const string SERVER_NAME = 'enrolment-sync-mcp';
    private const string SERVER_VERSION = '1.0.0';

    /**
     * @param resource $stdin
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private readonly ImportEngine $engine,
        private readonly ImportQueryService $queryService,
        private readonly mixed $stdin,
        private readonly mixed $stdout,
        private readonly mixed $stderr,
    ) {}

    public function run(): void
    {
        while (($line = fgets($this->stdin)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            try {
                $message = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $this->sendError(null, -32700, 'Parse error: invalid JSON.');
                continue;
            }

            if (!is_array($message) || array_is_list($message)) {
                $this->sendError(null, -32600, 'Invalid Request: expected JSON object.');
                continue;
            }

            $response = $this->handleMessage($message);
            if ($response !== null) {
                $this->writeMessage($response);
            }
        }
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public function handleMessage(array $message): ?array
    {
        $hasId = array_key_exists('id', $message);
        $id = $hasId ? $message['id'] : null;
        $method = $message['method'] ?? null;

        if (!is_string($method) || $method === '') {
            return $hasId ? $this->buildError($id, -32600, 'Invalid Request: missing method.') : null;
        }

        // Notifications carry no id and must not receive a JSON-RPC response.
        if (!$hasId) {
            return null;
        }

        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        return match ($method) {
            'initialize' => $this->buildResult($id, [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => [
                    'tools' => (object) [],
                ],
                'serverInfo' => [
                    'name' => self::SERVER_NAME,
                    'version' => self::SERVER_VERSION,
                ],
            ]),
            'ping' => $this->buildResult($id, (object) []),
            'tools/list' => $this->buildResult($id, [
                'tools' => $this->toolDefinitions(),
            ]),
            'tools/call' => $this->handleToolCall($id, $params),
            default => $this->buildError($id, -32601, sprintf('Method not found: "%s".', $method)),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Parse, validate, and diff a CSV enrolment file against PostgreSQL without modifying enrolment data. Returns summary counts, sample issues, and a preview_token required by apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV enrolment file to preview.',
                        ],
                    ],
                    'required' => ['file'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previously previewed CSV enrolment file to PostgreSQL. Refuses to run unless given the exact preview_token issued by preview_import for the same unmodified file.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV enrolment file that was previewed.',
                        ],
                        'preview_token' => [
                            'type' => 'string',
                            'description' => 'Token issued by preview_import for this exact file.',
                        ],
                    ],
                    'required' => ['file', 'preview_token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolCall(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        if (!is_string($name)) {
            return $this->buildError($id, -32602, 'Invalid params: missing tool name.');
        }

        return match ($name) {
            'preview_import' => $this->buildResult($id, $this->callPreviewImport($arguments)),
            'apply_import' => $this->buildResult($id, $this->callApplyImport($arguments)),
            default => $this->buildError($id, -32602, sprintf('Unknown tool: "%s".', $name)),
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callPreviewImport(array $arguments): array
    {
        $file = $arguments['file'] ?? null;
        if (!is_string($file) || trim($file) === '') {
            return $this->toolError('Missing required argument "file".');
        }

        try {
            $summary = $this->engine->previewPersistent($file, basename($file));
            $batchId = (string) $summary->batchId;
            $fullSummary = $this->queryService->getBatchSummary($batchId);
            $sampleSkips = $this->queryService->getPreviewRows($batchId, action: 'skip', page: 1, perPage: 10);
            $sampleConflicts = $this->queryService->getPreviewRows($batchId, action: 'conflict', page: 1, perPage: 10);

            $payload = [
                'summary' => $fullSummary ?? $summary->toArray(),
                'sample_skips' => $sampleSkips['items'] ?? [],
                'sample_conflicts' => $sampleConflicts['items'] ?? [],
                'next_step' => 'Review the summary and issues above, then call apply_import with both "file" and this "preview_token".',
            ];

            return $this->toolSuccess($payload);
        } catch (CsvParseException | ImportException $e) {
            return $this->toolError($e->getMessage());
        } catch (Throwable $e) {
            fwrite($this->stderr, sprintf("[mcp] preview_import error: %s\n", $e->getMessage()));
            return $this->toolError('Failed to preview import due to an internal error.');
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callApplyImport(array $arguments): array
    {
        $file = $arguments['file'] ?? null;
        $previewToken = $arguments['preview_token'] ?? null;

        if (!is_string($file) || trim($file) === '') {
            return $this->toolError('Refused: missing required argument "file".');
        }

        if (!is_string($previewToken) || trim($previewToken) === '') {
            return $this->toolError(
                'Refused: missing required argument "preview_token". Run preview_import first.'
            );
        }

        try {
            $summary = $this->engine->applyByPreviewToken($file, $previewToken);
            $fullSummary = $this->queryService->getBatchSummary((string) $summary->batchId);

            return $this->toolSuccess([
                'applied' => true,
                'summary' => $fullSummary ?? $summary->toArray(),
            ]);
        } catch (ImportException $e) {
            return $this->toolError($e->getMessage());
        } catch (Throwable $e) {
            fwrite($this->stderr, sprintf("[mcp] apply_import error: %s\n", $e->getMessage()));
            return $this->toolError('Failed to apply import due to an internal error.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function toolSuccess(array $payload): array
    {
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
                ],
            ],
            'isError' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolError(string $message): array
    {
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $message,
                ],
            ],
            'isError' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildResult(mixed $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildError(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    private function sendError(mixed $id, int $code, string $message): void
    {
        $this->writeMessage($this->buildError($id, $code, $message));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeMessage(array $payload): void
    {
        fwrite($this->stdout, json_encode($payload, JSON_THROW_ON_ERROR) . "\n");
        fflush($this->stdout);
    }
}

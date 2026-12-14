<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config\ConnectionFactory;
use App\Config\DatabaseConfig;
use App\Import\CsvRowParser;
use App\Import\ImportEngine;
use App\Import\ImportQueryService;
use App\Import\RowNormalizer;
use App\Import\RowValidator;
use App\Mcp\McpServer;
use App\Schema\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $config = DatabaseConfig::fromEnvironment(getenv());
        $this->pdo = (new ConnectionFactory())->create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->truncateAllTables();
    }

    protected function tearDown(): void
    {
        $this->truncateAllTables();
    }

    public function testInitializeAndListTools(): void
    {
        $responses = $this->runSession([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ]);

        // Notification must not produce a response, so exactly 2 responses.
        self::assertCount(2, $responses);
        self::assertSame('enrolment-sync-mcp', $responses[0]['result']['serverInfo']['name']);

        $toolNames = array_column($responses[1]['result']['tools'], 'name');
        self::assertSame(['preview_import', 'apply_import'], $toolNames);
    }

    public function testApplyRefusesMissingOrUnknownTokenWithoutModifyingDatabase(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        $responses = $this->runSession([
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'apply_import',
                    'arguments' => ['file' => $samplePath],
                ],
            ],
            [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'apply_import',
                    'arguments' => [
                        'file' => $samplePath,
                        'preview_token' => 'not-a-real-token',
                    ],
                ],
            ],
        ]);

        self::assertTrue($responses[0]['result']['isError']);
        self::assertStringContainsString('preview_token', $responses[0]['result']['content'][0]['text']);

        self::assertTrue($responses[1]['result']['isError']);
        self::assertStringContainsString('unknown preview_token', $responses[1]['result']['content'][0]['text']);

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    public function testApplyRefusesTokenIssuedForDifferentOrModifiedFile(): void
    {
        $tmpCsv = tempnam(sys_get_temp_dir(), 'mcp_mod_');
        self::assertIsString($tmpCsv);

        try {
            $original = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
                . "a@example.com,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
            file_put_contents($tmpCsv, $original);

            $previewResponses = $this->runSession([
                [
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => 'tools/call',
                    'params' => [
                        'name' => 'preview_import',
                        'arguments' => ['file' => $tmpCsv],
                    ],
                ],
            ]);

            self::assertFalse($previewResponses[0]['result']['isError']);
            /** @var array<string, mixed> $previewBody */
            $previewBody = json_decode($previewResponses[0]['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
            $token = (string) $previewBody['summary']['preview_token'];

            // Tamper with the file after previewing.
            file_put_contents(
                $tmpCsv,
                $original . "b@example.com,John,Smith,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
            );

            $applyResponses = $this->runSession([
                [
                    'jsonrpc' => '2.0',
                    'id' => 2,
                    'method' => 'tools/call',
                    'params' => [
                        'name' => 'apply_import',
                        'arguments' => [
                            'file' => $tmpCsv,
                            'preview_token' => $token,
                        ],
                    ],
                ],
            ]);

            self::assertTrue($applyResponses[0]['result']['isError']);
            self::assertStringContainsString('not issued for this file', $applyResponses[0]['result']['content'][0]['text']);
            self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function testPreviewThenApplySucceedsWithMatchingTokenAndFile(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        $previewResponses = $this->runSession([
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'preview_import',
                    'arguments' => ['file' => $samplePath],
                ],
            ],
        ]);

        self::assertFalse($previewResponses[0]['result']['isError']);
        /** @var array<string, mixed> $previewBody */
        $previewBody = json_decode($previewResponses[0]['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $token = (string) $previewBody['summary']['preview_token'];
        self::assertSame(32, $previewBody['summary']['counts']['create']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $applyResponses = $this->runSession([
            [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'apply_import',
                    'arguments' => [
                        'file' => $samplePath,
                        'preview_token' => $token,
                    ],
                ],
            ],
        ]);

        self::assertFalse($applyResponses[0]['result']['isError']);
        /** @var array<string, mixed> $applyBody */
        $applyBody = json_decode($applyResponses[0]['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($applyBody['applied']);
        self::assertSame('applied', $applyBody['summary']['status']);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    /**
     * @param list<array<string, mixed>> $requests
     * @return list<array<string, mixed>>
     */
    private function runSession(array $requests): array
    {
        $stdin = fopen('php://memory', 'r+');
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdin);
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        foreach ($requests as $req) {
            fwrite($stdin, json_encode($req, JSON_THROW_ON_ERROR) . "\n");
        }
        rewind($stdin);

        $engine = new ImportEngine(
            pdo: $this->pdo,
            parser: new CsvRowParser(),
            validator: new RowValidator(new RowNormalizer()),
        );

        $server = new McpServer(
            engine: $engine,
            queryService: new ImportQueryService($this->pdo),
            stdin: $stdin,
            stdout: $stdout,
            stderr: $stderr,
        );

        $server->run();

        rewind($stdout);
        $rawOut = trim((string) stream_get_contents($stdout));
        fclose($stdin);
        fclose($stdout);
        fclose($stderr);

        if ($rawOut === '') {
            return [];
        }

        $decoded = [];
        foreach (explode("\n", $rawOut) as $line) {
            /** @var array<string, mixed> $msg */
            $msg = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $decoded[] = $msg;
        }

        return $decoded;
    }

    private function truncateAllTables(): void
    {
        $this->pdo->exec('TRUNCATE TABLE import_staging_rows, import_batches, enrolments, users, courses RESTART IDENTITY CASCADE');
    }
}

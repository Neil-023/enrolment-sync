<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config\ConnectionFactory;
use App\Config\DatabaseConfig;
use App\Http\HttpRequest;
use App\Http\ImportController;
use App\Import\CsvRowParser;
use App\Import\ImportEngine;
use App\Import\ImportQueryService;
use App\Import\RowNormalizer;
use App\Import\RowValidator;
use App\Schema\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class HttpApiTest extends TestCase
{
    private PDO $pdo;
    private ImportController $controller;

    protected function setUp(): void
    {
        $config = DatabaseConfig::fromEnvironment(getenv());
        $this->pdo = (new ConnectionFactory())->create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->truncateAllTables();

        $engine = new ImportEngine(
            pdo: $this->pdo,
            parser: new CsvRowParser(),
            validator: new RowValidator(new RowNormalizer()),
        );

        $this->controller = new ImportController(
            engine: $engine,
            queryService: new ImportQueryService($this->pdo),
        );
    }

    protected function tearDown(): void
    {
        $this->truncateAllTables();
    }

    public function testUploadPreviewFilterRejectsAndApplyWorkflow(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        // 1. Upload & preview
        $uploadRes = $this->controller->handle(new HttpRequest(
            method: 'POST',
            path: '/api/imports',
            uploadedFile: [
                'name' => 'enrolments_sample.csv',
                'tmp_name' => $samplePath,
                'error' => UPLOAD_ERR_OK,
            ],
        ));

        self::assertSame(201, $uploadRes->statusCode);
        /** @var array<string, mixed> $batch */
        $batch = json_decode($uploadRes->body, true, 512, JSON_THROW_ON_ERROR);
        $batchId = (string) $batch['batch_id'];
        $previewToken = (string) $batch['preview_token'];

        self::assertSame('previewed', $batch['status']);
        self::assertSame(36, $batch['total_rows']);
        self::assertSame(32, $batch['counts']['create']);
        self::assertSame(2, $batch['counts']['skip']);
        self::assertSame(2, $batch['counts']['conflict']);

        // Preview must not have written enrolments yet
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // 2. Filter preview rows by action=conflict
        $rowsRes = $this->controller->handle(new HttpRequest(
            method: 'GET',
            path: "/api/imports/{$batchId}/rows",
            query: ['action' => 'conflict', 'page' => '1', 'per_page' => '10'],
        ));
        self::assertSame(200, $rowsRes->statusCode);
        /** @var array<string, mixed> $rowsPayload */
        $rowsPayload = json_decode($rowsRes->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $rowsPayload['total']);
        self::assertSame(15, $rowsPayload['items'][0]['line']);
        self::assertSame(16, $rowsPayload['items'][1]['line']);

        // 3. Download rejects.csv (2 skips + 2 conflicts = 4 data rows + 1 header)
        $rejectsRes = $this->controller->handle(new HttpRequest(
            method: 'GET',
            path: "/api/imports/{$batchId}/rejects.csv",
        ));
        self::assertSame(200, $rejectsRes->statusCode);
        self::assertNotNull($rejectsRes->streamWriter);

        $mem = fopen('php://memory', 'r+');
        self::assertIsResource($mem);
        ($rejectsRes->streamWriter)($mem);
        rewind($mem);
        $csvText = (string) stream_get_contents($mem);
        fclose($mem);

        $csvLines = array_values(array_filter(explode("\n", trim($csvText)), static fn (string $l): bool => $l !== ''));
        self::assertCount(5, $csvLines);
        self::assertStringContainsString('line_number,action,reason,detail', $csvLines[0]);
        self::assertStringContainsString('invalid_email', $csvText);
        self::assertStringContainsString('role_conflict_in_file', $csvText);

        // 4. Reject mismatched preview token
        $badTokenRes = $this->controller->handle(new HttpRequest(
            method: 'POST',
            path: "/api/imports/{$batchId}/apply",
            rawBody: json_encode(['preview_token' => 'wrong-token'], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(400, $badTokenRes->statusCode);

        // 5. Apply with valid token
        $applyRes = $this->controller->handle(new HttpRequest(
            method: 'POST',
            path: "/api/imports/{$batchId}/apply",
            rawBody: json_encode(['preview_token' => $previewToken], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $applyRes->statusCode);
        /** @var array<string, mixed> $applied */
        $applied = json_decode($applyRes->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('applied', $applied['status']);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // 6. Re-applying the same batch is idempotent
        $reApplyRes = $this->controller->handle(new HttpRequest(
            method: 'POST',
            path: "/api/imports/{$batchId}/apply",
            rawBody: json_encode(['preview_token' => $previewToken], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $reApplyRes->statusCode);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    public function testReturnsCleanErrorsForInvalidInputs(): void
    {
        $missingFile = $this->controller->handle(new HttpRequest('POST', '/api/imports'));
        self::assertSame(400, $missingFile->statusCode);

        $badUuid = $this->controller->handle(new HttpRequest('GET', '/api/imports/not-a-uuid'));
        self::assertSame(400, $badUuid->statusCode);

        $notFound = $this->controller->handle(new HttpRequest('GET', '/api/imports/00000000-0000-4000-8000-000000000000'));
        self::assertSame(404, $notFound->statusCode);

        $tmpBadCsv = tempnam(sys_get_temp_dir(), 'bad_csv_');
        self::assertIsString($tmpBadCsv);
        file_put_contents($tmpBadCsv, "only_one_column\nhello\n");

        try {
            $unprocessable = $this->controller->handle(new HttpRequest(
                method: 'POST',
                path: '/api/imports',
                uploadedFile: [
                    'name' => 'broken.csv',
                    'tmp_name' => $tmpBadCsv,
                    'error' => UPLOAD_ERR_OK,
                ],
            ));
            self::assertSame(422, $unprocessable->statusCode);
        } finally {
            @unlink($tmpBadCsv);
        }
    }

    private function truncateAllTables(): void
    {
        $this->pdo->exec('TRUNCATE TABLE import_staging_rows, import_batches, enrolments, users, courses RESTART IDENTITY CASCADE');
    }
}

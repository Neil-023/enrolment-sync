<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\ConnectionFactory;
use App\Config\DatabaseConfig;
use App\Import\CsvRowParser;
use App\Import\ImportEngine;
use App\Import\RowNormalizer;
use App\Import\RowValidator;
use App\Schema\SchemaManager;

$rowCount = 200_000;
$tmpCsv = tempnam(sys_get_temp_dir(), 'enrol_200k_');
if ($tmpCsv === false) {
    fwrite(STDERR, "Failed to allocate temporary CSV file.\n");
    exit(1);
}

try {
    $fh = fopen($tmpCsv, 'wb');
    if ($fh === false) {
        throw new RuntimeException('Unable to open temporary CSV for writing.');
    }

    fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");

    $courses = ['CS101', 'MATH200', 'PHY210', 'BIO150', 'ENG120', 'HIST310'];
    $roles = ['student', 'teacher', 'assistant'];

    for ($i = 1; $i <= $rowCount; $i++) {
        $course = $courses[$i % count($courses)];
        $role = $roles[$i % count($roles)];
        $status = ($i % 5 === 0) ? 'suspended' : 'active';
        $email = ($i % 1000 === 0) ? "bad@@email{$i}.com" : "bench{$i}@example.com";

        fwrite(
            $fh,
            "{$email},User{$i},Bench,{$course},{$role},2026-03-11T09:00:00,2026-11-11T17:00:00,{$status},2026-02-11T08:00:00\n",
        );
    }
    fclose($fh);

    $pdo = (new ConnectionFactory())->create(DatabaseConfig::fromEnvironment(getenv()));
    (new SchemaManager($pdo))->createSchema();

    $engine = new ImportEngine(
        pdo: $pdo,
        parser: new CsvRowParser(),
        validator: new RowValidator(new RowNormalizer()),
    );

    $start = microtime(true);
    $streamedRows = 0;

    $summary = $engine->runCliImport(
        filePath: $tmpCsv,
        dryRun: true,
        onRowChunk: static function (array $chunk) use (&$streamedRows): void {
            $streamedRows += count($chunk);
        },
    );

    $elapsed = microtime(true) - $start;
    $peakMb = memory_get_peak_usage(true) / (1024 * 1024);

    printf(
        "200k dry-run complete in %.2fs | Rows streamed: %d | Create: %d | Skip: %d | Peak PHP memory: %.2f MB (limit: %s)\n",
        $elapsed,
        $streamedRows,
        $summary->created,
        $summary->skipped,
        $peakMb,
        ini_get('memory_limit'),
    );
} finally {
    @unlink($tmpCsv);
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use App\Import\CsvParseException;
use App\Import\CsvRowParser;
use PHPUnit\Framework\TestCase;

final class CsvRowParserTest extends TestCase
{
    public function testParsesSampleCsvWithExtraNotesColumnAndCrlf(): void
    {
        $parser = new CsvRowParser();
        $stream = $parser->open(dirname(__DIR__, 3) . '/sample/enrolments_sample.csv');

        self::assertContains('notes', $stream->originalHeaders());

        $rows = iterator_to_array($stream->rows(), false);
        self::assertCount(36, $rows);
        self::assertSame(1, $rows[0]->lineNumber);
        self::assertSame('user1@example.com', $rows[0]->fields['email']);
        self::assertSame(20, $rows[19]->lineNumber);
        self::assertSame('Transferred from campus B; confirm with registrar.', $rows[19]->fields['notes']);
    }

    public function testStripsUtf8BomAndHandlesReorderedHeaders(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv_bom_');
        self::assertIsString($tmpFile);

        try {
            $csv = "\xEF\xBB\xBFcourse_code,email,first_name,last_name,role,starts_at,ends_at,status,source_updated_at\r\n"
                . "CS101,user@example.com,Aroha,O'Brien,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\r\n";
            file_put_contents($tmpFile, $csv);

            $stream = (new CsvRowParser())->open($tmpFile);
            $rows = iterator_to_array($stream->rows(), false);

            self::assertCount(1, $rows);
            self::assertSame('CS101', $rows[0]->fields['course_code']);
            self::assertSame('user@example.com', $rows[0]->fields['email']);
            self::assertNull($rows[0]->malformedError);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testFlagsRowWithWrongColumnCountAsMalformedWithoutAbortingStream(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv_bad_row_');
        self::assertIsString($tmpFile);

        try {
            $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
                . "broken@example.com,Only,Four,Columns\n"
                . "good@example.com,Jane,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
            file_put_contents($tmpFile, $csv);

            $stream = (new CsvRowParser())->open($tmpFile);
            $rows = iterator_to_array($stream->rows(), false);

            self::assertCount(2, $rows);
            self::assertNotNull($rows[0]->malformedError);
            self::assertNull($rows[1]->malformedError);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testThrowsOnMissingFile(): void
    {
        $this->expectException(CsvParseException::class);

        (new CsvRowParser())->open('/nonexistent/path/enrolments.csv');
    }

    public function testThrowsWhenRequiredHeaderIsMissing(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'csv_missing_hdr_');
        self::assertIsString($tmpFile);

        try {
            file_put_contents($tmpFile, "email,first_name\nuser@example.com,Jane\n");

            $this->expectException(CsvParseException::class);
            (new CsvRowParser())->open($tmpFile);
        } finally {
            @unlink($tmpFile);
        }
    }
}

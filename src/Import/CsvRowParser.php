<?php

declare(strict_types=1);

namespace App\Import;

final class CsvRowParser
{
    public const array REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    public function open(string $filePath): CsvStream
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new CsvParseException(sprintf('File does not exist or is not readable: "%s".', $filePath));
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new CsvParseException(sprintf('Failed to open file: "%s".', $filePath));
        }

        $rawHeaders = fgetcsv($handle, 0, ',', '"', '');
        if ($rawHeaders === false || $rawHeaders === [null]) {
            fclose($handle);
            throw new CsvParseException('CSV file is empty or missing a header row.');
        }

        $originalHeaders = [];
        $normalizedHeaders = [];
        $seen = [];

        foreach ($rawHeaders as $index => $header) {
            $clean = (string) $header;

            if ($index === 0) {
                $clean = preg_replace('/^\xEF\xBB\xBF/', '', $clean) ?? $clean;
            }

            if (preg_match('//u', $clean) !== 1) {
                fclose($handle);
                throw new CsvParseException('CSV header contains invalid UTF-8 bytes.');
            }

            $trimmed = trim($clean);
            $normalized = strtolower($trimmed);

            if ($normalized === '') {
                fclose($handle);
                throw new CsvParseException(sprintf('CSV header contains an empty column name at position %d.', $index + 1));
            }

            if (isset($seen[$normalized])) {
                fclose($handle);
                throw new CsvParseException(sprintf('CSV header contains duplicate column "%s".', $normalized));
            }

            $seen[$normalized] = true;
            $originalHeaders[] = $trimmed;
            $normalizedHeaders[] = $normalized;
        }

        $missing = array_values(array_diff(self::REQUIRED_COLUMNS, $normalizedHeaders));
        if ($missing !== []) {
            fclose($handle);
            throw new CsvParseException(
                sprintf('CSV header is missing required column(s): %s.', implode(', ', $missing))
            );
        }

        return new CsvStream($handle, $originalHeaders, $normalizedHeaders);
    }
}

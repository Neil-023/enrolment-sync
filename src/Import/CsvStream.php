<?php

declare(strict_types=1);

namespace App\Import;

use Generator;

final class CsvStream
{
    /** @var resource|null */
    private mixed $handle;

    /**
     * @param resource $handle
     * @param list<string> $originalHeaders
     * @param list<string> $normalizedHeaders
     */
    public function __construct(
        mixed $handle,
        private readonly array $originalHeaders,
        private readonly array $normalizedHeaders,
    ) {
        $this->handle = $handle;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return list<string>
     */
    public function originalHeaders(): array
    {
        return $this->originalHeaders;
    }

    /**
     * @return Generator<int, ParsedRow>
     */
    public function rows(): Generator
    {
        if (!is_resource($this->handle)) {
            throw new CsvParseException('CSV stream is already closed.');
        }

        $expectedCount = count($this->normalizedHeaders);
        $lineNumber = 0;

        try {
            while (($values = fgetcsv($this->handle, 0, ',', '"', '')) !== false) {
                $lineNumber++;

                // Empty line mid-file (normal trailing EOF newline returns false, not [null]).
                if ($values === [null]) {
                    yield new ParsedRow(
                        lineNumber: $lineNumber,
                        fields: [],
                        rawRow: [],
                        malformedError: 'Row is empty.',
                    );
                    continue;
                }

                $actualCount = count($values);
                $fields = [];
                $rawRow = [];

                foreach ($this->normalizedHeaders as $index => $normHeader) {
                    $cell = isset($values[$index]) ? (string) $values[$index] : '';
                    $fields[$normHeader] = $cell;
                    $rawRow[$this->originalHeaders[$index]] = $cell;
                }

                $malformedError = null;
                if ($actualCount !== $expectedCount) {
                    $malformedError = sprintf(
                        'Malformed CSV row: expected %d columns, got %d.',
                        $expectedCount,
                        $actualCount,
                    );
                }

                yield new ParsedRow(
                    lineNumber: $lineNumber,
                    fields: $fields,
                    rawRow: $rawRow,
                    malformedError: $malformedError,
                );
            }
        } finally {
            $this->close();
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        $this->handle = null;
    }
}

<?php

declare(strict_types=1);

namespace App\Import;

final readonly class ParsedRow
{
    /**
     * @param array<string, string> $fields Normalized header key -> raw cell value
     * @param array<string, string> $rawRow Original header name -> raw cell value (for rejects.csv)
     */
    public function __construct(
        public int $lineNumber,
        public array $fields,
        public array $rawRow,
        public ?string $malformedError = null,
    ) {
    }
}

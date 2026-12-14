<?php

declare(strict_types=1);

namespace App\Import;

final readonly class ValidatedRow
{
    /**
     * @param array<string, string> $rawRow
     */
    public function __construct(
        public int $lineNumber,
        public array $rawRow,
        public ?string $emailNorm,
        public ?string $firstNameNorm,
        public ?string $lastNameNorm,
        public ?string $courseCodeNorm,
        public ?string $roleNorm,
        public ?string $startsAtUtc,
        public ?string $endsAtUtc,
        public ?string $statusNorm,
        public ?string $sourceUpdatedAtUtc,
        public ?Action $action,
        public ?Reason $reason,
        public ?string $detail,
    ) {
    }

    public function isValid(): bool
    {
        return $this->action === null;
    }
}

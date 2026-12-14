<?php

declare(strict_types=1);

namespace App\Import;

final readonly class ImportSummary
{
    public function __construct(
        public int $totalRows,
        public int $created,
        public int $updated,
        public int $unchanged,
        public int $skipped,
        public int $conflicts,
        public bool $dryRun,
        public ?string $batchId = null,
        public ?string $previewToken = null,
        public ?string $status = null,
    ) {
    }

    /**
     * @return array<string, int|bool|string|null>
     */
    public function toArray(): array
    {
        return [
            'batch_id' => $this->batchId,
            'preview_token' => $this->previewToken,
            'status' => $this->status,
            'dry_run' => $this->dryRun,
            'total_rows' => $this->totalRows,
            'counts' => [
                'create' => $this->created,
                'update' => $this->updated,
                'unchanged' => $this->unchanged,
                'skip' => $this->skipped,
                'conflict' => $this->conflicts,
            ],
        ];
    }
}

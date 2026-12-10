<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Carbon\CarbonImmutable;

/**
 * Immutable outcome summary serialized to processed receipts or quarantine failure diagnostics.
 */
final readonly class IngestionRunOutcome
{
    /**
     * @param  'processed'|'quarantined'|'skipped'  $status
     */
    public function __construct(
        public string $pipelineKey,
        public string $tableName,
        public string $runId,
        public string $status,
        public string $filename,
        public ?string $profileId = null,
        public ?string $checksumSha256 = null,
        public int $imported = 0,
        public int $updated = 0,
        public int $skipped = 0,
        public int $invalid = 0,
        public int $durationMs = 0,
        public ?string $reasonCode = null,
        public ?string $message = null,
        public ?CarbonImmutable $completedAt = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toReceiptArray(): array
    {
        $completedAt = ($this->completedAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();

        return [
            'run_id' => $this->runId,
            'pipeline_key' => $this->pipelineKey,
            'table_name' => $this->tableName,
            'status' => $this->status,
            'filename' => $this->filename,
            'profile_id' => $this->profileId,
            'checksum_sha256' => $this->checksumSha256,
            'imported' => $this->imported,
            'updated' => $this->updated,
            'skipped' => $this->skipped,
            'invalid' => $this->invalid,
            'duration_ms' => $this->durationMs,
            'reason_code' => $this->reasonCode,
            'message' => $this->message,
            'completed_at' => $completedAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toFailureArray(): array
    {
        $completedAt = ($this->completedAt ?? CarbonImmutable::now('UTC'))->toIso8601ZuluString();

        return [
            'run_id' => $this->runId,
            'pipeline_key' => $this->pipelineKey,
            'table_name' => $this->tableName,
            'status' => $this->status,
            'filename' => $this->filename,
            'profile_id' => $this->profileId,
            'checksum_sha256' => $this->checksumSha256,
            'imported' => $this->imported,
            'updated' => $this->updated,
            'skipped' => $this->skipped,
            'invalid' => $this->invalid,
            'invalid_rows' => $this->invalid,
            'duration_ms' => $this->durationMs,
            'reason_code' => $this->reasonCode,
            'message' => $this->message,
            'failed_at' => $completedAt,
            'completed_at' => $completedAt,
        ];
    }
}

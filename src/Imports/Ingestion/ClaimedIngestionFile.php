<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Carbon\CarbonImmutable;

/**
 * Immutable handle for an inbox file atomically claimed and moved into a processing prefix.
 */
final readonly class ClaimedIngestionFile
{
    public function __construct(
        public string $runId,
        public string $disk,
        public string $inboxPath,
        public string $processingPath,
        public string $originalFilename,
        public int $sizeBytes,
        public CarbonImmutable $claimedAt,
        public ?string $pipelineKey = null,
    ) {}

    public function withPipelineKey(?string $pipelineKey): self
    {
        return new self(
            runId: $this->runId,
            disk: $this->disk,
            inboxPath: $this->inboxPath,
            processingPath: $this->processingPath,
            originalFilename: $this->originalFilename,
            sizeBytes: $this->sizeBytes,
            claimedAt: $this->claimedAt,
            pipelineKey: $pipelineKey,
        );
    }
}

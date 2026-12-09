<?php

declare(strict_types=1);

namespace Tabula\Actions\DryRun;

/**
 * Immutable wire-serializable result returned by a bulk-action dry-run preview.
 */
final readonly class DryRunResult
{
    /**
     * @param  list<DryRunSkippedReason>  $skippedReasons
     * @param  list<DryRunImpact>  $impacts
     * @param  list<array{key: string, label: string}>  $sampleColumns
     * @param  list<array{_key: string, cells: array<string, mixed>}>  $sampleRows
     * @param  list<DryRunMessage>  $warnings
     * @param  list<DryRunMessage>  $blockers
     */
    public function __construct(
        public string $action,
        public int $eligibleCount,
        public int $skippedCount,
        public int $totalMatchedCount,
        public int $evaluatedCount,
        public bool $isSampled,
        public string $evaluationMode,
        public bool $willQueue,
        public bool $canExecute,
        public array $skippedReasons = [],
        public array $impacts = [],
        public array $sampleColumns = [],
        public array $sampleRows = [],
        public array $warnings = [],
        public array $blockers = [],
        public string $impactToken = '',
        public string $expiresAt = '',
        public string $stateHash = '',
    ) {}

    /**
     * Construct a DryRunResult inside a custom dryRun() or previewImpact() closure,
     * preserving executor-computed counts while applying custom impacts, warnings, and blockers.
     *
     * @param  list<DryRunImpact>  $impacts
     * @param  list<DryRunMessage>  $warnings
     * @param  list<DryRunMessage>  $blockers
     * @param  list<DryRunSkippedReason>|null  $skippedReasons
     * @param  list<array{key: string, label: string}>|null  $sampleColumns
     * @param  list<array{_key: string, cells: array<string, mixed>}>|null  $sampleRows
     */
    public static function fromContext(
        DryRunContext $context,
        array $impacts = [],
        array $warnings = [],
        array $blockers = [],
        ?bool $canExecute = null,
        ?array $skippedReasons = null,
        ?array $sampleColumns = null,
        ?array $sampleRows = null,
    ): self {
        $eligible = $context->eligibleCount();

        return new self(
            action: $context->action()->getKey(),
            eligibleCount: $eligible,
            skippedCount: $context->skippedCount(),
            totalMatchedCount: $context->totalMatchedCount(),
            evaluatedCount: $context->evaluatedCount(),
            isSampled: $context->isSampled(),
            evaluationMode: $context->evaluationMode(),
            willQueue: $context->willQueue(),
            canExecute: $canExecute ?? ($eligible > 0 && $blockers === []),
            skippedReasons: $skippedReasons ?? $context->skippedReasons(),
            impacts: array_values($impacts),
            sampleColumns: $sampleColumns ?? $context->sampleColumns(),
            sampleRows: $sampleRows ?? $context->sampleRows(),
            warnings: array_values($warnings),
            blockers: array_values($blockers),
        );
    }

    /**
     * @param  list<DryRunSkippedReason>|null  $skippedReasons
     * @param  list<DryRunImpact>|null  $impacts
     * @param  list<array{key: string, label: string}>|null  $sampleColumns
     * @param  list<array{_key: string, cells: array<string, mixed>}>|null  $sampleRows
     * @param  list<DryRunMessage>|null  $warnings
     * @param  list<DryRunMessage>|null  $blockers
     */
    public function with(
        ?bool $canExecute = null,
        ?array $skippedReasons = null,
        ?array $impacts = null,
        ?array $sampleColumns = null,
        ?array $sampleRows = null,
        ?array $warnings = null,
        ?array $blockers = null,
        ?string $impactToken = null,
        ?string $expiresAt = null,
        ?string $stateHash = null,
    ): self {
        return new self(
            action: $this->action,
            eligibleCount: $this->eligibleCount,
            skippedCount: $this->skippedCount,
            totalMatchedCount: $this->totalMatchedCount,
            evaluatedCount: $this->evaluatedCount,
            isSampled: $this->isSampled,
            evaluationMode: $this->evaluationMode,
            willQueue: $this->willQueue,
            canExecute: $canExecute ?? $this->canExecute,
            skippedReasons: $skippedReasons ?? $this->skippedReasons,
            impacts: $impacts ?? $this->impacts,
            sampleColumns: $sampleColumns ?? $this->sampleColumns,
            sampleRows: $sampleRows ?? $this->sampleRows,
            warnings: $warnings ?? $this->warnings,
            blockers: $blockers ?? $this->blockers,
            impactToken: $impactToken ?? $this->impactToken,
            expiresAt: $expiresAt ?? $this->expiresAt,
            stateHash: $stateHash ?? $this->stateHash,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => true,
            'action' => $this->action,
            'eligible_count' => $this->eligibleCount,
            'skipped_count' => $this->skippedCount,
            'total_matched_count' => $this->totalMatchedCount,
            'evaluated_count' => $this->evaluatedCount,
            'is_sampled' => $this->isSampled,
            'evaluation_mode' => $this->evaluationMode,
            'will_queue' => $this->willQueue,
            'can_execute' => $this->canExecute,
            'skipped_reasons' => array_map(
                static fn (DryRunSkippedReason $reason): array => $reason->toArray(),
                $this->skippedReasons,
            ),
            'impacts' => array_map(
                static fn (DryRunImpact $impact): array => $impact->toArray(),
                $this->impacts,
            ),
            'sample_columns' => $this->sampleColumns,
            'sample_rows' => $this->sampleRows,
            'warnings' => array_map(
                static fn (DryRunMessage $message): array => $message->toArray(),
                $this->warnings,
            ),
            'blockers' => array_map(
                static fn (DryRunMessage $message): array => $message->toArray(),
                $this->blockers,
            ),
            'impact_token' => $this->impactToken,
            'expires_at' => $this->expiresAt,
            'state_hash' => $this->stateHash,
        ];
    }
}

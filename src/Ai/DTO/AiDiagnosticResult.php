<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable final serialized diagnostic response envelope for POST .../ai/diagnose.
 */
final readonly class AiDiagnosticResult
{
    /**
     * @param  list<AiDiagnosticLookupClause>  $resolvedLookup
     * @param  array{key: string, label: string, scope: string}|null  $resolvedAction
     * @param  list<AiDiagnosticBlocker>  $blockers
     * @param  list<AiDiagnosticRemediation>  $remediations
     * @param  list<AiDiagnosticRowReport>  $rowDiagnostics
     */
    public function __construct(
        public string $diagnosticId,
        public string $mode,
        public string $status,
        public string $headline,
        public string $summary,
        public array $resolvedLookup = [],
        public ?array $resolvedAction = null,
        public int $matchedCount = 0,
        public array $blockers = [],
        public array $remediations = [],
        public array $rowDiagnostics = [],
        public bool $usedAi = false,
        public bool $cached = false,
        public string $generatedAt = '',
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'diagnostic_id' => $this->diagnosticId,
            'mode' => $this->mode,
            'status' => $this->status,
            'headline' => $this->headline,
            'summary' => $this->summary,
            'resolved_lookup' => array_map(
                static fn (AiDiagnosticLookupClause $clause): array => $clause->toArray(),
                array_values($this->resolvedLookup),
            ),
            'resolved_action' => $this->resolvedAction,
            'matched_count' => $this->matchedCount,
            'blockers' => array_map(
                static fn (AiDiagnosticBlocker $blocker): array => $blocker->toArray(),
                array_values($this->blockers),
            ),
            'remediations' => array_map(
                static fn (AiDiagnosticRemediation $remediation): array => $remediation->toArray(),
                array_values($this->remediations),
            ),
            'row_diagnostics' => array_map(
                static fn (AiDiagnosticRowReport $row): array => $row->toArray(),
                array_values($this->rowDiagnostics),
            ),
            'used_ai' => $this->usedAi,
            'cached' => $this->cached,
            'generated_at' => $this->generatedAt,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable zero-row-data diagnostic intent extraction request passed to DiagnosticsAiDriver::extractDiagnosticIntent().
 */
final readonly class AiDiagnosticIntentRequest
{
    /**
     * @param  list<array{key: string, label: string, type: string}>  $lookupColumns
     * @param  list<array{key: string, label: string, scope: string, has_eligibility_rules?: bool, has_cohort_constraint?: bool}>  $authorizedActions
     * @param  array<string, mixed>  $activeState
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public ?string $requestedMode,
        public AiTableSchema $schema,
        public array $lookupColumns,
        public array $authorizedActions,
        public bool $hasSelectedRows,
        public array $activeState,
        public int $maxOutputTokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'requested_mode' => $this->requestedMode,
            'schema' => $this->schema->toArray(),
            'lookup_columns' => $this->lookupColumns,
            'authorized_actions' => $this->authorizedActions,
            'has_selected_rows' => $this->hasSelectedRows,
            'active_state' => $this->activeState,
            'max_output_tokens' => $this->maxOutputTokens,
        ];
    }
}

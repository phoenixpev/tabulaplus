<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable filtered-view executive summary request passed to TableAiDriver::summarizeAggregates().
 */
final readonly class AiSummaryRequest
{
    /**
     * @param  array<string, mixed>  $activeState
     * @param  list<array<string, mixed>>  $sampleRows
     * @param  list<string>  $allowedResponseLocales
     */
    public function __construct(
        public string $tableName,
        public ?string $prompt,
        public AiTableSchema $schema,
        public array $activeState,
        public AiAggregateSnapshot $aggregates,
        public array $sampleRows,
        public int $maxOutputTokens,
        public ?string $responseLocale = null,
        public bool $multiLanguage = false,
        public string $responseLocaleMode = 'table_locale',
        public array $allowedResponseLocales = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'schema' => $this->schema->toArray(),
            'active_state' => $this->activeState,
            'aggregates' => $this->aggregates->toArray(),
            'sample_rows' => $this->sampleRows,
            'max_output_tokens' => $this->maxOutputTokens,
        ];

        if ($this->multiLanguage) {
            $data['response_locale'] = $this->responseLocale;
            $data['multi_language'] = true;
            $data['response_locale_mode'] = $this->responseLocaleMode;
            $data['allowed_response_locales'] = $this->allowedResponseLocales;
        }

        return $data;
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable import header mapping and normalization request passed to TableAiDriver::suggestImportMapping().
 */
final readonly class AiImportAssistRequest
{
    /**
     * @param  list<string>  $headers
     * @param  list<array<string, mixed>>  $targetColumns
     * @param  array<string, string>  $heuristicMapping
     * @param  array<string, list<string>>  $sampleValuesByHeader
     */
    public function __construct(
        public string $tableName,
        public array $headers,
        public array $targetColumns,
        public array $heuristicMapping,
        public array $sampleValuesByHeader,
        public string $locale,
        public int $maxOutputTokens,
        public ?string $responseLocale = null,
        public bool $multiLanguage = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'table_name' => $this->tableName,
            'headers' => $this->headers,
            'target_columns' => $this->targetColumns,
            'heuristic_mapping' => $this->heuristicMapping,
            'sample_values_by_header' => $this->sampleValuesByHeader,
            'locale' => $this->locale,
            'max_output_tokens' => $this->maxOutputTokens,
        ];

        if ($this->multiLanguage) {
            $data['response_locale'] = $this->responseLocale;
            $data['multi_language'] = true;
        }

        return $data;
    }
}

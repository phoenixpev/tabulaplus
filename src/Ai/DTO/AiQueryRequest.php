<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable natural-language query translation request passed to TableAiDriver::translateQuery().
 */
final readonly class AiQueryRequest
{
    /**
     * @param  array<string, mixed>  $currentState
     * @param  list<string>  $allowedResponseLocales
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public array $currentState,
        public string $mergeMode,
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
            'current_state' => $this->currentState,
            'merge_mode' => $this->mergeMode,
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

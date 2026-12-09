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
     * @param  list<AiConversationTurn>  $history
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
        public array $history = [],
        public string $intent = 'auto',
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'table_name' => $this->tableName,
            'prompt' => $this->prompt,
            'schema' => $this->schema->toArray(),
            'current_state' => $this->currentState,
            'merge_mode' => $this->mergeMode,
            'max_output_tokens' => $this->maxOutputTokens,
        ];

        if ($this->intent !== 'auto') {
            $payload['intent'] = $this->intent;
        }

        if ($this->history !== []) {
            $payload['history'] = array_map(
                static fn (AiConversationTurn $turn): array => $turn->toArray(),
                $this->history,
            );
        }

        if ($this->multiLanguage) {
            $payload['response_locale'] = $this->responseLocale;
            $payload['multi_language'] = true;
            $payload['response_locale_mode'] = $this->responseLocaleMode;
            $payload['allowed_response_locales'] = $this->allowedResponseLocales;
        }

        return $payload;
    }
}

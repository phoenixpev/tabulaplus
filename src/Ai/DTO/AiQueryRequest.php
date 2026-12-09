<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable natural-language query translation request passed to TableAiDriver::translateQuery().
 */
final readonly class AiQueryRequest
{
    /** @var array<string, mixed> */
    public array $currentUiState;

    public int $pinnedTopCount;

    public int $pinnedBottomCount;

    public ?string $responseLocale;

    public bool $multiLanguage;

    public string $responseLocaleMode;

    /** @var list<string> */
    public array $allowedResponseLocales;

    /** @var list<AiConversationTurn> */
    public array $history;

    public string $intent;

    /**
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>|string|null  $currentUiState  Supports column_visibility and layout keys (column_order, column_pinning, density, wrap, column_wrap)
     * @param  string|list<string>|null  $responseLocale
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
        array|string|null $currentUiState = [],
        int|bool $pinnedTopCount = 0,
        int|string $pinnedBottomCount = 0,
        string|array|null $responseLocale = null,
        bool $multiLanguage = false,
        string $responseLocaleMode = 'table_locale',
        array $allowedResponseLocales = [],
        array $history = [],
        string $intent = 'auto',
    ) {
        $this->currentUiState = is_array($currentUiState) ? $currentUiState : [];
        $this->pinnedTopCount = is_int($pinnedTopCount) ? $pinnedTopCount : 0;
        $this->pinnedBottomCount = is_int($pinnedBottomCount) ? $pinnedBottomCount : 0;
        $this->responseLocale = is_string($currentUiState)
            ? ($currentUiState !== '' ? $currentUiState : null)
            : (is_string($responseLocale) ? $responseLocale : null);
        $this->multiLanguage = is_bool($pinnedTopCount) ? $pinnedTopCount : $multiLanguage;
        $this->responseLocaleMode = is_string($pinnedBottomCount) ? $pinnedBottomCount : $responseLocaleMode;
        $this->allowedResponseLocales = is_array($responseLocale) ? $responseLocale : $allowedResponseLocales;
        $this->history = $history;
        $this->intent = $intent;
    }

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

        if ($this->currentUiState !== []) {
            $payload['current_ui_state'] = $this->currentUiState;
        }

        if ($this->pinnedTopCount > 0 || $this->pinnedBottomCount > 0) {
            $payload['pinned_top_count'] = $this->pinnedTopCount;
            $payload['pinned_bottom_count'] = $this->pinnedBottomCount;
        }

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

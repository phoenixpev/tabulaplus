<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Ai\DTO\AiConversationTurn;
use Tabula\Ai\DTO\AiTableSchema;
use Tabula\TableConfig;

/**
 * Stateless validator and sanitizer for untrusted client-held multi-turn AI conversation history.
 */
final readonly class AiHistorySanitizer
{
    public const int MAX_EXPLANATION_LENGTH = 500;

    public const int MAX_RAW_HISTORY_BYTES = 16_384;

    public const int MAX_NORMALIZED_HISTORY_BYTES = 12_000;

    public const int MAX_PATCH_DEPTH = 6;

    public function __construct(
        private AiQueryProposalValidator $proposalValidator,
    ) {}

    /**
     * Fail-fast HTTP payload validation before schema generation, caching, quota checks, or AI driver invocation.
     *
     * @throws ValidationException
     */
    public function validateRawHistoryPayload(mixed $rawHistory, AiConfig $aiConfig): void
    {
        if (! is_array($rawHistory) || ($rawHistory !== [] && ! array_is_list($rawHistory))) {
            throw ValidationException::withMessages([
                'history' => ['The history field must be a list of prior turns.'],
            ]);
        }

        $maxTurns = $aiConfig->getMaxTurns();

        if (count($rawHistory) > $maxTurns) {
            throw ValidationException::withMessages([
                'history' => ["The history field must not contain more than {$maxTurns} turns."],
            ]);
        }

        $encoded = json_encode($rawHistory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_string($encoded) || strlen($encoded) > self::MAX_RAW_HISTORY_BYTES) {
            throw ValidationException::withMessages([
                'history' => ['The history payload exceeds the maximum allowed byte size.'],
            ]);
        }

        $maxPromptLength = $aiConfig->getMaxPromptLength();

        foreach ($rawHistory as $index => $turn) {
            if (! is_array($turn) || $turn === [] || array_is_list($turn)) {
                throw ValidationException::withMessages([
                    "history.{$index}" => ['Each history turn must be an object.'],
                ]);
            }

            if (! array_key_exists('prompt', $turn) || ! is_string($turn['prompt'])) {
                throw ValidationException::withMessages([
                    "history.{$index}.prompt" => ['Each history turn prompt must be a string.'],
                ]);
            }

            $cleanPrompt = $this->normalizeText($turn['prompt']);
            $promptLen = mb_strlen($cleanPrompt);

            if ($promptLen < 1 || $promptLen > $maxPromptLength) {
                throw ValidationException::withMessages([
                    "history.{$index}.prompt" => ["Each history turn prompt must be between 1 and {$maxPromptLength} characters."],
                ]);
            }

            if (! array_key_exists('applied_explanation', $turn) || ! is_string($turn['applied_explanation'])) {
                throw ValidationException::withMessages([
                    "history.{$index}.applied_explanation" => ['Each history turn applied_explanation must be a string.'],
                ]);
            }

            $cleanExplanation = $this->normalizeText($turn['applied_explanation']);

            if (mb_strlen($cleanExplanation) > self::MAX_EXPLANATION_LENGTH) {
                throw ValidationException::withMessages([
                    "history.{$index}.applied_explanation" => ['Each history turn applied_explanation must not exceed '.self::MAX_EXPLANATION_LENGTH.' characters.'],
                ]);
            }

            if (! array_key_exists('applied_patch', $turn) || ! is_array($turn['applied_patch']) || ($turn['applied_patch'] !== [] && array_is_list($turn['applied_patch']))) {
                throw ValidationException::withMessages([
                    "history.{$index}.applied_patch" => ['Each history turn applied_patch must be an object.'],
                ]);
            }

            if (self::exceedsMaxDepth($turn['applied_patch'], self::MAX_PATCH_DEPTH)) {
                throw ValidationException::withMessages([
                    "history.{$index}.applied_patch" => ['Each history turn applied_patch exceeds the maximum nesting depth of '.self::MAX_PATCH_DEPTH.'.'],
                ]);
            }
        }
    }

    /**
     * @param  array<mixed>  $rawHistory
     * @param  AbstractTable<mixed>  $table
     * @return list<AiConversationTurn>
     */
    public function sanitize(
        array $rawHistory,
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiTableSchema $schema,
        Request $request,
    ): array {
        if (! $aiConfig->allowsMultiTurn() || $rawHistory === []) {
            return [];
        }

        $recent = array_slice(array_values($rawHistory), -$aiConfig->getMaxTurns());
        $maxPromptLength = $aiConfig->getMaxPromptLength();
        $turns = [];

        foreach ($recent as $entry) {
            if (! is_array($entry) || $entry === [] || array_is_list($entry)) {
                continue;
            }

            if (! is_string($entry['prompt'] ?? null) || ! is_string($entry['applied_explanation'] ?? null)) {
                continue;
            }

            $cleanPrompt = mb_substr($this->normalizeText($entry['prompt']), 0, $maxPromptLength);

            if ($cleanPrompt === '') {
                continue;
            }

            $cleanExplanation = mb_substr($this->normalizeText($entry['applied_explanation']), 0, self::MAX_EXPLANATION_LENGTH);

            $rawPatch = $entry['applied_patch'] ?? null;

            if (! is_array($rawPatch) || ($rawPatch !== [] && array_is_list($rawPatch)) || self::exceedsMaxDepth($rawPatch, self::MAX_PATCH_DEPTH)) {
                continue;
            }

            /** @var array<string, mixed> $rawPatch */
            $cleanPatch = $this->proposalValidator->sanitizePatchForContext(
                table: $table,
                config: $config,
                schema: $schema,
                rawPatch: $rawPatch,
                request: $request,
            );

            if ($cleanPatch === []) {
                continue;
            }

            $turns[] = new AiConversationTurn(
                prompt: $cleanPrompt,
                appliedExplanation: $cleanExplanation,
                appliedPatch: $cleanPatch,
            );
        }

        while ($turns !== []) {
            $encoded = json_encode(
                array_map(static fn (AiConversationTurn $turn): array => $turn->toArray(), $turns),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            );

            if (is_string($encoded) && strlen($encoded) <= self::MAX_NORMALIZED_HISTORY_BYTES) {
                break;
            }

            array_shift($turns);
        }

        return array_values($turns);
    }

    /**
     * @param  list<AiConversationTurn>  $turns
     */
    public function hashHistory(array $turns): string
    {
        return hash(
            'sha256',
            json_encode(
                array_map(static fn (AiConversationTurn $turn): array => $turn->toCanonicalArray(), $turns),
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function normalizeText(string $value): string
    {
        $withoutControl = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        if ($withoutControl === null) {
            $withoutControl = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        $collapsedNewlines = preg_replace('/\R+/u', ' ', $withoutControl);

        if ($collapsedNewlines === null) {
            $collapsedNewlines = (string) preg_replace('/[\r\n]+/', ' ', $withoutControl);
        }

        return trim($collapsedNewlines);
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function exceedsMaxDepth(array $value, int $maxDepth, int $currentDepth = 1): bool
    {
        if ($currentDepth > $maxDepth) {
            return true;
        }

        foreach ($value as $item) {
            if (is_array($item) && self::exceedsMaxDepth($item, $maxDepth, $currentDepth + 1)) {
                return true;
            }
        }

        return false;
    }
}

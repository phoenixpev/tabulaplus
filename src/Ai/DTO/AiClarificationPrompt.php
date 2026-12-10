<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated clarification question with 2..4 mutually exclusive options.
 */
final readonly class AiClarificationPrompt
{
    /**
     * @param  list<AiClarificationOption>  $options
     */
    public function __construct(
        public string $id,
        public string $question,
        public array $options,
    ) {}

    /**
     * @param  array<mixed>  $payload
     */
    public static function fromArray(array $payload): ?self
    {
        $id = $payload['id'] ?? null;
        $question = $payload['question'] ?? null;
        $rawOptions = $payload['options'] ?? null;

        if (! is_string($id) || trim($id) === '' || ! is_string($question) || trim($question) === '' || ! is_array($rawOptions)) {
            return null;
        }

        $options = [];

        foreach ($rawOptions as $rawOption) {
            if (! is_array($rawOption)) {
                continue;
            }

            $option = AiClarificationOption::fromArray($rawOption);

            if ($option !== null) {
                $options[] = $option;
            }
        }

        if (count($options) < 2) {
            return null;
        }

        return new self(
            id: trim($id),
            question: trim($question),
            options: array_values($options),
        );
    }

    /**
     * @return array{
     *     id: string,
     *     question: string,
     *     options: list<array{id: string, label: string, prompt_patch: ?string, state_override: ?array<string, mixed>}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'question' => $this->question,
            'options' => array_map(
                static fn (AiClarificationOption $option): array => $option->toArray(),
                $this->options,
            ),
        ];
    }
}

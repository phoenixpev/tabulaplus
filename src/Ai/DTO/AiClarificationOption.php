<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Ai\AiStatePatchHelper;

/**
 * Immutable validated clarification chip option returned in an AI query proposal.
 */
final readonly class AiClarificationOption
{
    /**
     * @param  array<string, mixed>|null  $stateOverride
     */
    public function __construct(
        public string $id,
        public string $label,
        public ?string $promptPatch = null,
        public ?array $stateOverride = null,
    ) {}

    /**
     * @param  array<mixed>  $payload
     */
    public static function fromArray(array $payload): ?self
    {
        $id = $payload['id'] ?? null;
        $label = $payload['label'] ?? null;

        if (! is_string($id) || trim($id) === '' || ! is_string($label) || trim($label) === '') {
            return null;
        }

        $rawPromptPatch = $payload['prompt_patch'] ?? null;

        if ($rawPromptPatch !== null && ! is_string($rawPromptPatch)) {
            return null;
        }

        $promptPatch = is_string($rawPromptPatch) && trim($rawPromptPatch) !== ''
            ? $rawPromptPatch
            : null;

        $rawStateOverride = $payload['state_override'] ?? null;

        if ($rawStateOverride !== null && ! is_array($rawStateOverride)) {
            return null;
        }

        if (is_array($rawStateOverride) && AiStatePatchHelper::hasPrototypePollutionKeys($rawStateOverride)) {
            return null;
        }

        /** @var array<string, mixed>|null $stateOverride */
        $stateOverride = is_array($rawStateOverride) && $rawStateOverride !== []
            ? $rawStateOverride
            : null;

        if ($promptPatch === null && $stateOverride === null) {
            return null;
        }

        return new self(
            id: trim($id),
            label: trim($label),
            promptPatch: $promptPatch,
            stateOverride: $stateOverride,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     prompt_patch: ?string,
     *     state_override: ?array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'prompt_patch' => $this->promptPatch,
            'state_override' => $this->stateOverride,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Query\TableQueryState;

/**
 * Immutable 1-click verified remediation action (validated query state patch or row selection patch).
 */
final readonly class AiDiagnosticRemediation
{
    /**
     * @param  array<string, mixed>|null  $queryPatch
     * @param  array{operation: 'deselect_rows'|'keep_rows', row_keys: list<string>}|null  $selectionPatch
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $label,
        public bool $primary = false,
        public bool $verified = false,
        public ?array $queryPatch = null,
        public ?TableQueryState $validatedState = null,
        public ?array $selectionPatch = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'label' => $this->label,
            'primary' => $this->primary,
            'verified' => $this->verified,
            'query_patch' => $this->queryPatch,
            'validated_state' => $this->validatedState?->toArray(),
            'selection_patch' => $this->selectionPatch,
        ];
    }
}

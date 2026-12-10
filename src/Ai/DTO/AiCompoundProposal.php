<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use stdClass;

/**
 * Immutable validated composite AI proposal combining query, transient/draft formatting, and optional saved-view sections.
 */
final readonly class AiCompoundProposal
{
    public const string SECTION_QUERY = 'query';

    public const string SECTION_FORMATTING = 'formatting';

    public const string SECTION_SAVED_VIEW = 'saved_view';

    public const string SECTION_CHART = 'chart';

    public const int MAX_TRANSIENT_RULES = 5;

    /**
     * @param  list<string>  $availableSections
     * @param  list<array{key: string, reason: string}>  $skippedSections
     * @param  list<string>  $warnings
     * @param  list<string>  $droppedFields
     */
    public function __construct(
        public string $proposalId,
        public string $schemaHash,
        public ?AiQueryProposal $query,
        public ?AiFormattingProposal $formatting,
        public ?AiSavedViewProposal $savedView,
        public array $availableSections,
        public array $skippedSections,
        public string $explanation,
        public float $confidence,
        public array $warnings,
        public array $droppedFields,
        public bool $cached,
        public ?AiTokenUsage $usage = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'proposal_id' => $this->proposalId,
            'schema_hash' => $this->schemaHash,
            'available_sections' => $this->availableSections,
            'skipped_sections' => $this->skippedSections,
            'sections' => [
                'query' => $this->query?->toArray(),
                'formatting' => $this->formatting?->toArray(),
                'saved_view' => $this->savedView?->toArray(),
            ],
            'explanation' => $this->explanation,
            'confidence' => $this->confidence,
            'warnings' => $this->warnings,
            'dropped_fields' => $this->droppedFields,
            'cached' => $this->cached,
        ];
    }

    /**
     * Empty section maps encode as {} rather than [] on the JSON wire.
     *
     * @return array<string, mixed>
     */
    public function toWireArray(): array
    {
        $wire = $this->toArray();

        if ($this->query !== null && is_array($wire['sections']['query'] ?? null)) {
            if (($wire['sections']['query']['patch'] ?? null) === []) {
                $wire['sections']['query']['patch'] = new stdClass;
            }
        }

        if ($this->savedView !== null) {
            $wire['sections']['saved_view'] = $this->savedView->toWireArray();
        }

        return $wire;
    }
}

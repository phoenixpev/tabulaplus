<?php

declare(strict_types=1);

namespace Tabula\Imports\Profiles;

/**
 * Ranked profile match evaluation result containing resolved mappings and header diffs.
 */
final readonly class ImportProfileMatchResult
{
    /**
     * @param  'explicit'|'header_fingerprint'|'default'  $reason
     * @param  list<string>  $matchedHeaders
     * @param  list<string>  $missingHeaders
     * @param  array<string, string>  $resolvedMapping
     * @param  array<string, list<string>>  $resolvedSlotMappings
     * @param  array<string, string>  $resolvedSheetMappings
     * @param  list<string>  $warnings
     */
    public function __construct(
        public ImportMappingProfileData $profile,
        public float $score,
        public string $reason,
        public array $matchedHeaders,
        public array $missingHeaders,
        public array $resolvedMapping,
        public array $resolvedSlotMappings = [],
        public array $resolvedSheetMappings = [],
        public int $strippedColumnCount = 0,
        public array $warnings = [],
    ) {}

    /**
     * Serialize to Frozen Contract ImportSuggestedProfile wire shape.
     *
     * @return array<string, mixed>
     */
    public function toSuggestionWireArray(
        bool $canEdit = false,
        bool $canDelete = false,
        bool $asJsonObjects = false,
    ): array {
        return [
            'profile' => $this->profile->toWireArray($canEdit, $canDelete, $asJsonObjects),
            'score' => $this->score,
            'matched_headers' => $this->matchedHeaders,
            'missing_headers' => $this->missingHeaders,
            'reason' => $this->reason,
        ];
    }
}

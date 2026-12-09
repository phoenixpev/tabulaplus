<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated outlier investigation result serialized to the HTTP layer.
 */
final readonly class AiOutlierInvestigationResult
{
    /**
     * @param  'findings'|'clean'  $status
     * @param  list<AiOutlierInvestigationCard>  $cards
     * @param  list<string>  $droppedCards
     */
    public function __construct(
        public string $investigationId,
        public string $schemaHash,
        public string $status,
        public string $summary,
        public array $cards,
        public ?int $profiledRowCount,
        public int $profiledColumnCount,
        public bool $profileTruncated,
        public array $droppedCards,
        public bool $cached,
        public string $generatedAt,
        public ?AiTokenUsage $usage = null,
    ) {}

    public function withCached(bool $cached): self
    {
        return new self(
            investigationId: $this->investigationId,
            schemaHash: $this->schemaHash,
            status: $this->status,
            summary: $this->summary,
            cards: $this->cards,
            profiledRowCount: $this->profiledRowCount,
            profiledColumnCount: $this->profiledColumnCount,
            profileTruncated: $this->profileTruncated,
            droppedCards: $this->droppedCards,
            cached: $cached,
            generatedAt: $this->generatedAt,
            usage: $this->usage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'investigation_id' => $this->investigationId,
            'schema_hash' => $this->schemaHash,
            'status' => $this->status,
            'summary' => $this->summary,
            'cards' => array_map(
                static fn (AiOutlierInvestigationCard $card): array => $card->toArray(),
                $this->cards,
            ),
            'profiled_row_count' => $this->profiledRowCount,
            'profiled_column_count' => $this->profiledColumnCount,
            'profile_truncated' => $this->profileTruncated,
            'dropped_cards' => $this->droppedCards,
            'cached' => $this->cached,
            'generated_at' => $this->generatedAt,
        ];
    }
}
